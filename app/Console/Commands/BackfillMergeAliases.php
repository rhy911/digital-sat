<?php

namespace App\Console\Commands;

use App\Models\UserTest;
use App\Models\UserTestAnswer;
use App\Models\UserTestMergeAlias;
use App\Models\UserTestModuleSubmission;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillMergeAliases extends Command
{
    protected $signature = 'attempts:backfill-merge-aliases
                            {--dry-run : Simulate the backfill without writing aliases}
                            {--cursor=0 : Start processing after this source Attempt ID}
                            {--limit=100 : Maximum number of source attempts to inspect}';

    protected $description = 'Idempotently backfill merge aliases for retained historical section attempts';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $cursor = (int) $this->option('cursor');
        $limit = max(1, (int) $this->option('limit'));

        $query = UserTest::query()
            ->where('attempt_type', 'section')
            ->where('status', 'completed')
            ->whereNotNull('assignment_id')
            ->whereDoesntHave('mergeAliasAsSource')
            ->where('id', '>', $cursor)
            ->orderBy('id')
            ->limit($limit);

        $sources = $query->get();

        if ($sources->isEmpty()) {
            $this->info("No unlinked retained section attempts found after cursor {$cursor}.");

            return 0;
        }

        $processed = 0;
        $linked = 0;
        $ambiguous = 0;
        $lastId = $cursor;

        foreach ($sources as $source) {
            $lastId = $source->id;
            $processed++;

            $candidates = UserTest::where('user_id', $source->user_id)
                ->where('test_id', $source->test_id)
                ->where('attempt_type', 'full')
                ->where('status', 'completed')
                ->where('id', '!=', $source->id)
                ->get();

            if ($candidates->isEmpty()) {
                continue;
            }

            $sourceAnswers = UserTestAnswer::where('user_test_id', $source->id)
                ->get(['module_id', 'question_id', 'selected_answer', 'is_correct', 'time_spent', 'question_snapshot', 'created_at']);

            if ($sourceAnswers->isEmpty()) {
                continue;
            }
            $answersHaveEvidence = $sourceAnswers->every(function ($answer) {
                $snapshot = $answer->question_snapshot;

                return is_array($snapshot)
                    && isset($snapshot['section_type'], $snapshot['question_type'])
                    && is_string($snapshot['stem'] ?? null)
                    && trim($snapshot['stem']) !== ''
                    && is_bool($snapshot['is_pretest'] ?? null)
                    && $answer->getRawOriginal('is_correct') !== null
                    && $answer->getRawOriginal('time_spent') !== null
                    && $answer->getRawOriginal('created_at') !== null;
            });
            if (! $answersHaveEvidence) {
                continue;
            }

            $sourceSubmissionsList = UserTestModuleSubmission::where('user_test_id', $source->id)->get();
            if ($sourceSubmissionsList->isEmpty()) {
                continue;
            }
            $sourceSubmissions = $sourceSubmissionsList->pluck('result', 'module_id')->all();

            $matchingDestinations = [];

            foreach ($candidates as $candidate) {
                $candidateAnswers = UserTestAnswer::where('user_test_id', $candidate->id)
                    ->whereIn('question_id', $sourceAnswers->pluck('question_id'))
                    ->get(['module_id', 'question_id', 'selected_answer', 'is_correct', 'time_spent', 'question_snapshot', 'created_at'])
                    ->keyBy(fn ($a) => $a->module_id.':'.$a->question_id);

                if ($candidateAnswers->count() < $sourceAnswers->count()) {
                    continue;
                }

                $answersMatch = true;
                foreach ($sourceAnswers as $sa) {
                    $ca = $candidateAnswers->get($sa->module_id.':'.$sa->question_id);
                    if (! $ca || ! is_array($ca->question_snapshot)
                        || ! isset($ca->question_snapshot['section_type'], $ca->question_snapshot['question_type'])
                        || ! is_string($ca->question_snapshot['stem'] ?? null)
                        || trim($ca->question_snapshot['stem']) === ''
                        || ! is_bool($ca->question_snapshot['is_pretest'] ?? null)
                        || $ca->getRawOriginal('is_correct') === null
                        || $ca->getRawOriginal('time_spent') === null
                        || $ca->getRawOriginal('created_at') === null) {
                        $answersMatch = false;
                        break;
                    }
                    if ($ca->selected_answer !== $sa->selected_answer
                        || (int) $ca->time_spent !== (int) $sa->time_spent
                        || (int) $ca->is_correct !== (int) $sa->is_correct
                        || (string) $ca->getRawOriginal('question_snapshot') !== (string) $sa->getRawOriginal('question_snapshot')
                        || ! $ca->created_at->equalTo($sa->created_at)) {
                        $answersMatch = false;
                        break;
                    }
                }

                if (! $answersMatch) {
                    continue;
                }

                $candidateSubmissions = UserTestModuleSubmission::where('user_test_id', $candidate->id)
                    ->whereIn('module_id', $sourceSubmissionsList->pluck('module_id'))
                    ->get()
                    ->keyBy('module_id');

                if ($candidateSubmissions->count() < $sourceSubmissionsList->count()) {
                    continue;
                }

                $receiptsMatch = true;
                foreach ($sourceSubmissionsList as $sourceSub) {
                    $candSub = $candidateSubmissions->get($sourceSub->module_id);
                    if (! $candSub) {
                        $receiptsMatch = false;
                        break;
                    }
                    if ($candSub->submitted_at != $sourceSub->submitted_at
                        || (int) $candSub->issued_next_module_id !== (int) $sourceSub->issued_next_module_id) {
                        $receiptsMatch = false;
                        break;
                    }

                    $candResult = (array) ($candSub->result ?? []);
                    $sourceResult = (array) ($sourceSub->result ?? []);

                    $candNormalized = $candResult;
                    $sourceNormalized = $sourceResult;
                    unset($candNormalized['redirect_url'], $candNormalized['results_url']);
                    unset($sourceNormalized['redirect_url'], $sourceNormalized['results_url']);

                    if ($candNormalized != $sourceNormalized) {
                        $receiptsMatch = false;
                        break;
                    }

                    if (isset($candResult['results_url'])
                        && ! str_contains((string) $candResult['results_url'], $candidate->ulid)
                        && ! str_contains((string) $candResult['results_url'], (string) $candidate->id)) {
                        $receiptsMatch = false;
                        break;
                    }
                }

                if (! $receiptsMatch) {
                    continue;
                }

                $matchingDestinations[] = $candidate;
            }

            if (count($matchingDestinations) !== 1) {
                if (count($matchingDestinations) > 1) {
                    $ambiguous++;
                    $this->warn("Source attempt {$source->id} ({$source->ulid}) has multiple matching destinations. Leaving ambiguous.");
                }

                continue;
            }

            $destination = $matchingDestinations[0];
            $terminalModuleId = UserTestModuleSubmission::where('user_test_id', $source->id)->latest('id')->value('module_id')
                ?? (int) $sourceAnswers->last()->module_id;

            if ($dryRun) {
                $this->line("[DRY-RUN] Would link source Attempt {$source->id} ({$source->ulid}) -> destination {$destination->id} ({$destination->ulid})");
            } else {
                DB::transaction(function () use ($source, $destination, $terminalModuleId, $sourceSubmissions) {
                    UserTestMergeAlias::create([
                        'source_user_test_id' => $source->id,
                        'source_ulid' => $source->ulid,
                        'user_id' => $source->user_id,
                        'destination_user_test_id' => $destination->id,
                        'terminal_module_id' => (int) $terminalModuleId,
                        'receipts' => $sourceSubmissions,
                        'exam_session_id' => $source->exam_session_id,
                        'guest_trial_expires_at' => $source->guest_trial_expires_at,
                        'guest_trial_absolute_expires_at' => $source->guest_trial_absolute_expires_at,
                    ]);
                });
                $this->info("Linked source Attempt {$source->id} ({$source->ulid}) -> destination {$destination->id} ({$destination->ulid})");
            }

            $linked++;
        }

        $this->info("Done. Processed: {$processed}, Linked: {$linked}, Ambiguous: {$ambiguous}. Next cursor: {$lastId}");

        return 0;
    }
}
