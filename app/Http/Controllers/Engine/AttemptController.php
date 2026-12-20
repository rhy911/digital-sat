<?php

namespace App\Http\Controllers\Engine;

use App\Http\Controllers\Controller;
use App\Models\Module;
use App\Models\Section;
use App\Models\Test;
use App\Models\TestFamily;
use App\Models\User;
use App\Models\UserTest;
use App\Services\AttemptEngine;
use App\Services\ExamSessionService;
use App\Services\TestStructureService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class AttemptController extends Controller
{
    public function __construct(
        private AttemptEngine $engine,
        private TestStructureService $structures,
        private ExamSessionService $guests,
    ) {}

    public function attemptOptions(int|string $testId): JsonResponse
    {
        $user = Auth::user();
        $visibleTest = Test::discoverableTo($user)->where('id', $testId)->where('status', 'active')->first();
        $test = $visibleTest ?? (! $user->is_guest ? Test::where('id', $testId)->where('status', 'active')->firstOrFail() : null);
        if (! $test) {
            abort(404);
        }
        $activeAttempts = $this->findInProgressSelfStudyAttempts($user, $test);
        if ($test->superseded_at !== null && $activeAttempts->isEmpty()) {
            abort(403, 'This version of the practice test has been superseded.');
        }
        if ($test->family && ! $test->family->is_published) {
            abort(403, 'This practice test is currently unpublished and not available for new starts.');
        }
        if ($user->is_guest) {
            $trialOffer = config('commerce.enabled') ? \App\Models\CommerceOffer::forTest($test) : null;
            abort_unless(
                config('commerce.enabled')
                    ? ($trialOffer && $trialOffer->isFreeLive() && (int) $trialOffer->liveTest()?->id === (int) $test->id)
                    : in_array($test->ulid, array_filter(config('public_trial.tests')), true),
                403
            );
            try {
                $this->structures->validatePublicTrial($test);
            } catch (\Throwable) {
                abort(403);
            }
        }

        $test->loadMissing('sections.modules');
        $latestInProgress = $activeAttempts->first();

        if (! $visibleTest && ! $latestInProgress) {
            abort(404);
        }

        $firstModule = $this->engine->firstModule($test);
        $firstModuleUlid = $firstModule ? $firstModule->ulid : null;
        $mergeState = $user->is_guest
            ? ['supports_section_practice' => false, 'requires_merge' => false, 'can_optional_merge' => false, 'has_fresh_rw' => false, 'has_fresh_math' => false, 'default_rw_ulid' => null, 'default_math_ulid' => null, 'rw_candidates' => [], 'math_candidates' => []]
            : $this->engine->serializeMergeState((int) $user->id, $test);

        $scopes = $this->buildScopeOptions($user, $test, $activeAttempts, $mergeState, $firstModuleUlid);
        $commercialOffer = \App\Models\CommerceOffer::forTest($test);
        $commerceState = $commercialOffer && ! $user->is_guest
            ? app(\App\Services\CommerceService::class)->accessState($user, $commercialOffer)
            : null;
        if ($commerceState && ! $commerceState['unlimited']) {
            $scopes = array_filter($scopes, fn ($scope, $key) => $key === 'full' || ! empty($scope['in_progress']), ARRAY_FILTER_USE_BOTH);
        }
        $recommendedScope = $this->resolveRecommendedScope($latestInProgress, $mergeState);

        return response()->json([
            'has_in_progress' => $activeAttempts->isNotEmpty(),
            'latest_in_progress_ulid' => $latestInProgress?->ulid,
            'latest_in_progress_current_module_ulid' => $latestInProgress?->currentModule->ulid ?? $firstModuleUlid,
            'first_module_ulid' => $firstModuleUlid,
            'can_continue' => $activeAttempts->isNotEmpty(),
            'can_start_fresh' => (bool) $visibleTest && $test->superseded_at === null && (! $commerceState || $commerceState['unlimited'] || $commerceState['has_pass']),
            'supports_section_practice' => (bool) $mergeState['supports_section_practice'],
            'recommended_scope' => $recommendedScope,
            'scopes' => $scopes,
            'merge_state' => $mergeState,
            'commerce' => $commerceState,
        ]);
    }

    public function startTest(Request $request, int|string $testId): JsonResponse
    {
        $user = Auth::user();
        $data = $request->validate([
            'mode' => ['nullable', 'in:continue,fresh'],
            'confirm_fresh' => ['nullable', 'boolean'],
            'section_type' => ['nullable', 'in:reading_writing,math'],
        ]);
        $mode = $data['mode'] ?? 'fresh';
        $sectionType = $data['section_type'] ?? null;

        $visibleTest = Test::discoverableTo($user)->where('id', $testId)->where('status', 'active')->first();
        $test = $visibleTest;

        if (! $test && ! $user->is_guest && $mode === 'continue') {
            $candidate = Test::where('id', $testId)->where('status', 'active')->first();
            if ($candidate) {
                $activeAttempts = $this->findInProgressSelfStudyAttempts($user, $candidate);
                $canContinueSlot = $sectionType === null
                    ? $activeAttempts->contains(fn (UserTest $a) => $a->attempt_type !== 'section')
                        || (! $this->engine->supportsSectionPractice($candidate) && $activeAttempts->isNotEmpty())
                    : $activeAttempts->contains(fn (UserTest $a) => $a->attempt_type === 'section' && $a->section_type === $sectionType);
                if ($canContinueSlot) {
                    $test = $candidate;
                }
            }
        }

        if (! $test) {
            abort(404);
        }

        $isPublicTrial = (bool) ($user->is_guest ?? false);
        if ($isPublicTrial) {
            abort_if($sectionType !== null, 403, 'Section practice is not available for guest trials.');
            $trialOffer = config('commerce.enabled') ? \App\Models\CommerceOffer::forTest($test) : null;
            abort_unless(
                config('commerce.enabled')
                    ? ($trialOffer && $trialOffer->isFreeLive() && (int) $trialOffer->liveTest()?->id === (int) $test->id)
                    : in_array($test->ulid, array_filter(config('public_trial.tests')), true),
                403
            );
            try {
                $this->structures->validatePublicTrial($test);
            } catch (\Throwable) {
                abort(403);
            }
        }

        $attempt = $this->startPracticeAttempt(
            $user,
            $test,
            $mode,
            $isPublicTrial,
            $request->boolean('confirm_fresh'),
            $sectionType
        );
        if ($isPublicTrial) {
            $request->session()->put('public_trial_session', true);
        }

        return response()->json([
            'user_test_id' => $attempt->id,
            'user_test_ulid' => $attempt->ulid,
            'attempt_type' => $attempt->attempt_type,
            'section_type' => $attempt->section_type,
            'module_id' => (int) $attempt->current_module_id,
            'first_module_ulid' => $attempt->currentModule->ulid,
            'redirect_url' => route('engine.session', ['ulid' => $attempt->currentModule->ulid]).'?attempt='.$attempt->ulid,
        ]);
    }

    public function mergeSections(Request $request, int|string $testId): JsonResponse
    {
        $user = Auth::user();
        abort_if($user === null || $user->is_guest, 403);

        $data = $request->validate([
            'rw_attempt_ulid' => ['required', 'string'],
            'math_attempt_ulid' => ['required', 'string'],
        ]);

        $test = Test::withTrashed()->findOrFail($testId);
        $familyIds = $this->engine->familyTestIds($test);

        $rwAttempt = UserTest::where('ulid', $data['rw_attempt_ulid'])
            ->where('user_id', $user->id)
            ->whereIn('test_id', $familyIds)
            ->firstOrFail();

        $mathAttempt = UserTest::where('ulid', $data['math_attempt_ulid'])
            ->where('user_id', $user->id)
            ->whereIn('test_id', $familyIds)
            ->firstOrFail();

        $merged = $this->engine->mergeSelectedSectionAttempts($user, $rwAttempt, $mathAttempt);

        return response()->json([
            'status' => 'merged',
            'merged_attempt_ulid' => $merged->ulid,
            'total_score' => $merged->total_score,
            'score_reading_writing' => $merged->score_reading_writing,
            'score_math' => $merged->score_math,
            'results_url' => route('student.scores.show', $merged, false),
        ]);
    }

    public function startPracticeAttempt(
        ?User $user,
        Test $test,
        string $mode = 'continue',
        bool $isPublicTrial = false,
        bool $confirmFresh = false,
        ?string $sectionType = null
    ): UserTest {
        abort_unless(in_array($mode, ['continue', 'fresh'], true), 422);
        abort_unless($sectionType === null || in_array($sectionType, [Section::TYPE_RW, Section::TYPE_MATH], true), 422);
        abort_if($isPublicTrial && $sectionType !== null, 403, 'Section practice is not available for guest trials.');
        abort_if($user === null && ! $isPublicTrial, 401);

        $clientIp = (string) request()->ip();
        $packedIp = @inet_pton($clientIp);
        $normalizedIp = $packedIp === false ? 'unknown' : (inet_ntop($packedIp) ?: 'unknown');
        $ipHash = hash_hmac('sha256', $normalizedIp, (string) config('app.key'));
        $ipLock = $isPublicTrial ? Cache::lock("public_trial_ip_start:{$ipHash}", 30) : null;

        $start = function () use ($user, $test, $mode, $isPublicTrial, $confirmFresh, $sectionType, $ipHash): array {
            return DB::transaction(function () use ($user, $test, $mode, $isPublicTrial, $confirmFresh, $sectionType, $ipHash) {
                $owner = $user;
                if ($owner) {
                    // Lock the user record to serialize attempt starts/modifications.
                    User::whereKey($owner->id)->lockForUpdate()->first();
                }

                $familyTestIds = $this->engine->familyTestIds($test);

                $activeAttempts = $owner
                    ? UserTest::where('user_id', $owner->id)
                        ->whereIn('test_id', $familyTestIds)
                        ->whereNull('assignment_id')
                        ->where('status', 'in_progress')
                        ->orderByDesc('updated_at')
                        ->orderByDesc('id')
                        ->lockForUpdate()
                        ->get()
                    : collect();

                abort_if(
                    $activeAttempts->contains(fn (UserTest $a) => $a->exam_session_id !== null),
                    409,
                    'This test is already active in a teacher-led exam. Finish that session before starting practice.'
                );

                $activeAttempts = $activeAttempts->filter(function (UserTest $attempt): bool {
                    if ($attempt->is_public_trial && $attempt->isGuestTrialExpired()) {
                        $attempt->update(['status' => 'abandoned']);

                        return false;
                    }

                    return true;
                })->values();

                $supportsSectionPractice = $this->engine->supportsSectionPractice($test);
                $fullSlot = $activeAttempts->first(fn (UserTest $a) => $a->attempt_type !== 'section');

                if ($sectionType !== null) {
                    $sameSlot = $activeAttempts->first(fn (UserTest $a) => $a->attempt_type === 'section' && $a->section_type === $sectionType);
                    $continueTarget = $sameSlot;
                    $conflicts = collect([$sameSlot, $fullSlot])->filter()->values();
                } else {
                    $continueTarget = $fullSlot ?? (! $supportsSectionPractice ? $activeAttempts->first() : null);
                    $conflicts = $activeAttempts;
                }

                if ($isPublicTrial && $continueTarget) {
                    $mode = 'continue';
                }

                abort_if(
                    $conflicts->isNotEmpty() && ($mode === 'fresh' || ! $continueTarget) && ! $confirmFresh,
                    409,
                    'Confirm before replacing your in-progress practice test.'
                );

                if ($mode !== 'fresh' && $continueTarget) {
                    if ($isPublicTrial && ! $continueTarget->is_public_trial) {
                        $continueTarget->forceFill(['is_public_trial' => true])->save();
                    }
                    if ($isPublicTrial) {
                        $continueTarget->renewGuestTrialActivity();
                    }
                    $activeTest = $continueTarget->test;
                    $this->engine->issueInitialModule($continueTarget, $activeTest);

                    return [$continueTarget, false];
                }

                if ($test->test_family_id) {
                    $family = TestFamily::where('id', $test->test_family_id)->lockForUpdate()->first();
                    if ($family) {
                        abort_if(! $family->is_published, 403, 'This practice test is currently unpublished and not available for new starts.');
                        $current = $family->currentPublishedTest;
                        abort_if(! $current, 404, 'No published version available for this practice test.');
                        $test = $current;
                    }
                }
                abort_if($test->status !== 'active' || $test->superseded_at !== null, 403, 'This practice test is not available for new starts.');
                $test->loadMissing('sections');

                if ($sectionType !== null) {
                    abort_unless(
                        $test->sections->contains('type', $sectionType),
                        422,
                        'This test does not contain the requested section.'
                    );
                }

                if ($owner && ! $isPublicTrial) {
                    $mergeState = $this->engine->sectionMergeState((int) $owner->id, $test, lockForUpdate: true);
                    abort_if(
                        $mergeState['requires_merge'],
                        409,
                        'You have completed a full test. Please choose which completed sections to merge before starting a new retake.'
                    );
                }

                $attemptAttributes = match (true) {
                    $sectionType !== null => ['attempt_type' => 'section', 'section_type' => $sectionType],
                    $test->test_type === Test::TYPE_MODULE_ONLY => ['attempt_type' => 'section', 'section_type' => $test->sections->first()?->type],
                    default => ['attempt_type' => 'full', 'section_type' => null],
                };

                if ($isPublicTrial) {
                    $this->structures->validatePublicTrial($test);
                    $this->assertPublicTrialCreationAllowed($ipHash);
                } else {
                    $this->structures->validate($test);
                }

                if (! $owner) {
                    $owner = $this->guests->provisionGuest('Guest');
                }
                $commercePass = app(\App\Services\CommerceService::class)->authorizeNewAttempt($owner, $test, $sectionType);
                if ($conflicts->isNotEmpty()) {
                    UserTest::whereIn('id', $conflicts->pluck('id')->all())->update(['status' => 'abandoned']);
                }

                $now = now()->utc();
                $absolute = $isPublicTrial ? $now->copy()->addHours((int) config('public_trial.retention.absolute_hours', 24)) : null;
                $userTest = UserTest::create([
                    'user_id' => $owner->id,
                    'test_id' => $test->id,
                    'status' => 'in_progress',
                    'is_public_trial' => $isPublicTrial,
                    'guest_trial_absolute_expires_at' => $absolute,
                    'guest_trial_expires_at' => $isPublicTrial ? min($now->copy()->addMinutes((int) config('public_trial.retention.idle_minutes', 30)), $absolute) : null,
                ] + $attemptAttributes);

                app(\App\Services\CommerceService::class)->consumePass($commercePass, $userTest);

                $this->engine->issueInitialModule($userTest, $test);

                return [$userTest, $isPublicTrial];
            });
        };

        if ($ipLock) {
            try {
                $attempt = $ipLock->block(5, function () use ($start, $ipHash) {
                    [$attempt, $created] = $start();
                    if ($created) {
                        RateLimiter::hit("public_trial_create_10:{$ipHash}", (int) config('public_trial.creation_limits.ten_minutes.seconds', 600));
                        RateLimiter::hit("public_trial_create_60:{$ipHash}", (int) config('public_trial.creation_limits.hour.seconds', 3600));
                    }

                    return $attempt;
                });
            } catch (LockTimeoutException) {
                abort(503, 'Practice is busy right now. Please try again shortly.');
            }

            return $attempt;
        }

        [$attempt] = $start();

        return $attempt;
    }

    /**
     * @return Collection<int, UserTest>
     */
    private function findInProgressSelfStudyAttempts(User $user, Test $test): Collection
    {
        $familyTestIds = $this->engine->familyTestIds($test);

        return UserTest::where('user_id', $user->id)
            ->whereIn('test_id', $familyTestIds)
            ->whereNull('assignment_id')
            ->whereNull('exam_session_id')
            ->where('status', 'in_progress')
            ->where(fn ($query) => $query->whereNull('guest_trial_expires_at')->orWhere('guest_trial_expires_at', '>', now()->utc()))
            ->with('currentModule.section')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param  Collection<int, UserTest>  $activeAttempts
     * @param  array<string, mixed>  $mergeState
     * @return array<string, mixed>
     */
    private function buildScopeOptions(
        User $user,
        Test $test,
        Collection $activeAttempts,
        array $mergeState,
        ?string $firstModuleUlid
    ): array {
        $familyTestIds = $this->engine->familyTestIds($test);
        $isFullLength = in_array($test->test_type, [Test::TYPE_FULL, Test::TYPE_ADAPTIVE_FULL], true);
        $fullDuration = $isFullLength
            ? (2 * Module::RW_DURATION) + (2 * Module::MATH_DURATION)
            : ($test->total_duration_minutes ?: $test->sections->sum(
                fn (Section $section) => $section->modules->unique('module_number')->sum('duration_minutes')
            ));
        $fullModuleCount = $isFullLength
            ? 4
            : $test->sections->sum(fn (Section $section) => $section->modules->unique('module_number')->count());

        $formatInProgress = function (?UserTest $attempt) use ($firstModuleUlid): ?array {
            if (! $attempt) {
                return null;
            }
            $mod = $attempt->currentModule;

            return [
                'ulid' => $attempt->ulid,
                'current_module_ulid' => $mod->ulid ?? $firstModuleUlid,
                'module_number' => $mod?->module_number,
            ];
        };

        $fullSlot = $activeAttempts->first(fn (UserTest $a) => $a->attempt_type !== 'section');
        $fullInProgress = $fullSlot ?? (! $mergeState['supports_section_practice'] ? $activeAttempts->first() : null);
        $latestFullCompleted = $user->is_guest
            ? null
            : UserTest::where('user_id', $user->id)
                ->whereIn('test_id', $familyTestIds)
                ->where('status', 'completed')
                ->where('attempt_type', 'full')
                ->whereNull('exam_session_id')
                ->excludingAbsorbedSections()
                ->orderByDesc('completed_at')
                ->orderByDesc('id')
                ->first();

        $scopes = [
            'full' => [
                'label' => 'Full Practice Test',
                'duration_minutes' => (int) $fullDuration,
                'module_count' => (int) $fullModuleCount,
                'first_module_ulid' => $firstModuleUlid,
                'in_progress' => $formatInProgress($fullInProgress),
                'latest_completed' => $latestFullCompleted ? [
                    'score' => $latestFullCompleted->total_score !== null ? (int) $latestFullCompleted->total_score : null,
                    'max_score' => $latestFullCompleted->total_score !== null ? 1600 : null,
                ] : null,
            ],
        ];

        if (! $mergeState['supports_section_practice']) {
            return $scopes;
        }

        foreach ([Section::TYPE_RW => 'Reading & Writing', Section::TYPE_MATH => 'Math'] as $secType => $secLabel) {
            $section = $test->sections->firstWhere('type', $secType);
            if (! $section) {
                continue;
            }

            $secDuration = $isFullLength
                ? 2 * ($secType === Section::TYPE_RW ? Module::RW_DURATION : Module::MATH_DURATION)
                : $section->modules->unique('module_number')->sum('duration_minutes');
            $secModuleCount = $isFullLength
                ? 2
                : $section->modules->unique('module_number')->count();
            $secFirstModule = $section->modules->sortBy([['module_number', 'asc'], ['order', 'asc'], ['id', 'asc']])->first();

            $secInProgress = $activeAttempts->first(
                fn (UserTest $a) => $a->attempt_type === 'section' && $a->section_type === $secType
            );
            $isRw = $secType === Section::TYPE_RW;
            $candidates = $mergeState[$isRw ? 'rw_candidates' : 'math_candidates'];
            $oppositeFresh = (bool) $mergeState[$isRw ? 'has_fresh_math' : 'has_fresh_rw'];
            $thisFresh = (bool) $mergeState[$isRw ? 'has_fresh_rw' : 'has_fresh_math'];

            $scopes[$secType] = [
                'label' => $secLabel.' Only',
                'duration_minutes' => (int) $secDuration,
                'module_count' => (int) $secModuleCount,
                'first_module_ulid' => $secFirstModule?->ulid,
                'in_progress' => $formatInProgress($secInProgress),
                'latest_completed' => $candidates[0] ?? null,
                'completes_full_test' => ! $thisFresh && $oppositeFresh,
            ];
        }

        return $scopes;
    }

    /**
     * @param  array<string, mixed>  $mergeState
     */
    private function resolveRecommendedScope(?UserTest $latestInProgress, array $mergeState): string
    {
        return match (true) {
            $latestInProgress !== null && $latestInProgress->attempt_type === 'section' && $latestInProgress->section_type !== null => $latestInProgress->section_type,
            $latestInProgress !== null, ! $mergeState['supports_section_practice'] => 'full',
            ! empty($mergeState['has_fresh_rw']) && empty($mergeState['has_fresh_math']) => Section::TYPE_MATH,
            ! empty($mergeState['has_fresh_math']) && empty($mergeState['has_fresh_rw']) => Section::TYPE_RW,
            default => 'full',
        };
    }

    private function assertPublicTrialCreationAllowed(string $ipHash): void
    {
        foreach ([['public_trial_create_10', 'ten_minutes'], ['public_trial_create_60', 'hour']] as [$key, $window]) {
            $limit = config("public_trial.creation_limits.{$window}");
            $limiterKey = "{$key}:{$ipHash}";
            if (RateLimiter::tooManyAttempts($limiterKey, (int) $limit['attempts'])) {
                $retry = max(1, RateLimiter::availableIn($limiterKey));
                abort(response('Too many new guest practice attempts. Please try again in '.$retry.' seconds.', 429)
                    ->header('Retry-After', (string) $retry));
            }
        }
    }
}
