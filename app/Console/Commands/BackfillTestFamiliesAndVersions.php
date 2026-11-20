<?php

namespace App\Console\Commands;

use App\Models\Module;
use App\Models\Section;
use App\Models\Test;
use App\Models\TestFamily;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class BackfillTestFamiliesAndVersions extends Command
{
    protected $signature = 'tests:backfill-families-and-versions
                            {--dry-run : Report what would be converted without modifying data}
                            {--limit=100 : Maximum number of tests to process}';

    protected $description = 'Idempotently backfill test families and freeze baseline published versions';

    public function handle(): int
    {
        if (! Schema::hasTable('test_families') || ! Schema::hasColumn('tests', 'test_family_id')) {
            $this->error('The test_families table or test_family_id column does not exist yet. Run migrations first.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));

        $tests = Test::whereNull('test_family_id')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($tests->isEmpty()) {
            $this->info('No tests without family found. Everything is up to date.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            '%s %d test(s) for family and version backfill...',
            $dryRun ? 'Evaluating' : 'Processing',
            $tests->count()
        ));

        $mutableQuestionMap = [];
        $processedCount = 0;
        $draftCreatedCount = 0;

        foreach ($tests as $test) {
            $hasAttempts = DB::table('user_tests')->where('test_id', $test->id)->exists();
            $hasAssignments = DB::table('assignments')->where('test_id', $test->id)->exists();
            $hasExamSessions = DB::table('exam_sessions')->where('test_id', $test->id)->exists();
            $isActive = $test->status === 'active';

            $needsRetainedVersion = $hasAttempts || $hasAssignments || $hasExamSessions || $isActive;

            if ($dryRun) {
                $this->line(sprintf(
                    '  - Test #%d "%s": %s',
                    $test->id,
                    $test->title,
                    $needsRetainedVersion ? 'Would freeze as v1 published snapshot and create editable draft' : 'Would assign family as draft'
                ));
                $processedCount++;
                if ($needsRetainedVersion) {
                    $draftCreatedCount++;
                }

                continue;
            }

            DB::transaction(function () use ($test, $needsRetainedVersion, &$mutableQuestionMap, &$draftCreatedCount) {
                if (! $needsRetainedVersion) {
                    $family = TestFamily::create([
                        'draft_test_id' => $test->id,
                        'current_published_test_id' => null,
                        'version_counter' => 0,
                        'is_published' => false,
                        'library_order' => $test->library_order,
                        'featured_order' => $test->featured_order,
                        'is_featured' => (bool) $test->is_featured,
                        'library_category' => $test->library_category,
                    ]);

                    $test->update([
                        'test_family_id' => $family->id,
                        'version_number' => null,
                        'published_at' => null,
                        'superseded_at' => null,
                        'has_unpublished_changes' => false,
                    ]);
                } else {
                    $family = TestFamily::create([
                        'draft_test_id' => null,
                        'current_published_test_id' => $test->id,
                        'version_counter' => 1,
                        'is_published' => $test->status === 'active',
                        'library_order' => $test->library_order,
                        'featured_order' => $test->featured_order,
                        'is_featured' => (bool) $test->is_featured,
                        'library_category' => $test->library_category,
                    ]);

                    $test->update([
                        'test_family_id' => $family->id,
                        'version_number' => 1,
                        'published_at' => $test->updated_at ?? now(),
                        'superseded_at' => null,
                        'has_unpublished_changes' => false,
                        'status' => 'active',
                    ]);

                    // Create separate editable draft
                    $draft = $test->replicate(['created_at', 'updated_at', 'deleted_at']);
                    $draft->ulid = (string) Str::ulid();
                    $draft->test_family_id = $family->id;
                    $draft->version_number = null;
                    $draft->published_at = null;
                    $draft->superseded_at = null;
                    $draft->has_unpublished_changes = false;
                    $draft->status = 'active';
                    $draft->is_public = false;
                    $draft->save();

                    $family->update(['draft_test_id' => $draft->id]);

                    // Move test shares to draft
                    DB::table('test_shares')->where('test_id', $test->id)->update(['test_id' => $draft->id]);

                    // Deep copy sections & modules with canonical mutable questions
                    $test->loadMissing('sections.modules.questions.answerChoices', 'sections.modules.questions.sprCorrectAnswers', 'sections.modules.questions.passage', 'sections.modules.questions.explanation');

                    // Find all section and module attachments belonging to retained tests (the test being backfilled,
                    // published versions, or tests with attempts, assignments, or exam sessions).
                    // Inspect both direct sections.test_id and section_modules pivot to preserve historical references.
                    $retainedTestIds = DB::table('tests')
                        ->where('id', $test->id)
                        ->orWhereNotNull('version_number')
                        ->orWhereExists(function ($query) {
                            $query->select(DB::raw(1))->from('user_tests')->whereColumn('user_tests.test_id', 'tests.id');
                        })
                        ->orWhereExists(function ($query) {
                            $query->select(DB::raw(1))->from('assignments')->whereColumn('assignments.test_id', 'tests.id');
                        })
                        ->orWhereExists(function ($query) {
                            $query->select(DB::raw(1))->from('exam_sessions')->whereColumn('exam_sessions.test_id', 'tests.id');
                        })
                        ->select('id');

                    $retainedSectionIds = DB::table('sections')
                        ->whereIn('test_id', $retainedTestIds)
                        ->pluck('id');

                    $directRetainedModuleIds = DB::table('modules')
                        ->whereIn('section_id', $retainedSectionIds)
                        ->pluck('id');

                    $pivotRetainedModuleIds = DB::table('section_modules')
                        ->whereIn('section_id', $retainedSectionIds)
                        ->pluck('module_id');

                    $allRetainedModuleIds = $directRetainedModuleIds
                        ->concat($pivotRetainedModuleIds)
                        ->unique();

                    foreach ($test->sections as $sourceSection) {
                        $draftSection = Section::create([
                            'test_id' => $draft->id,
                            'name' => $sourceSection->name,
                            'type' => $sourceSection->type,
                            'order' => $sourceSection->order,
                            'created_by' => $sourceSection->created_by,
                            'is_public' => false,
                        ]);

                        foreach ($sourceSection->modules as $sourceModule) {
                            $draftModule = Module::create([
                                'section_id' => $draftSection->id,
                                'module_number' => $sourceModule->module_number,
                                'difficulty_level' => $sourceModule->difficulty_level,
                                'duration_minutes' => $sourceModule->duration_minutes,
                                'total_questions' => $sourceModule->total_questions,
                                'key' => ($sourceModule->key ?: 'MOD').'_DRAFT_'.strtoupper(Str::random(4)),
                                'order' => $sourceModule->order,
                                'created_by' => $sourceModule->created_by,
                                'is_public' => false,
                            ]);
                            $draftModule->sections()->syncWithoutDetaching([$draftSection->id]);

                            // Split mutable attachment if $sourceModule is shared with any editable draft section
                            $attachedSectionIds = DB::table('section_modules')
                                ->where('module_id', $sourceModule->id)
                                ->pluck('section_id')
                                ->push($sourceModule->section_id)
                                ->unique();

                            $draftSectionIds = DB::table('sections')
                                ->join('tests', 'tests.id', '=', 'sections.test_id')
                                ->whereIn('sections.id', $attachedSectionIds)
                                ->whereNotIn('tests.id', $retainedTestIds)
                                ->whereNull('tests.version_number')
                                ->pluck('sections.id');

                            $splitModules = [];
                            if ($draftSectionIds->isNotEmpty()) {
                                foreach ($draftSectionIds as $draftSecId) {
                                    DB::table('section_modules')
                                        ->where('module_id', $sourceModule->id)
                                        ->where('section_id', $draftSecId)
                                        ->delete();

                                    if ($sourceModule->section_id === $draftSecId) {
                                        $sourceModule->section_id = $sourceSection->id;
                                        $sourceModule->save();
                                    }

                                    $split = $sourceModule->replicate(['created_at', 'updated_at', 'deleted_at', 'ulid']);
                                    $split->ulid = (string) Str::ulid();
                                    $split->section_id = $draftSecId;
                                    $split->key = ($sourceModule->key ?: 'MOD').'_SPLIT_'.strtoupper(Str::random(4));
                                    $split->save();
                                    $split->sections()->syncWithoutDetaching([$draftSecId]);
                                    $splitModules[] = $split;
                                }
                            }

                            foreach ($sourceModule->questions as $sourceQuestion) {
                                $origId = $sourceQuestion->id;
                                $mutableId = null;

                                if ($sourceQuestion->is_snapshot && $sourceQuestion->canonical_question_id) {
                                    $mutableId = $sourceQuestion->canonical_question_id;
                                } elseif (isset($mutableQuestionMap[$origId])) {
                                    $mutableId = $mutableQuestionMap[$origId];
                                } else {
                                    $clonedPassageId = null;
                                    if ($sourceQuestion->passage_id && $sourceQuestion->passage) {
                                        $clonedPassage = $sourceQuestion->passage->replicate();
                                        $clonedPassage->save();
                                        $clonedPassageId = $clonedPassage->id;
                                    }

                                    $mutableQuestion = $sourceQuestion->replicate(['created_at', 'updated_at', 'deleted_at']);
                                    $mutableQuestion->is_snapshot = false;
                                    $mutableQuestion->canonical_question_id = null;
                                    $mutableQuestion->passage_id = $clonedPassageId;
                                    $mutableQuestion->save();

                                    foreach ($sourceQuestion->answerChoices as $choice) {
                                        $choiceClone = $choice->replicate();
                                        $choiceClone->question_id = $mutableQuestion->id;
                                        $choiceClone->save();
                                    }

                                    foreach ($sourceQuestion->sprCorrectAnswers as $spr) {
                                        DB::table('spr_correct_answers')->insert([
                                            'question_id' => $mutableQuestion->id,
                                            'answer' => $spr->answer,
                                            'answer_type' => $spr->answer_type ?? 'exact',
                                            'created_at' => now(),
                                        ]);
                                    }

                                    if ($sourceQuestion->explanation) {
                                        $expClone = $sourceQuestion->explanation->replicate();
                                        $expClone->question_id = $mutableQuestion->id;
                                        $expClone->save();
                                    }

                                    $sourceQuestion->update([
                                        'is_snapshot' => true,
                                        'canonical_question_id' => $mutableQuestion->id,
                                    ]);

                                    $mutableQuestionMap[$origId] = $mutableQuestion->id;
                                    $mutableId = $mutableQuestion->id;

                                    // Rewire ONLY modules that belong purely to drafts and have zero attachments to any retained test
                                    $draftModuleIds = DB::table('modules')
                                        ->whereNotIn('id', $allRetainedModuleIds)
                                        ->whereExists(function ($q) use ($origId) {
                                            $q->select(DB::raw(1))
                                                ->from('module_questions')
                                                ->whereColumn('module_questions.module_id', 'modules.id')
                                                ->where('module_questions.question_id', $origId);
                                        })
                                        ->pluck('id');

                                    if ($draftModuleIds->isNotEmpty()) {
                                        DB::table('module_questions')
                                            ->where('question_id', $origId)
                                            ->whereIn('module_id', $draftModuleIds)
                                            ->update(['question_id' => $mutableId]);
                                    }
                                }

                                $draftModule->questions()->attach($mutableId, [
                                    'position' => $sourceQuestion->pivot->position,
                                ]);
                                foreach ($splitModules as $splitMod) {
                                    $splitMod->questions()->attach($mutableId, [
                                        'position' => $sourceQuestion->pivot->position,
                                    ]);
                                }
                            }

                            if ($draftSectionIds->isNotEmpty()) {
                                foreach ($draftSectionIds as $draftSecId) {
                                    $dSec = Section::find($draftSecId);
                                    if ($dSec && $dSec->test) {
                                        $dSec->test->refreshTotalDuration();
                                    }
                                }
                            }
                        }
                    }

                    $draft->refreshTotalDuration();
                    $draftCreatedCount++;
                }
            });

            $processedCount++;
        }

        $this->info(sprintf(
            '%s %d test(s); created %d separate editable draft(s).',
            $dryRun ? 'Dry run finished for' : 'Successfully backfilled',
            $processedCount,
            $draftCreatedCount
        ));

        return self::SUCCESS;
    }
}
