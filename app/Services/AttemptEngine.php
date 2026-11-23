<?php

namespace App\Services;

use App\Jobs\ScoreModuleJob;
use App\Models\Module;
use App\Models\Question;
use App\Models\Section;
use App\Models\Test;
use App\Models\User;
use App\Models\UserTest;
use App\Models\UserTestAnswer;
use App\Models\UserTestMergeAlias;
use App\Models\UserTestModuleSubmission;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Deep domain service encapsulating attempt timing, progression, answer
 * verification, submission coordination, and cascade sweep timeouts.
 */
class AttemptEngine
{
    public const MAX_CASCADE_STEPS = 12;

    public function __construct(
        private TestStructureService $structures,
        private SatScoringPipeline $pipeline,
    ) {}

    public function isTerminalSubmission(UserTest $attempt, Module $module): bool
    {
        try {
            $test = Test::with(['sections.modules'])->findOrFail($attempt->test_id);
            $shape = $this->structures->validate($test);
            $section = $shape['sections']->first(fn ($candidate) => $candidate->modules->contains('id', $module->id));

            if (! $section) {
                throw new \RuntimeException('Submitted module is outside the validated test structure.');
            }

            $flow = $shape['flows']->get($section->id);

            // Adaptive module 1 always routes to a module 2.
            if ($flow === TestStructureService::FLOW_ADAPTIVE && (int) $module->module_number === 1) {
                return false;
            }

            // Linear flow with another module left in this section.
            if ($flow === TestStructureService::FLOW_LINEAR) {
                $modules = $this->structures->orderedModules($section);
                $index = $modules->search(fn ($m) => (int) $m->id === (int) $module->id);
                if ($index !== false && $modules->has($index + 1)) {
                    return false;
                }
            }

            // Section-scoped attempts finalize as soon as their one section ends.
            if ($attempt->attempt_type === 'section') {
                return true;
            }

            // Otherwise: terminal only when no later section remains.
            return ! $shape['sections']->contains(
                fn ($candidate) => (int) $candidate->order > (int) $section->order
            );
        } catch (\Throwable) {
            return false;
        }
    }

    // ==========================================
    // Timing & Clock
    // ==========================================

    public function durationSeconds(Module $module): int
    {
        if ($module->relationLoaded('section') && $module->section?->relationLoaded('test') && $module->section->test->title === 'Test Preview') {
            return 0;
        }

        $minutes = $module->duration_minutes
            ?? ($module->relationLoaded('section') && $module->section?->type === Section::TYPE_MATH ? Module::MATH_DURATION : Module::RW_DURATION);

        return max(0, (int) $minutes * 60);
    }

    /**
     * @return array{duration_seconds: int, elapsed_seconds: int, remaining_seconds: int, expired: bool}
     */
    public function timing(UserTest $attempt, Module $module, ?Carbon $now = null): array
    {
        $durationSeconds = $this->durationSeconds($module);
        $startedAt = $attempt->current_module_started_at;
        $now ??= now();

        if (! $startedAt) {
            $elapsedSeconds = min($durationSeconds, (int) ($attempt->current_module_elapsed_seconds ?? 0));
        } else {
            $sessionElapsed = max(0, $now->getTimestamp() - $startedAt->getTimestamp());
            $elapsedSeconds = ($attempt->runsOnChainedClock() ? 0 : (int) ($attempt->current_module_elapsed_seconds ?? 0)) + $sessionElapsed;
        }

        $elapsedSeconds = min($durationSeconds, max(0, $elapsedSeconds));
        $remainingSeconds = max(0, $durationSeconds - $elapsedSeconds);

        return [
            'duration_seconds' => $durationSeconds,
            'elapsed_seconds' => $elapsedSeconds,
            'remaining_seconds' => $remainingSeconds,
            'expired' => $remainingSeconds === 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function startOrResumeModule(UserTest $attempt, Module $module): array
    {
        abort_if($attempt->isGuestTrialExpired(), 410, 'This guest practice trial has expired.');
        $attempt->renewGuestTrialActivity();

        if (! $attempt->runsOnChainedClock() && $attempt->current_module_paused) {
            return $this->timing($attempt, $module) + ['status' => 'paused'];
        }

        if (! $attempt->current_module_started_at) {
            $attempt->current_module_started_at = now();
            $attempt->current_module_elapsed_seconds ??= 0;
            $attempt->current_module_paused = false;
            if ($attempt->exists) {
                $attempt->save();
            }
        }

        return $this->timing($attempt, $module);
    }

    /**
     * @return array<string, mixed>
     */
    public function controlAttempt(int $userTestId, int $moduleId, int $userId, string $action, ?string $token = null): array
    {
        return DB::transaction(function () use ($userTestId, $moduleId, $userId, $action, $token) {
            $attempt = UserTest::whereKey($userTestId)->where('user_id', $userId)->lockForUpdate()->first();
            if (! $attempt || $attempt->status !== 'in_progress') {
                throw new AuthorizationException('This test attempt is no longer available.');
            }
            abort_if($attempt->isGuestTrialExpired(), 410, 'This guest practice trial has expired.');
            if ((int) $attempt->current_module_id !== $moduleId && $action !== 'release') {
                throw new ConflictHttpException('This module is not active for the test attempt.');
            }

            $module = Module::findOrFail($attempt->current_module_id ?: $moduleId);
            $isChained = $attempt->runsOnChainedClock();
            $newToken = null;

            if ($action === 'claim') {
                if ($attempt->attempt_controller_token_hash !== null) {
                    if (! $this->hasActiveControllerLease($attempt) && ! $isChained && $attempt->current_module_started_at) {
                        $this->pausePracticeClockForControl($attempt, $module);
                    }
                    throw new ConflictHttpException('attempt_in_use');
                }
                if (! $isChained && ! $attempt->current_module_paused && ! $attempt->current_module_started_at
                    && $this->pendingBreak($attempt, $module) === null) {
                    $attempt->current_module_started_at = now();
                    $attempt->current_module_elapsed_seconds ??= 0;
                    $attempt->save();
                }
                $newToken = $this->rotateAttemptController($attempt);
            } elseif ($action === 'takeover') {
                if (! $isChained && $attempt->current_module_started_at) {
                    $this->pausePracticeClockForControl($attempt, $module);
                }
                $newToken = $this->rotateAttemptController($attempt);
            } else {
                $this->assertAttemptController($attempt, $token);

                if ($action === 'pause') {
                    if ($isChained) {
                        throw new ConflictHttpException('continuous_clock');
                    }
                    $this->pausePracticeClockForControl($attempt, $module);
                    $newToken = $this->rotateAttemptController($attempt);
                } elseif ($action === 'resume') {
                    $leaseExpired = ! $isChained && ! $attempt->current_module_paused
                        && (! $attempt->attempt_controller_last_seen_at
                            || $attempt->attempt_controller_last_seen_at->lt(now()->subSeconds(45)));
                    if ($leaseExpired) {
                        $attempt->current_module_started_at = null;
                        $attempt->current_module_paused = true;
                        $newToken = $this->rotateAttemptController($attempt);
                    } elseif (! $isChained && $attempt->current_module_paused) {
                        $attempt->current_module_started_at = now();
                        $attempt->current_module_paused = false;
                        $newToken = $this->rotateAttemptController($attempt);
                    }
                    $attempt->attempt_controller_last_seen_at = now();
                    $attempt->save();
                } elseif ($action === 'heartbeat') {
                    if (! $isChained && ! $attempt->current_module_paused
                        && $attempt->attempt_controller_last_seen_at
                        && $attempt->attempt_controller_last_seen_at->lt(now()->subSeconds(45))) {
                        $attempt->current_module_started_at = null;
                        $attempt->current_module_paused = true;
                        $newToken = $this->rotateAttemptController($attempt);
                    } elseif (! $isChained && ! $attempt->current_module_paused) {
                        $this->syncElapsed($attempt, $module);
                    }
                    $attempt->attempt_controller_last_seen_at = now();
                    $attempt->save();
                } elseif ($action === 'release') {
                    if (! $isChained && (int) $attempt->current_module_id === $moduleId) {
                        $this->pausePracticeClockForControl($attempt, $module);
                    }
                    $attempt->attempt_controller_token_hash = null;
                    $attempt->attempt_controller_last_seen_at = null;
                    $attempt->save();
                }
            }

            return $this->timingSnapshot($attempt, $module) + [
                'status' => ! $isChained && $attempt->current_module_paused ? 'paused' : 'active',
                'token' => $newToken,
            ];
        });
    }

    public function assertAttemptController(UserTest $attempt, ?string $token): void
    {
        if (! $token || ! $attempt->attempt_controller_token_hash
            || ! hash_equals($attempt->attempt_controller_token_hash, hash('sha256', $token))) {
            throw new ConflictHttpException('controller_lost');
        }
    }

    private function assertCurrentPracticeLease(UserTest $attempt, string $token): void
    {
        $this->assertAttemptController($attempt, $token);
        if ($attempt->runsOnChainedClock()) {
            return;
        }
        if ($attempt->current_module_paused || ! $attempt->current_module_started_at) {
            throw new ConflictHttpException('practice_paused');
        }
        if (! $attempt->attempt_controller_last_seen_at
            || $attempt->attempt_controller_last_seen_at->lt(now()->subSeconds(45))) {
            $attempt->current_module_started_at = null;
            $attempt->current_module_paused = true;
            $attempt->save();
            throw new ConflictHttpException('practice_paused');
        }
    }

    private function hasActiveControllerLease(UserTest $attempt): bool
    {
        return $attempt->attempt_controller_token_hash !== null
            && $attempt->attempt_controller_last_seen_at?->greaterThan(now()->subSeconds(45));
    }

    private function rotateAttemptController(UserTest $attempt): string
    {
        $token = bin2hex(random_bytes(32));
        $attempt->attempt_controller_token_hash = hash('sha256', $token);
        $attempt->attempt_controller_last_seen_at = now();
        $attempt->save();

        return $token;
    }

    private function pausePracticeClock(UserTest $attempt, Module $module): void
    {
        if (! $attempt->runsOnChainedClock() && $attempt->current_module_started_at) {
            $this->syncElapsed($attempt, $module);
        }

        $attempt->current_module_started_at = null;
        $attempt->current_module_paused = ! $attempt->runsOnChainedClock();
        $attempt->save();
    }

    private function pausePracticeClockForControl(UserTest $attempt, Module $module): void
    {
        if ($this->hasActiveControllerLease($attempt)) {
            $this->pausePracticeClock($attempt, $module);

            return;
        }

        $attempt->current_module_started_at = null;
        $attempt->current_module_paused = true;
        $attempt->save();
    }

    /**
     * @return array<string, mixed>
     */
    public function timingSnapshot(UserTest $attempt, Module $module): array
    {
        return ['module_id' => (int) $module->id] + $this->timing($attempt, $module);
    }

    public function deadline(UserTest $attempt, Module $module): ?CarbonInterface
    {
        if (! $attempt->current_module_started_at) {
            return null;
        }

        $durationSeconds = $this->durationSeconds($module);
        $seconds = $attempt->runsOnChainedClock()
            ? $durationSeconds
            : max(0, $durationSeconds - (int) ($attempt->current_module_elapsed_seconds ?? 0));

        return $attempt->current_module_started_at->copy()->addSeconds($seconds);
    }

    /**
     * @return array<string, mixed>
     */
    public function syncElapsed(UserTest $attempt, Module $module): array
    {
        $timing = $this->timing($attempt, $module);

        if ($attempt->current_module_started_at) {
            $attempt->current_module_elapsed_seconds = $timing['elapsed_seconds'];
            if (! $attempt->runsOnChainedClock()) {
                $attempt->current_module_started_at = now();
            }
            if ($attempt->exists) {
                $attempt->save();
            }
        }

        return $timing;
    }

    /**
     * @return array{duration_seconds: int, remaining_seconds: int, break_ends_at: string}|null
     */
    public function pendingBreak(UserTest $attempt, Module $module): ?array
    {
        if ($attempt->status !== 'in_progress' || (int) $attempt->current_module_id !== (int) $module->id) {
            return null;
        }

        $receipt = UserTestModuleSubmission::where('user_test_id', $attempt->id)
            ->where('issued_next_module_id', $module->id)
            ->latest('id')
            ->first();

        if (! $receipt || empty($receipt->result['is_section_break'])) {
            return null;
        }

        $result = $receipt->result;
        $durationSeconds = (int) ($result['break_duration_seconds'] ?? 600);
        if ($durationSeconds <= 0) {
            return null;
        }

        $breakEndsAtIso = $result['break_ends_at'] ?? null;
        $breakEndsAt = $breakEndsAtIso ? Carbon::parse($breakEndsAtIso) : null;
        $now = now();

        if ($attempt->runsOnChainedClock()) {
            if ($attempt->current_module_started_at && $attempt->current_module_started_at->isFuture()) {
                $remainingSeconds = (int) ceil(max(0, $attempt->current_module_started_at->getTimestamp() - $now->getTimestamp()));

                return [
                    'duration_seconds' => $durationSeconds,
                    'remaining_seconds' => $remainingSeconds,
                    'break_ends_at' => $attempt->current_module_started_at->toIso8601String(),
                ];
            }

            return null;
        }

        if ($attempt->current_module_started_at === null && $breakEndsAt && $breakEndsAt->isFuture()) {
            $remainingSeconds = (int) ceil(max(0, $breakEndsAt->getTimestamp() - $now->getTimestamp()));

            return [
                'duration_seconds' => $durationSeconds,
                'remaining_seconds' => $remainingSeconds,
                'break_ends_at' => $breakEndsAt->toIso8601String(),
            ];
        }

        return null;
    }

    public function isPendingBreak(UserTest $attempt, Module $module): bool
    {
        return $this->pendingBreak($attempt, $module) !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function resumeBreak(int $userTestId, int $moduleId, ?int $userId = null, ?string $controllerToken = null): array
    {
        return DB::transaction(function () use ($userTestId, $moduleId, $userId, $controllerToken) {
            $query = UserTest::where('id', $userTestId);
            if ($userId !== null) {
                $query->where('user_id', $userId);
            }
            $attempt = $query->lockForUpdate()->first();

            if (! $attempt || $attempt->status !== 'in_progress') {
                throw new AuthorizationException('This test attempt is no longer available.');
            }
            if ($controllerToken !== null) {
                $this->assertAttemptController($attempt, $controllerToken);
            }
            abort_if($attempt->isGuestTrialExpired(), 410, 'This guest practice trial has expired.');
            $attempt->renewGuestTrialActivity();

            $module = Module::findOrFail($moduleId);
            $belongsToAttemptTest = $module->sections()->where('sections.test_id', $attempt->test_id)->exists()
                || ($module->section_id && Section::whereKey($module->section_id)
                    ->where('test_id', $attempt->test_id)->exists());
            if (! $belongsToAttemptTest) {
                throw new AuthorizationException('This module does not belong to the active test attempt.');
            }

            if ((int) $attempt->current_module_id !== (int) $module->id) {
                throw new ConflictHttpException('This module is not active for the test attempt.');
            }

            $pending = $this->pendingBreak($attempt, $module);
            if ($pending !== null) {
                $attempt->forceFill([
                    'current_module_started_at' => now(),
                    'current_module_elapsed_seconds' => 0,
                    'current_module_paused' => false,
                ])->save();
            } elseif ($attempt->current_module_started_at === null) {
                $attempt->forceFill([
                    'current_module_started_at' => now(),
                    'current_module_elapsed_seconds' => 0,
                ])->save();
            }

            return $this->timingSnapshot($attempt, $module) + [
                'status' => ! $attempt->runsOnChainedClock() && $attempt->current_module_paused ? 'paused' : 'active',
            ];
        });
    }

    // ==========================================
    // Module Progression
    // ==========================================

    public function firstModule(Test $test, ?UserTest $attempt = null): ?Module
    {
        if ($attempt && $attempt->attempt_type === 'section' && $attempt->section_type) {
            $sectionType = $attempt->section_type === 'reading_writing' ? Section::TYPE_RW : Section::TYPE_MATH;
            $section = $test->relationLoaded('sections')
                ? $test->sections->firstWhere('type', $sectionType)
                : $test->sections()->where('type', $sectionType)->first();
        } else {
            $section = $test->relationLoaded('sections')
                ? $test->sections->sortBy('order')->first()
                : $test->sections()->orderBy('order')->first();
        }

        if (! $section) {
            return null;
        }

        if ($section->relationLoaded('modules')) {
            return $section->modules->sortBy('order')->first();
        }

        return $section->modules()
            ->reorder()
            ->orderBy('modules.order')
            ->orderBy('modules.id')
            ->first();
    }

    public function issueInitialModule(UserTest $attempt, Test $test): Module
    {
        if ($attempt->current_module_id) {
            return $attempt->currentModule()->firstOrFail();
        }

        $module = $this->firstModule($test, $attempt);
        if (! $module) {
            throw new UnprocessableEntityHttpException('Test has no module.');
        }

        $this->bindInitialModule($attempt, $module);

        return $module;
    }

    public function assertIssued(UserTest $attempt, Module $module): void
    {
        if (! $attempt->current_module_id) {
            $this->bindInitialModule($attempt, $module);

            return;
        }

        if ((int) $attempt->current_module_id !== (int) $module->id) {
            throw new ConflictHttpException('This module is not active for the test attempt.');
        }
    }

    private function bindInitialModule(UserTest $attempt, Module $module): void
    {
        $attempt->forceFill([
            'current_module_id' => $module->id,
            'current_module_started_at' => $attempt->runsOnChainedClock() ? now() : null,
            'current_module_elapsed_seconds' => 0,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function advance(UserTest $attempt, array $result, ?CarbonInterface $startNextAt = null): ?Module
    {
        if (! empty($result['test_completed'])) {
            $attempt->forceFill([
                'current_module_id' => null,
                'current_module_started_at' => null,
                'current_module_elapsed_seconds' => 0,
                'status' => 'completed',
            ])->save();

            return null;
        }

        $nextModuleUlid = $result['next_module_id'] ?? null;
        if (! $nextModuleUlid) {
            throw new \RuntimeException('Successful scoring result did not issue a next module.');
        }

        $nextModule = Module::query()
            ->where('ulid', $nextModuleUlid)
            ->whereHas('sections', fn ($sections) => $sections->where('test_id', $attempt->test_id))
            ->firstOrFail();

        $attempt->forceFill([
            'current_module_id' => $nextModule->id,
            'current_module_started_at' => $attempt->runsOnChainedClock()
                ? ($startNextAt?->copy() ?? now())
                : null,
            'current_module_elapsed_seconds' => 0,
        ])->save();

        return $nextModule;
    }

    // ==========================================
    // Answer Grading & Persistence
    // ==========================================

    protected function checkAnswer(Question $question, mixed $userAnswer): bool
    {
        $type = (string) $question->question_type;
        if ($type === 'multiple_choice') {
            $correctChoice = $question->answerChoices->where('is_correct', true)->first();

            return $correctChoice && trim($correctChoice->label) === trim((string) $userAnswer);
        }

        if ($type !== 'student_produced_response' && $type !== 'spr') {
            throw new \InvalidArgumentException("Unsupported question type: {$type}");
        }

        $submitted = trim((string) $userAnswer);
        $submittedNumber = $this->parseNumericAnswer($submitted);

        foreach ($question->sprCorrectAnswers as $accepted) {
            $acceptedText = trim((string) $accepted->answer);
            $acceptedNumber = $this->parseNumericAnswer($acceptedText);

            if ($submittedNumber !== null && $acceptedNumber !== null) {
                $tolerance = max(0.0, (float) ($accepted->tolerance ?? 0.0001));

                if (abs($submittedNumber - $acceptedNumber) <= $tolerance) {
                    return true;
                }

                continue;
            }

            if ($acceptedText === $submitted) {
                return true;
            }
        }

        return false;
    }

    protected function parseNumericAnswer(string $value): ?float
    {
        $value = trim(str_replace(["\u{2212}", "\u{2013}"], '-', $value));
        if ($value === '') {
            return null;
        }

        if (preg_match('/^([+-]?\d+)\s+(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)$/', $value, $matches)) {
            $whole = (float) $matches[1];
            $numerator = (float) $matches[2];
            $denominator = (float) $matches[3];
            if ($denominator == 0.0) {
                return null;
            }

            $fraction = $numerator / $denominator;

            return $whole < 0 ? $whole - $fraction : $whole + $fraction;
        }

        if (preg_match('/^([+-]?(?:\d+(?:\.\d*)?|\.\d+))\s*\/\s*([+-]?(?:\d+(?:\.\d*)?|\.\d+))$/', $value, $matches)) {
            $denominator = (float) $matches[2];
            if ($denominator == 0.0) {
                return null;
            }

            return (float) $matches[1] / $denominator;
        }

        if (! is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        return is_finite($number) ? $number : null;
    }

    /**
     * @param  array<string|int, mixed>  $answers
     */
    private function validateAnswers(Module $module, array $answers): void
    {
        foreach (array_keys($answers) as $id) {
            if (! ctype_digit((string) $id)) {
                throw ValidationException::withMessages([
                    'answers' => 'Submitted answers contain invalid question ids.',
                ]);
            }
        }

        $numericQuestionIds = array_values(array_unique(array_map('intval', array_keys($answers))));
        if (! empty($numericQuestionIds)) {
            $validCount = $module->questions()
                ->whereIn('questions.id', $numericQuestionIds)
                ->count();

            if ($validCount !== count($numericQuestionIds)) {
                throw ValidationException::withMessages([
                    'answers' => 'Submitted answers include questions outside the current module.',
                ]);
            }
        }
    }

    /**
     * @return array{0: UserTest, 1: Module}
     */
    public function resolveActiveModule(int $userTestId, int $moduleId, ?int $userId = null, bool $allowReceipt = false): array
    {
        $query = UserTest::where('id', $userTestId);
        if ($userId !== null) {
            $query->where('user_id', $userId);
        }
        $attempt = $query->first();

        if (! $attempt) {
            if ($allowReceipt) {
                $aliasQuery = UserTestMergeAlias::where('source_user_test_id', $userTestId);
                if ($userId !== null) {
                    $aliasQuery->where(function ($q) use ($userId) {
                        $q->where('user_id', $userId)
                            ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('users')->where('id', $userId)->where('role', 'admin'));
                    });
                }
                $alias = $aliasQuery->first();
                if ($alias) {
                    abort_if($alias->isGuestTrialExpired(), 410, 'This guest practice trial has expired.');

                    if ($alias->receiptFor($moduleId) !== null) {
                        $module = Module::with(['section.test', 'questions'])->findOrFail($moduleId);
                        $syntheticAttempt = new UserTest;
                        $syntheticAttempt->id = $alias->source_user_test_id;
                        $syntheticAttempt->ulid = $alias->source_ulid;
                        $syntheticAttempt->user_id = $alias->user_id;
                        $syntheticAttempt->test_id = (int) ($module->relationLoaded('section') && $module->section ? $module->section->test_id : 0);
                        $syntheticAttempt->status = 'completed';
                        $syntheticAttempt->exists = false;

                        return [$syntheticAttempt, $module];
                    }
                }
            }

            throw new AuthorizationException('This test attempt is no longer available.');
        }

        if ($attempt->status !== 'in_progress' && ! $allowReceipt) {
            throw new AuthorizationException('This test attempt is no longer available.');
        }
        abort_if($attempt->isGuestTrialExpired(), 410, 'This guest practice trial has expired.');

        $module = Module::with(['section.test', 'questions'])->findOrFail($moduleId);
        $section = $module->section;

        if (! $section || (int) $section->test_id !== (int) $attempt->test_id) {
            throw new AuthorizationException('This module does not belong to the active test attempt.');
        }

        if ((int) $attempt->current_module_id !== (int) $module->id) {
            if ($allowReceipt) {
                $receipt = UserTestModuleSubmission::where('user_test_id', $attempt->id)
                    ->where('module_id', $module->id)
                    ->first();

                if ($receipt && (
                    ($attempt->status === 'in_progress' && (int) $receipt->issued_next_module_id === (int) $attempt->current_module_id)
                    || ($attempt->status === 'completed' && ! empty($receipt->result['test_completed']))
                )) {
                    return [$attempt, $module];
                }
            }

            Log::channel('queue')->info('conflict.module_mismatch', [
                'user_test_id' => $attempt->id,
                'requested_module_id' => (int) $module->id,
                'current_module_id' => (int) $attempt->current_module_id,
                'attempt_status' => $attempt->status,
            ]);

            throw new ConflictHttpException('This module is not active for the test attempt.');
        }

        return [$attempt, $module];
    }

    /**
     * @param  array<string|int, mixed>  $submittedAnswers
     * @param  array<string|int, mixed>  $submittedTimes
     */
    private function saveModuleAnswers(
        UserTest $attempt,
        Module $module,
        array $submittedAnswers,
        array $submittedTimes = [],
        bool $onlyMissing = false
    ): int {
        $questions = $module->relationLoaded('questions')
            ? $module->questions
            : $module->questions()
                ->with(['answerChoices', 'sprCorrectAnswers', 'passage', 'explanation'])
                ->get();
        $questions->loadMissing(['answerChoices', 'sprCorrectAnswers', 'passage', 'explanation']);
        $existingQuestionIds = $onlyMissing
            ? UserTestAnswer::where('user_test_id', $attempt->id)
                ->where('module_id', $module->id)
                ->pluck('question_id')
                ->all()
            : [];

        $savedCount = 0;
        $upsertData = [];

        foreach ($questions as $question) {
            if ($onlyMissing && in_array((int) $question->id, $existingQuestionIds, true)) {
                continue;
            }

            $questionId = (int) $question->id;
            $answer = $submittedAnswers[$questionId] ?? null;

            $normalizedAnswer = $answer === null ? null : trim((string) $answer);
            if ($normalizedAnswer === '') {
                $normalizedAnswer = null;
            }
            $isCorrect = $normalizedAnswer !== null
                ? $this->checkAnswer($question, $normalizedAnswer)
                : false;

            $snapshot = [
                'stem' => $question->stem,
                'question_type' => $question->question_type,
                'difficulty' => $question->difficulty,
                'is_pretest' => (bool) $question->is_pretest,
                'skill_domain' => $question->skill_domain,
                'skill_subdomain' => $question->skill_subdomain,
                'spr_hint' => $question->spr_hint,
                'module_position' => $question->pivot?->position,
                'calculator_allowed' => (bool) $question->calculator_allowed,
                'expected_time' => $question->expected_time,
                'irt_a' => (float) $question->irt_a,
                'irt_b' => (float) $question->irt_b,
                'irt_c' => (float) $question->irt_c,
                'irt_calibration_status' => $question->irt_calibration_status ?? 'provisional',
                'irt_calibration_version' => $question->irt_calibration_version,
                'section_type' => $question->section_type,
                'passage' => $question->passage ? [
                    'content' => $question->passage->content,
                ] : null,
                'choices' => $question->answerChoices->map(fn ($choice) => [
                    'label' => $choice->label,
                    'content' => $choice->content,
                    'is_correct' => (bool) $choice->is_correct,
                    'order' => $choice->order,
                ])->toArray(),
                'spr_answers' => $question->sprCorrectAnswers->map(fn ($ans) => [
                    'answer' => $ans->answer,
                    'answer_type' => $ans->answer_type,
                    'tolerance' => $ans->tolerance,
                ])->toArray(),
                'explanation' => $question->explanation ? [
                    'explanation' => $question->explanation->explanation,
                    'rationale_a' => $question->explanation->rationale_a,
                    'rationale_b' => $question->explanation->rationale_b,
                    'rationale_c' => $question->explanation->rationale_c,
                    'rationale_d' => $question->explanation->rationale_d,
                ] : null,
            ];

            $row = [
                'user_test_id' => $attempt->id,
                'module_id' => $module->id,
                'question_id' => (int) $questionId,
                'selected_answer' => $normalizedAnswer,
                'is_correct' => $isCorrect,
                'time_spent' => (int) ($submittedTimes[$questionId] ?? 0),
                'question_snapshot' => json_encode($snapshot),
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $upsertData[] = $row;
            $savedCount++;
        }

        if (! empty($upsertData)) {
            $uniqueBy = ['user_test_id', 'module_id', 'question_id'];

            UserTestAnswer::upsert(
                $upsertData,
                $uniqueBy,
                ['selected_answer', 'is_correct', 'time_spent', 'updated_at', 'question_snapshot']
            );
        }

        return $savedCount;
    }

    // ==========================================
    // Autosave & Submit Operations
    // ==========================================

    /**
     * Cache key marking "a submission for this attempt+module is being processed".
     */
    public static function submitMarkerKey(int $userTestId, int $moduleId): string
    {
        return "module_submit_active_{$userTestId}_{$moduleId}";
    }

    /**
     * @param  array<string|int, mixed>  $answers
     * @param  array<string|int, mixed>  $questionTimes
     * @return array<string, mixed>
     */
    public function autosave(
        UserTest $attempt,
        Module $module,
        array $answers = [],
        array $questionTimes = [],
        ?string $controllerToken = null
    ): array {
        return DB::transaction(function () use ($attempt, $module, $answers, $questionTimes, $controllerToken) {
            $lockedAttempt = $attempt;
            if ($attempt->exists) {
                $lockedAttempt = UserTest::where('id', $attempt->id)->lockForUpdate()->first();
                if (! $lockedAttempt || $lockedAttempt->status !== 'in_progress') {
                    throw new AuthorizationException('This test attempt is no longer available.');
                }
                abort_if($lockedAttempt->isGuestTrialExpired(), 410, 'This guest practice trial has expired.');

                if ((int) $lockedAttempt->current_module_id !== (int) $module->id) {
                    throw new ConflictHttpException('This module is not active for the test attempt.');
                }

                if ($controllerToken !== null) {
                    $this->assertAttemptController($lockedAttempt, $controllerToken);
                    $this->assertCurrentPracticeLease($lockedAttempt, $controllerToken);
                }

                if ($this->isPendingBreak($lockedAttempt, $module)) {
                    throw new ConflictHttpException('break_pending');
                }
            }

            if (Cache::has(self::submitMarkerKey((int) $lockedAttempt->id, (int) $module->id))) {
                return ['status' => 'submitting', 'expired' => false, 'saved_count' => 0];
            }

            $timing = $this->syncElapsed($lockedAttempt, $module);
            if ($timing['expired']) {
                return ['status' => 'expired', 'expired' => true, 'saved_count' => 0];
            }

            $savedCount = 0;
            if (! empty($answers) || ! empty($questionTimes)) {
                $this->validateAnswers($module, $answers);
                $savedCount = $this->saveModuleAnswers($lockedAttempt, $module, $answers, $questionTimes);
            }
            if ($controllerToken !== null) {
                $lockedAttempt->attempt_controller_last_seen_at = now();
                $lockedAttempt->save();
            }
            $lockedAttempt->renewGuestTrialActivity();

            return [
                'status' => 'success',
                'expired' => false,
                'saved_count' => $savedCount,
            ];
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function readyResultFor(int $attemptId, int $wantedModuleId): ?array
    {
        try {
            $receiptQuery = UserTestModuleSubmission::where('user_test_id', $attemptId);
            if ($wantedModuleId > 0) {
                $receiptQuery->where('module_id', $wantedModuleId);
            } else {
                $receiptQuery->latest('id');
            }
            $receiptResult = $receiptQuery->value('result');

            if (is_array($receiptResult) && ! isset($receiptResult['error'])) {
                return $receiptResult;
            }
        } catch (\Throwable) {
        }

        if ($wantedModuleId > 0) {
            try {
                $alias = UserTestMergeAlias::where('source_user_test_id', $attemptId)->first();
                $receipt = $alias?->receiptFor($wantedModuleId);
                if (is_array($receipt) && ! isset($receipt['error'])) {
                    return $receipt;
                }
            } catch (\Throwable) {
            }
        }

        try {
            $result = Cache::get("scoring_result_{$attemptId}");

            if (is_array($result) && (! isset($result['scored_module_id']) || (int) $result['scored_module_id'] === $wantedModuleId || $wantedModuleId <= 0)) {
                return $result;
            }
        } catch (\Throwable) {
        }

        return null;
    }

    /**
     * @param  array<string|int, mixed>  $answers
     * @param  array<string|int, mixed>  $questionTimes
     * @return array<string, mixed>
     */
    public function submitModule(
        UserTest $attempt,
        Module $module,
        array $answers = [],
        array $questionTimes = [],
        bool $clientTimedOut = false,
        ?string $controllerToken = null,
    ): array {
        $attemptId = (int) $attempt->id;
        $moduleId = (int) $module->id;

        $alias = UserTestMergeAlias::where('source_user_test_id', $attemptId)->first();
        if ($alias && ($receipt = $alias->receiptFor($moduleId, fallbackTerminal: true)) !== null) {
            return ['status' => 'completed', 'result' => $receipt];
        }

        $lockKey = "module_submit_lock_{$attemptId}_{$moduleId}";
        $lock = Cache::lock($lockKey, (int) config('scoring.lock_ttl'));

        if (! $lock->get()) {
            $ready = $this->readyResultFor($attemptId, $moduleId);
            if ($ready !== null) {
                return ['status' => 'ready', 'result' => $ready];
            }

            Log::channel('queue')->info('conflict.lock_held', [
                'user_test_id' => $attemptId,
                'requested_module_id' => $moduleId,
            ]);

            return ['status' => 'in_flight'];
        }

        $markerKey = self::submitMarkerKey($attemptId, $moduleId);
        Cache::put($markerKey, 1, (int) config('scoring.lock_ttl'));

        $jobDispatched = false;

        try {
            Log::info('submitModule called via AttemptEngine', [
                'user_test_id' => $attemptId,
                'module_id' => $moduleId,
            ]);

            $outcome = DB::transaction(function () use ($attempt, $module, $answers, $questionTimes, $clientTimedOut, $controllerToken) {
                $lockedAttempt = $attempt;
                if ($attempt->exists) {
                    $lockedAttempt = UserTest::where('id', $attempt->id)->lockForUpdate()->first();
                    if (! $lockedAttempt) {
                        throw new AuthorizationException('This test attempt is no longer available.');
                    }
                }

                $receipt = UserTestModuleSubmission::where('user_test_id', $lockedAttempt->id)
                    ->where('module_id', $module->id)
                    ->first();

                if ($receipt) {
                    if (! empty($receipt->result['test_completed']) && $lockedAttempt->status === 'completed') {
                        return ['status' => 'completed', 'result' => $receipt->result];
                    }

                    if ($receipt->issued_next_module_id && (int) $receipt->issued_next_module_id === (int) $lockedAttempt->current_module_id) {
                        return ['status' => 'ready', 'result' => $receipt->result];
                    }

                    Log::channel('queue')->info('conflict.stale_receipt', [
                        'user_test_id' => $lockedAttempt->id,
                        'requested_module_id' => $module->id,
                        'current_module_id' => (int) $lockedAttempt->current_module_id,
                        'issued_next_module_id' => (int) $receipt->issued_next_module_id,
                        'attempt_status' => $lockedAttempt->status,
                    ]);

                    throw new ConflictHttpException('This submission is stale because the attempt has already progressed.');
                }

                $alias = UserTestMergeAlias::where('source_user_test_id', $lockedAttempt->id)->first();
                if ($alias && ($receipt = $alias->receiptFor($module->id, fallbackTerminal: true)) !== null) {
                    return ['status' => 'completed', 'result' => $receipt];
                }

                if ($lockedAttempt->status !== 'in_progress') {
                    throw new AuthorizationException('This test attempt is no longer available.');
                }
                if ($controllerToken !== null) {
                    $this->assertAttemptController($lockedAttempt, $controllerToken);
                    $this->assertCurrentPracticeLease($lockedAttempt, $controllerToken);
                }
                abort_if($lockedAttempt->isGuestTrialExpired(), 410, 'This guest practice trial has expired.');
                $lockedAttempt->renewGuestTrialActivity();

                if ($this->isPendingBreak($lockedAttempt, $module)) {
                    throw new ConflictHttpException('break_pending');
                }

                $this->validateAnswers($module, $answers);

                $section = $module->section;
                $timedOut = false;
                $nextStartsAt = null;

                $timedOut = $this->syncElapsed($lockedAttempt, $module)['expired'];
                if ($clientTimedOut && ! $timedOut) {
                    return ['status' => 'not_expired', 'timing' => $this->timingSnapshot($lockedAttempt, $module)];
                }
                if ($timedOut && $lockedAttempt->runsOnChainedClock()) {
                    $nextStartsAt = $this->deadline($lockedAttempt, $module);
                }

                $this->saveModuleAnswers(
                    $lockedAttempt,
                    $module,
                    $timedOut ? [] : $answers,
                    $timedOut ? [] : $questionTimes,
                    onlyMissing: $timedOut
                );

                return [
                    'status' => 'proceed',
                    'user_test_id' => $lockedAttempt->id,
                    'module_id' => $module->id,
                    'section_id' => $section?->id,
                    'timed_out' => $timedOut,
                    'next_starts_at' => $nextStartsAt,
                ];
            });

            if ($outcome['status'] === 'not_expired') {
                return $outcome;
            }

            if (in_array($outcome['status'], ['completed', 'ready'], true)) {
                return ['status' => $outcome['status'], 'result' => $outcome['result']];
            }

            $cacheKey = "scoring_result_{$outcome['user_test_id']}";
            Cache::forget($cacheKey);

            if (config('scoring.inline_non_final')) {
                try {
                    if (! $this->isTerminalSubmission($attempt, $module) || $attempt->is_public_trial) {
                        $result = $this->scoreAndAdvance(
                            $outcome['user_test_id'],
                            $outcome['module_id'],
                            $outcome['timed_out'],
                            $outcome['next_starts_at'],
                        );

                        return ['status' => 'ready', 'result' => $result];
                    }
                } catch (\Throwable $e) {
                    Log::channel('queue')->warning('inline_scoring_fell_back_to_queue', [
                        'user_test_id' => $outcome['user_test_id'],
                        'module_id' => $outcome['module_id'],
                        'reason' => $e->getMessage(),
                    ]);
                }
            }

            ScoreModuleJob::dispatch(
                $outcome['user_test_id'],
                $outcome['module_id'],
                $outcome['section_id'],
                $outcome['timed_out'],
                $lockKey,
                $lock->owner(),
                startNextAtIso: $outcome['next_starts_at']?->toIso8601String(),
            );
            $jobDispatched = true;

            $cached = Cache::get($cacheKey);
            if ($cached !== null) {
                return ['status' => 'ready', 'result' => $cached];
            }

            return ['status' => 'scoring', 'message' => 'Scoring in progress...'];
        } finally {
            if (! $jobDispatched) {
                Cache::forget($markerKey);
                $lock->release();
            }
        }
    }

    /**
     * Score a submitted module, advance the attempt, and record the outcome.
     *
     * Progression, finalization, merging, receipt persistence, and source deletion
     * are atomic in one transaction with locks acquired in ascending order.
     *
     * @return array<string, mixed>
     */
    public function scoreAndAdvance(int $userTestId, int $moduleId, bool $timedOut, ?CarbonInterface $startNextAt = null): array
    {
        $cacheKey = "scoring_result_{$userTestId}";
        $resultTtl = (int) config('scoring.result_ttl', 900);

        // Check durable receipts before mutation. Replays return the recorded outcome without recalculating scores or resetting clocks.
        try {
            $durable = $this->readyResultFor($userTestId, $moduleId);
            if ($durable !== null && ! isset($durable['error'])) {
                try {
                    Cache::put($cacheKey, $durable, $resultTtl);
                    Cache::forget(self::submitMarkerKey($userTestId, $moduleId));
                } catch (\Throwable) {
                }

                return $durable;
            }
        } catch (\Throwable) {
        }

        // Single transaction for progression, finalization, merging, receipt persistence, and source deletion.
        $result = DB::transaction(function () use ($userTestId, $moduleId, $timedOut, $startNextAt) {
            $ownerId = DB::table('user_tests')->where('id', $userTestId)->value('user_id');
            if (! $ownerId) {
                $alias = UserTestMergeAlias::where('source_user_test_id', $userTestId)->lockForUpdate()->first();
                $receipt = $alias?->receiptFor($moduleId, fallbackTerminal: true);
                if ($receipt !== null) {
                    return $receipt;
                }

                throw new \RuntimeException('Test attempt not found.');
            }

            // Acquire owner lock first
            $owner = User::withTrashed()->whereKey($ownerId)->lockForUpdate()->first();

            // Re-check durable receipt under lock using current reads
            $existing = UserTestModuleSubmission::where('user_test_id', $userTestId)
                ->where('module_id', $moduleId)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return $existing->result;
            }

            $alias = UserTestMergeAlias::where('source_user_test_id', $userTestId)
                ->lockForUpdate()
                ->first();
            $receipt = $alias?->receiptFor($moduleId, fallbackTerminal: true);
            if ($receipt !== null) {
                return $receipt;
            }

            $userTest = UserTest::where('id', $userTestId)->lockForUpdate()->first();
            if (! $userTest) {
                throw new \RuntimeException('Test attempt not found.');
            }
            if ($owner) {
                $userTest->setRelation('user', $owner);
            }

            $attempt = $userTest;

            if ($attempt->status === 'completed') {
                $latest = UserTestModuleSubmission::where('user_test_id', $attempt->id)
                    ->latest('id')
                    ->lockForUpdate()
                    ->value('result');
                if ($latest !== null) {
                    return $latest;
                }

                return ['status' => 'success', 'test_completed' => true] + $this->completionDestination($attempt);
            }

            if ($attempt->status !== 'in_progress') {
                throw new AuthorizationException('This test attempt is no longer available.');
            }

            $module = Module::findOrFail($moduleId);
            $test = Test::with(['sections.modules.questions' => fn ($query) => $query->select([
                'questions.id',
                'questions.is_pretest',
                'questions.irt_a',
                'questions.irt_b',
                'questions.irt_c',
            ])])->findOrFail($attempt->test_id);

            $shape = $this->structures->validate($test);
            $section = $shape['sections']->first(fn ($candidate) => $candidate->modules->contains('id', $module->id));
            if (! $section) {
                throw new \RuntimeException('Submitted module is outside the validated test structure.');
            }

            $flow = $shape['flows']->get($section->id);
            $result = null;

            if ($flow === TestStructureService::FLOW_ADAPTIVE && (int) $module->module_number === 1) {
                $result = $this->routeAdaptive($attempt, $test, $section, $module);
            } elseif ($flow === TestStructureService::FLOW_LINEAR) {
                $modules = $this->structures->orderedModules($section);
                $index = $modules->search(fn ($m) => (int) $m->id === (int) $module->id);
                if ($index !== false && $modules->has($index + 1)) {
                    $result = $this->nextModuleResult($modules->get($index + 1), 'Moving to the next module.');
                }
            }

            $isTestCompleted = false;
            $isSectionCompleted = false;

            if ($result === null) {
                if ($attempt->attempt_type === 'section') {
                    $isSectionCompleted = true;
                    $isTestCompleted = true;
                } else {
                    $nextSection = $shape['sections']->first(fn ($candidate) => (int) $candidate->order > (int) $section->order);
                    if ($nextSection) {
                        $next = $this->structures->orderedModules($nextSection)->first();
                        $breakMinutes = (int) $test->break_duration_minutes;
                        $breakDurationSeconds = max(0, $breakMinutes * 60);

                        $result = $this->nextModuleResult(
                            $next,
                            'Section completed. Moving to the next section.',
                            isSectionBreak: true,
                            breakDurationSeconds: $breakDurationSeconds
                        );
                    } else {
                        $isTestCompleted = true;
                    }
                }
            }

            if ($result === null) {
                $result = [];
            }

            $result['timed_out'] = $timedOut;
            $result['scored_module_id'] = $moduleId;

            if (! empty($result['is_section_break'])) {
                $breakDurationSeconds = (int) ($result['break_duration_seconds'] ?? 600);
                $breakAnchor = ($timedOut && $startNextAt) ? $startNextAt->copy() : now();
                $breakEndsAt = $breakAnchor->copy()->addSeconds($breakDurationSeconds);
                $result['break_ends_at'] = $breakEndsAt->toIso8601String();
                $result['remaining_break_seconds'] = max(0, (int) ceil($breakEndsAt->getTimestamp() - now()->getTimestamp()));
                if ($attempt->runsOnChainedClock()) {
                    $startNextAt = $breakEndsAt;
                }
            }

            if ($isTestCompleted) {
                $this->finalize($attempt, $test);
                $result['status'] = 'success';
                $result['test_completed'] = true;
                $result['message'] = $isSectionCompleted ? 'Section completed.' : 'Test completed.';

                try {
                    UserTestModuleSubmission::create([
                        'user_test_id' => $attempt->id,
                        'module_id' => $moduleId,
                        'issued_next_module_id' => null,
                        'result' => $result + $this->completionDestination($attempt),
                        'submitted_at' => now(),
                    ]);
                } catch (UniqueConstraintViolationException) {
                }

                $opposite = null;
                $oppositeHasFresh = false;
                $supportsSectionPractice = $this->supportsSectionPractice($test);
                if ($isSectionCompleted && $supportsSectionPractice && ! $attempt->is_public_trial && $attempt->exam_session_id === null) {
                    $mergeState = $this->sectionMergeState(
                        (int) $attempt->user_id,
                        $test,
                        lockForUpdate: true,
                        excludeAttemptId: (int) $attempt->id,
                    );
                    $isRwSection = $attempt->section_type === Section::TYPE_RW;
                    $sameCandidates = $mergeState[$isRwSection ? 'rw_candidates' : 'math_candidates'];
                    $oppositeCandidates = $mergeState[$isRwSection ? 'math_candidates' : 'rw_candidates'];
                    $oppositeHasFresh = $mergeState[$isRwSection ? 'has_fresh_math' : 'has_fresh_rw'];

                    // Silent auto-merge only when there is a clean 1+1 fresh pair with no leftover or retake ambiguity.
                    if ($sameCandidates->isEmpty()
                        && $oppositeCandidates->count() === 1
                        && $oppositeHasFresh) {
                        $opposite = $oppositeCandidates->first();
                        if ($opposite && $owner) {
                            $opposite->setRelation('user', $owner);
                        }
                    }
                }

                $destinationAttempt = $attempt;
                $didAutoMerge = false;

                if ($isSectionCompleted && $opposite && $opposite->status === 'completed' && $opposite->attempt_type === 'section'
                    && ! UserTestMergeAlias::where('source_user_test_id', $opposite->id)->lockForUpdate()->exists()
                    && ! UserTestMergeAlias::where('source_user_test_id', $attempt->id)->lockForUpdate()->exists()) {
                    $destinationAttempt = $this->mergeSectionAttempts($attempt, $opposite, $test);
                    $didAutoMerge = true;
                }

                $destinationPayload = $this->completionDestination($destinationAttempt);
                if ($isSectionCompleted && $supportsSectionPractice && ! $didAutoMerge
                    && ! $attempt->is_public_trial
                    && $attempt->assignment_id === null
                    && $attempt->exam_session_id === null
                    && ! $owner?->is_guest) {
                    $destinationPayload['redirect_url'] = route('student.scores.show', $destinationAttempt, false);
                    if ($oppositeHasFresh) {
                        $result['requires_merge'] = true;
                    }
                }

                $result += $destinationPayload;

                if ($attempt->exists) {
                    UserTestModuleSubmission::where('user_test_id', $attempt->id)
                        ->where('module_id', $moduleId)
                        ->update(['result' => $result]);
                }

                return $result;
            }

            $nextModule = $this->advance($attempt, $result, $startNextAt);
            try {
                UserTestModuleSubmission::create([
                    'user_test_id' => $attempt->id,
                    'module_id' => $moduleId,
                    'issued_next_module_id' => $nextModule?->id,
                    'result' => $result,
                    'submitted_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
            }

            return $result;
        });

        // Publish cache results after commit; cache failures cannot override durable success.
        try {
            Cache::put($cacheKey, $result, $resultTtl);
        } catch (\Throwable $e) {
            Log::warning('Failed to cache scoring result', ['error' => $e->getMessage()]);
        }
        try {
            Cache::forget(self::submitMarkerKey($userTestId, $moduleId));
        } catch (\Throwable) {
        }

        return $result;
    }

    /**
     * Cache the generic failure payload. Shared so the inline path, the job's
     * catch block and its failed() hook all report the same shape.
     */
    /**
     * @return array<string, mixed>
     */
    public function recordFailure(int $userTestId, int $moduleId, \Throwable $e, string $context): array
    {
        Log::error($context, [
            'user_test_id' => $userTestId,
            'module_id' => $moduleId,
            'exception' => $e,
        ]);

        $durable = $this->readyResultFor($userTestId, $moduleId);
        if ($durable !== null && ! isset($durable['error'])) {
            return $durable;
        }

        $payload = [
            'status' => 'error',
            'error' => 'Server error during submission.',
            'message' => 'An unexpected server error occurred.',
            'scored_module_id' => $moduleId,
        ];

        try {
            Cache::put("scoring_result_{$userTestId}", $payload, (int) config('scoring.result_ttl', 900));
        } catch (\Throwable) {
        }
        try {
            Cache::forget(self::submitMarkerKey($userTestId, $moduleId));
        } catch (\Throwable) {
        }

        return $payload;
    }

    // ==========================================
    // Cascade & Expired Submissions
    // ==========================================

    private function submitOmittedModule(UserTest $attempt, Module $module, ?CarbonInterface $deadline = null): bool
    {
        $lockKey = "module_submit_lock_{$attempt->id}_{$module->id}";
        $lock = Cache::lock($lockKey, (int) config('scoring.lock_ttl'));

        if (! $lock->get()) {
            return false;
        }

        $markerKey = self::submitMarkerKey($attempt->id, $module->id);
        Cache::put($markerKey, 1, (int) config('scoring.lock_ttl'));

        try {
            if (UserTestModuleSubmission::where('user_test_id', $attempt->id)->where('module_id', $module->id)->exists()) {
                Log::channel('queue')->warning('omitted_submit.stuck_receipt', [
                    'user_test_id' => $attempt->id,
                    'module_id' => $module->id,
                ]);

                return false;
            }

            DB::transaction(function () use ($attempt, $module) {
                $this->syncElapsed($attempt, $module);
                $this->saveModuleAnswers($attempt, $module, [], [], onlyMissing: true);
            });

            Cache::forget("scoring_result_{$attempt->id}");

            $result = $this->scoreAndAdvance(
                $attempt->id,
                $module->id,
                timedOut: true,
                startNextAt: $deadline,
            );

            if (isset($result['error'])) {
                Log::channel('queue')->error('omitted_submit.scoring_failed', [
                    'user_test_id' => $attempt->id,
                    'module_id' => $module->id,
                ]);

                return false;
            }

            Log::channel('queue')->info('omitted_submit.module_submitted', [
                'user_test_id' => $attempt->id,
                'module_id' => $module->id,
                'deadline' => $deadline?->toIso8601String(),
                'test_completed' => (bool) ($result['test_completed'] ?? false),
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::channel('queue')->error('omitted_submit.exception', [
                'user_test_id' => $attempt->id,
                'module_id' => $module->id,
                'exception' => $e,
            ]);

            return false;
        } finally {
            Cache::forget($markerKey);
            $lock->release();
        }
    }

    public function cascadeExpire(
        UserTest $attempt,
        ?CarbonInterface $deadline = null,
        bool $force = false
    ): int {
        if (! $force && (! $attempt->runsOnChainedClock() || $attempt->status !== 'in_progress')) {
            return 0;
        }

        $overallDeadlineExpired = $deadline !== null && $deadline->isPast();
        $submitted = 0;

        for ($step = 0; $step < self::MAX_CASCADE_STEPS; $step++) {
            $attempt->refresh();

            if ($attempt->status !== 'in_progress' || ! $attempt->current_module_id) {
                break;
            }

            $module = Module::find($attempt->current_module_id);
            if (! $module) {
                break;
            }

            $modDeadline = $this->deadline($attempt, $module);
            $isExpired = $force
                || $overallDeadlineExpired
                || ($modDeadline && ! $modDeadline->isFuture());

            if (! $isExpired) {
                break;
            }

            if (! $this->submitOmittedModule($attempt, $module, $modDeadline ?? now())) {
                break;
            }

            $submitted++;
        }

        return $submitted;
    }

    /**
     * Candidate attempts for a cascade sweep: running attempts with chained clocks
     * that have an active module with a started clock.
     *
     * @return Builder<UserTest>
     */
    public function candidateCascadeAttemptsQuery(): Builder
    {
        return UserTest::query()
            ->where(fn ($q) => $q->whereNotNull('assignment_id')->orWhereNotNull('exam_session_id'))
            ->where('status', 'in_progress')
            ->whereNotNull('current_module_id')
            ->whereNotNull('current_module_started_at');
    }

    // ==========================================
    // Progression & Adaptive Routing
    // ==========================================

    /**
     * @return array<string, mixed>
     */
    protected function routeAdaptive(UserTest $attempt, Test $test, Section $section, Module $module): array
    {
        $requestedPath = $this->pipeline->routeAdaptiveModule($attempt, $section, $module);
        $next = $section->modules->first(fn ($candidate) => (int) $candidate->module_number === 2 && $candidate->difficulty_level === $requestedPath);
        $usedFallback = false;
        if (! $next && $test->test_type !== Test::TYPE_ADAPTIVE_FULL) {
            $next = $section->modules->first(fn ($candidate) => (int) $candidate->module_number === 2 && $candidate->difficulty_level !== $requestedPath);
            $usedFallback = $next !== null;
        }
        if (! $next) {
            throw new \RuntimeException('Adaptive test is missing the routed Module 2 path. Convert the draft to Normal Full or restore both branches.');
        }

        $actualPath = $next->difficulty_level;
        $attempt->forceFill($section->type === Section::TYPE_RW ? ['rw_m2_path' => $actualPath] : ['math_m2_path' => $actualPath])->save();

        $result = $this->nextModuleResult($next, "Module 1 submitted. Routed to {$actualPath} Module 2.") + [
            'path' => $requestedPath,
            'actual_path' => $actualPath,
        ];
        if ($usedFallback) {
            $result['fallback_module_id'] = $next->ulid;
        }

        return $result;
    }

    /**
     * @return array{redirect_url: string, results_url: string}
     */
    protected function completionDestination(UserTest $attempt): array
    {
        if ($attempt->is_public_trial) {
            $url = route('public-trial.result', $attempt, false);

            return [
                'redirect_url' => $url,
                'results_url' => optional($attempt->user)->is_guest ? $url : route('student.scores.show', $attempt, false),
            ];
        }

        if (optional($attempt->user)->is_guest) {
            $url = route('exam-join.result', $attempt, false);

            return ['redirect_url' => $url, 'results_url' => $url];
        }

        return [
            'redirect_url' => route('home', [], false),
            'results_url' => route('student.scores.show', $attempt, false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function nextModuleResult(Module $module, string $message, bool $isSectionBreak = false, int $breakDurationSeconds = 600): array
    {
        $result = [
            'status' => 'success',
            'next_module_id' => $module->ulid,
            'next_module_numeric_id' => (int) $module->id,
            'message' => $message,
        ];
        if ($isSectionBreak) {
            $result['is_section_break'] = true;
            $result['break_duration_seconds'] = $breakDurationSeconds;
        }

        return $result;
    }

    /**
     * @return \Illuminate\Support\Collection<int, int>
     */
    public function familyTestIds(Test $test): \Illuminate\Support\Collection
    {
        if (! $test->test_family_id) {
            return collect([(int) $test->id]);
        }

        return DB::table('tests')
            ->where('test_family_id', $test->test_family_id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id);
    }

    public function isAttemptFresh(UserTest $attempt, ?UserTestMergeAlias $latestMergeAlias): bool
    {
        if (! $latestMergeAlias) {
            return true;
        }

        $completedAt = $attempt->completed_at ?? $attempt->updated_at;
        $mergeAt = $latestMergeAlias->created_at;
        if (! $completedAt || ! $mergeAt) {
            return true;
        }

        if ($completedAt->gt($mergeAt)) {
            return true;
        }
        if ($completedAt->lt($mergeAt)) {
            return false;
        }

        return (int) $attempt->id > max(
            (int) $latestMergeAlias->source_user_test_id,
            (int) $latestMergeAlias->destination_user_test_id
        );
    }

    /**
     * Compute unmerged completed section candidates and merge gating flags for one user + test family.
     *
     * @return array{
     *     supports_section_practice: bool,
     *     latest_merge_alias: ?UserTestMergeAlias,
     *     rw_candidates: \Illuminate\Support\Collection<int, UserTest>,
     *     math_candidates: \Illuminate\Support\Collection<int, UserTest>,
     *     has_fresh_rw: bool,
     *     has_fresh_math: bool,
     *     requires_merge: bool,
     *     can_optional_merge: bool,
     * }
     */
    public function sectionMergeState(int $userId, Test $test, bool $lockForUpdate = false, ?int $excludeAttemptId = null): array
    {
        $familyTestIds = $this->familyTestIds($test);

        $latestAliasQuery = UserTestMergeAlias::query()
            ->where('user_id', $userId)
            ->whereIn(
                'destination_user_test_id',
                UserTest::where('user_id', $userId)
                    ->whereIn('test_id', $familyTestIds)
                    ->select('id')
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id');
        if ($lockForUpdate) {
            $latestAliasQuery->lockForUpdate();
        }
        $latestMergeAlias = $latestAliasQuery->first();

        $candidatesQuery = UserTest::query()
            ->where('user_id', $userId)
            ->whereIn('test_id', $familyTestIds)
            ->where('attempt_type', 'section')
            ->where('status', 'completed')
            ->whereNull('exam_session_id')
            ->whereDoesntHave('mergeAliasAsSource')
            ->when($excludeAttemptId !== null, fn ($q) => $q->where('id', '!=', $excludeAttemptId))
            ->orderByDesc('completed_at')
            ->orderByDesc('id');
        if ($lockForUpdate) {
            $candidatesQuery->lockForUpdate();
        }

        return $this->buildMergeStateFromData($test, $candidatesQuery->get(), $latestMergeAlias);
    }

    /**
     * Format merge state for JSON/Blade UI consumption.
     *
     * @return array<string, mixed>
     */
    public function serializeMergeState(int $userId, Test $test): array
    {
        return $this->formatSerializedMergeState($this->sectionMergeState($userId, $test));
    }

    /**
     * Batch-compute serialized merge states across tests/families for library cards in constant queries.
     *
     * @param  \Illuminate\Support\Collection<int, Test>  $tests
     * @return array<int, array<string, mixed>>
     */
    public function serializeMergeStatesForTests(int $userId, \Illuminate\Support\Collection $tests): array
    {
        if ($tests->isEmpty()) {
            return [];
        }

        $familyKeyByTestId = [];
        $familyIds = [];
        foreach ($tests as $test) {
            if ($test->test_family_id) {
                $familyIds[] = (int) $test->test_family_id;
            } else {
                $familyKeyByTestId[(int) $test->id] = 'test:'.$test->id;
            }
        }

        $familyIds = array_values(array_unique($familyIds));
        if ($familyIds !== []) {
            $familyMembers = DB::table('tests')
                ->whereIn('test_family_id', $familyIds)
                ->get(['id', 'test_family_id']);
            foreach ($familyMembers as $row) {
                $familyKeyByTestId[(int) $row->id] = 'family:'.(int) $row->test_family_id;
            }
        }

        $allTestIds = array_keys($familyKeyByTestId);
        if ($allTestIds === []) {
            return [];
        }

        $candidates = UserTest::query()
            ->where('user_id', $userId)
            ->whereIn('test_id', $allTestIds)
            ->where('attempt_type', 'section')
            ->where('status', 'completed')
            ->whereNull('exam_session_id')
            ->whereDoesntHave('mergeAliasAsSource')
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->get();

        if ($candidates->isEmpty()) {
            return [];
        }

        $candidatesByFamily = $candidates->groupBy(
            fn (UserTest $attempt): string => $familyKeyByTestId[(int) $attempt->test_id] ?? ('test:'.$attempt->test_id)
        );

        $activeTestIds = array_keys(array_filter(
            $familyKeyByTestId,
            fn (string $key): bool => $candidatesByFamily->has($key)
        ));

        $latestAliasByFamily = [];
        $aliases = UserTestMergeAlias::query()
            ->join('user_tests as dest', 'dest.id', '=', 'user_test_merge_aliases.destination_user_test_id')
            ->where('user_test_merge_aliases.user_id', $userId)
            ->whereIn('dest.test_id', $activeTestIds)
            ->orderByDesc('user_test_merge_aliases.created_at')
            ->orderByDesc('user_test_merge_aliases.id')
            ->select(['user_test_merge_aliases.*', 'dest.test_id as _dest_test_id'])
            ->get();

        foreach ($aliases as $alias) {
            $destTestId = (int) $alias->getAttribute('_dest_test_id');
            $key = $familyKeyByTestId[$destTestId] ?? ('test:'.$destTestId);
            $latestAliasByFamily[$key] ??= $alias;
        }

        $result = [];
        foreach ($tests as $test) {
            if (! $this->supportsSectionPractice($test)) {
                continue;
            }
            $key = $test->test_family_id ? 'family:'.$test->test_family_id : 'test:'.$test->id;
            $familyCandidates = $candidatesByFamily->get($key);
            if (! $familyCandidates || $familyCandidates->isEmpty()) {
                continue;
            }

            $state = $this->buildMergeStateFromData($test, $familyCandidates, $latestAliasByFamily[$key] ?? null);
            $result[(int) $test->id] = $this->formatSerializedMergeState($state);
        }

        return $result;
    }

    public function supportsSectionPractice(Test $test): bool
    {
        $test->loadMissing('sections');

        return $test->sections->contains('type', Section::TYPE_RW)
            && $test->sections->contains('type', Section::TYPE_MATH);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, UserTest>  $candidates
     * @return array{
     *     supports_section_practice: bool,
     *     latest_merge_alias: ?UserTestMergeAlias,
     *     rw_candidates: \Illuminate\Support\Collection<int, UserTest>,
     *     math_candidates: \Illuminate\Support\Collection<int, UserTest>,
     *     has_fresh_rw: bool,
     *     has_fresh_math: bool,
     *     requires_merge: bool,
     *     can_optional_merge: bool,
     * }
     */
    private function buildMergeStateFromData(
        Test $test,
        \Illuminate\Support\Collection $candidates,
        ?UserTestMergeAlias $latestMergeAlias,
    ): array {
        $supportsSections = $this->supportsSectionPractice($test);
        if (! $supportsSections) {
            return [
                'supports_section_practice' => false,
                'latest_merge_alias' => null,
                'rw_candidates' => collect(),
                'math_candidates' => collect(),
                'has_fresh_rw' => false,
                'has_fresh_math' => false,
                'requires_merge' => false,
                'can_optional_merge' => false,
            ];
        }

        $rwCandidates = $candidates->where('section_type', Section::TYPE_RW)->values();
        $mathCandidates = $candidates->where('section_type', Section::TYPE_MATH)->values();

        $hasFreshRw = $rwCandidates->contains(fn (UserTest $a) => $this->isAttemptFresh($a, $latestMergeAlias));
        $hasFreshMath = $mathCandidates->contains(fn (UserTest $a) => $this->isAttemptFresh($a, $latestMergeAlias));

        $requiresMerge = $hasFreshRw && $hasFreshMath;
        $canOptionalMerge = ! $requiresMerge && $rwCandidates->isNotEmpty() && $mathCandidates->isNotEmpty();

        return [
            'supports_section_practice' => true,
            'latest_merge_alias' => $latestMergeAlias,
            'rw_candidates' => $rwCandidates,
            'math_candidates' => $mathCandidates,
            'has_fresh_rw' => $hasFreshRw,
            'has_fresh_math' => $hasFreshMath,
            'requires_merge' => $requiresMerge,
            'can_optional_merge' => $canOptionalMerge,
        ];
    }

    /**
     * @param  array{
     *     supports_section_practice: bool,
     *     latest_merge_alias: ?UserTestMergeAlias,
     *     rw_candidates: \Illuminate\Support\Collection<int, UserTest>,
     *     math_candidates: \Illuminate\Support\Collection<int, UserTest>,
     *     has_fresh_rw: bool,
     *     has_fresh_math: bool,
     *     requires_merge: bool,
     *     can_optional_merge: bool,
     * }  $state
     * @return array<string, mixed>
     */
    private function formatSerializedMergeState(array $state): array
    {
        $alias = $state['latest_merge_alias'];

        $format = function (UserTest $attempt) use ($alias): array {
            $isRw = $attempt->section_type === Section::TYPE_RW;
            $score = $isRw ? $attempt->score_reading_writing : $attempt->score_math;

            return [
                'ulid' => $attempt->ulid,
                'score' => $score !== null ? (int) $score : null,
                'max_score' => $score !== null ? 800 : null,
                'completed_at_label' => $attempt->completed_at?->format('M j, Y g:i A') ?? 'Completed',
                'is_fresh' => $this->isAttemptFresh($attempt, $alias),
            ];
        };

        $rw = $state['rw_candidates']->map($format)->values()->all();
        $math = $state['math_candidates']->map($format)->values()->all();

        return [
            'supports_section_practice' => $state['supports_section_practice'],
            'requires_merge' => $state['requires_merge'],
            'can_optional_merge' => $state['can_optional_merge'],
            'has_fresh_rw' => $state['has_fresh_rw'],
            'has_fresh_math' => $state['has_fresh_math'],
            'default_rw_ulid' => $rw[0]['ulid'] ?? null,
            'default_math_ulid' => $math[0]['ulid'] ?? null,
            'rw_candidates' => $rw,
            'math_candidates' => $math,
        ];
    }

    public function mergeSelectedSectionAttempts(User $user, UserTest $rwAttempt, UserTest $mathAttempt): UserTest
    {
        return DB::transaction(function () use ($user, $rwAttempt, $mathAttempt): UserTest {
            User::withTrashed()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $ids = collect([(int) $rwAttempt->id, (int) $mathAttempt->id])->unique()->sort()->values()->all();
            if (count($ids) !== 2) {
                throw new UnprocessableEntityHttpException('Choose one Reading & Writing attempt and one Math attempt.');
            }

            $locked = UserTest::whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
            /** @var ?UserTest $rw */
            $rw = $locked->get((int) $rwAttempt->id);
            /** @var ?UserTest $math */
            $math = $locked->get((int) $mathAttempt->id);

            if (! $rw || ! $math || (int) $rw->user_id !== (int) $user->id || (int) $math->user_id !== (int) $user->id) {
                throw new AuthorizationException('These section attempts are not available to merge.');
            }

            if ($rw->status !== 'completed' || $math->status !== 'completed'
                || $rw->attempt_type !== 'section' || $math->attempt_type !== 'section'
                || $rw->section_type !== Section::TYPE_RW || $math->section_type !== Section::TYPE_MATH
                || $rw->exam_session_id !== null || $math->exam_session_id !== null) {
                throw new UnprocessableEntityHttpException('Choose one completed Reading & Writing attempt and one completed Math attempt.');
            }

            if (UserTestMergeAlias::whereIn('source_user_test_id', $ids)->lockForUpdate()->exists()) {
                throw new ConflictHttpException('One of the selected section attempts has already been merged.');
            }

            $test = Test::withTrashed()->findOrFail($rw->test_id);
            if (! $this->familyTestIds($test)->contains((int) $math->test_id)) {
                throw new UnprocessableEntityHttpException('Selected sections must belong to the same test.');
            }

            return $this->mergeSectionAttempts($rw, $math, $test);
        });
    }

    protected function mergeSectionAttempts(UserTest $attempt, UserTest $opposite, Test $test): UserTest
    {
        $first = match (true) {
            $attempt->completed_at && $opposite->completed_at && ! $attempt->completed_at->eq($opposite->completed_at)
                => $attempt->completed_at->lt($opposite->completed_at) ? $attempt : $opposite,
            ($attempt->assignment_id === null) !== ($opposite->assignment_id === null)
                => $attempt->assignment_id === null ? $attempt : $opposite,
            default => (int) $attempt->id <= (int) $opposite->id ? $attempt : $opposite,
        };
        $second = $first->id === $attempt->id ? $opposite : $attempt;

        $rwAttempt = $first->section_type === Section::TYPE_RW ? $first : $second;
        $mathAttempt = $first->section_type === Section::TYPE_MATH ? $first : $second;

        $rwScore = $rwAttempt->score_reading_writing;
        $mathScore = $mathAttempt->score_math;

        $totalScore = ($rwScore !== null && $mathScore !== null) ? ($rwScore + $mathScore) : null;
        $totalLower = null;
        $totalUpper = null;

        if ($test->test_type === Test::TYPE_ADAPTIVE_FULL) {
            $range = $this->pipeline->combinedTotalRange($rwAttempt, $mathAttempt, $totalScore);
            $totalLower = $range['lower'];
            $totalUpper = $range['upper'];
        }

        $existingAnswerKeys = UserTestAnswer::where('user_test_id', $first->id)
            ->get(['module_id', 'question_id'])
            ->map(fn ($answer) => $answer->module_id.':'.$answer->question_id)
            ->flip();

        $answerRows = [];
        foreach (UserTestAnswer::where('user_test_id', $second->id)->cursor() as $ans) {
            if ($existingAnswerKeys->has($ans->module_id.':'.$ans->question_id)) {
                continue;
            }

            $answerRows[] = [
                'user_test_id' => $first->id,
                'module_id' => $ans->module_id,
                'question_id' => $ans->question_id,
                'selected_answer' => $ans->selected_answer,
                'is_correct' => $ans->is_correct,
                'time_spent' => $ans->time_spent,
                'question_snapshot' => $ans->getRawOriginal('question_snapshot'),
                'created_at' => $ans->created_at,
                'updated_at' => $ans->updated_at,
            ];
        }

        foreach (array_chunk($answerRows, 200) as $chunk) {
            UserTestAnswer::insert($chunk);
        }

        $first->forceFill([
            'attempt_type' => 'full',
            'section_type' => null,
            'score_reading_writing' => $rwAttempt->score_reading_writing,
            'score_reading_writing_lower' => $rwAttempt->score_reading_writing_lower,
            'score_reading_writing_upper' => $rwAttempt->score_reading_writing_upper,
            'score_math' => $mathAttempt->score_math,
            'score_math_lower' => $mathAttempt->score_math_lower,
            'score_math_upper' => $mathAttempt->score_math_upper,
            'total_score' => $totalScore,
            'total_score_lower' => $totalLower,
            'total_score_upper' => $totalUpper,
            'rw_theta' => $rwAttempt->rw_theta,
            'math_theta' => $mathAttempt->math_theta,
            'rw_theta_se' => $rwAttempt->rw_theta_se,
            'math_theta_se' => $mathAttempt->math_theta_se,
            'rw_m2_path' => $rwAttempt->rw_m2_path,
            'math_m2_path' => $mathAttempt->math_m2_path,
            'scoring_method' => $rwAttempt->scoring_method ?? $mathAttempt->scoring_method,
            'score_conversion_set_id' => $rwAttempt->score_conversion_set_id ?? $mathAttempt->score_conversion_set_id,
            'score_conversion_version' => $rwAttempt->score_conversion_version ?? $mathAttempt->score_conversion_version,
            'score_estimate_kind' => $rwAttempt->score_estimate_kind ?? $mathAttempt->score_estimate_kind,
            'completed_at' => now(),
        ])->save();

        $canonicalDestination = $this->completionDestination($first);
        foreach (UserTestModuleSubmission::whereIn('user_test_id', [$first->id, $second->id])->get() as $sub) {
            $subResult = $sub->result;
            if (! empty($subResult['test_completed']) || isset($subResult['results_url'])) {
                $sub->update(['result' => array_merge($subResult, $canonicalDestination)]);
            }
        }

        $existingSubmissionModuleIds = UserTestModuleSubmission::where('user_test_id', $first->id)
            ->pluck('module_id')
            ->flip();

        $submissionRows = [];
        foreach (UserTestModuleSubmission::where('user_test_id', $second->id)->cursor() as $sub) {
            if ($existingSubmissionModuleIds->has($sub->module_id)) {
                continue;
            }

            $submissionRows[] = [
                'user_test_id' => $first->id,
                'module_id' => $sub->module_id,
                'issued_next_module_id' => $sub->issued_next_module_id,
                'result' => $sub->getRawOriginal('result'),
                'submitted_at' => $sub->submitted_at,
                'created_at' => $sub->created_at,
                'updated_at' => $sub->updated_at,
            ];
        }

        foreach (array_chunk($submissionRows, 200) as $chunk) {
            UserTestModuleSubmission::insert($chunk);
        }

        $secondReceipts = UserTestModuleSubmission::where('user_test_id', $second->id)
            ->pluck('result', 'module_id')
            ->all();

        $secondTerminalModuleId = UserTestModuleSubmission::where('user_test_id', $second->id)
            ->latest('id')
            ->value('module_id') ?? 0;

        UserTestMergeAlias::updateOrCreate(
            ['source_user_test_id' => $second->id],
            [
                'source_ulid' => $second->ulid,
                'user_id' => $second->user_id,
                'destination_user_test_id' => $first->id,
                'terminal_module_id' => (int) $secondTerminalModuleId,
                'receipts' => $secondReceipts,
                'exam_session_id' => $second->exam_session_id,
                'guest_trial_expires_at' => $second->guest_trial_expires_at,
                'guest_trial_absolute_expires_at' => $second->guest_trial_absolute_expires_at,
            ]
        );

        if (! $second->assignment_id) {
            $second->delete();
        }

        return $first;
    }

    protected function finalize(UserTest $attempt, Test $test): void
    {
        $scores = $this->pipeline->scoreAttempt($test, $attempt);
        $attempt->update($this->completionFields() + ($scores ?? []));
    }

    /**
     * @return array<string, mixed>
     */
    protected function completionFields(): array
    {
        return ['status' => 'completed', 'completed_at' => now(), 'current_module_id' => null];
    }
}
