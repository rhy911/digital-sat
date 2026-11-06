<?php

namespace App\Services;

use App\Models\Module;
use App\Models\Question;
use App\Models\ScoreConversionSet;
use App\Models\Section;
use App\Models\Test;
use App\Models\TestFamily;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TestManagementService
{
    public function __construct(
        private TestStructureService $structures,
        private FormScoringAuditService $scoringAudit,
    ) {}

    /**
     * Auto-generate full SAT structure safely using transactions.
     */
    public function generateFullSatStructure(string $title, string $testType, ?int $userId = null): Test
    {
        return $this->createConfiguredTestFromBlueprint([
            'title' => $title,
            'test_type' => $testType,
            'status' => 'draft',
            'break_duration_minutes' => $testType === 'module_only' ? 0 : 10,
            'populate_from_pool' => false,
            'modules' => $this->defaultBlueprintModules($testType),
        ], null, $userId);
    }

    /**
     * @param  array<string, mixed>  $blueprint
     */
    public function createConfiguredTestFromBlueprint(array $blueprint, ?User $user = null, ?int $userId = null): Test
    {
        $this->structures->validateBlueprint($blueprint);
        $modules = collect((array) ($blueprint['modules'] ?? []))->values();

        if ($modules->isEmpty()) {
            throw ValidationException::withMessages([
                'modules' => 'At least one module row is required.',
            ]);
        }

        $requestedActive = ($blueprint['status'] ?? 'draft') === 'active';

        $draft = DB::transaction(function () use ($blueprint, $modules, $user, $userId) {
            $test = Test::create([
                'title' => $blueprint['title'],
                'test_type' => $blueprint['test_type'] ?? 'custom_test',
                'break_duration_minutes' => (int) ($blueprint['break_duration_minutes'] ?? 0),
                'status' => 'draft',
                'created_by' => $userId,
                'is_public' => false,
            ]);

            $family = TestFamily::create([
                'draft_test_id' => $test->id,
                'current_published_test_id' => null,
                'version_counter' => 0,
                'is_published' => false,
            ]);
            $test->update(['test_family_id' => $family->id]);

            $sections = [];
            $usedQuestionIds = collect();

            foreach ($modules as $index => $moduleData) {
                $sectionType = $moduleData['section_type'];
                if (! isset($sections[$sectionType])) {
                    $sections[$sectionType] = Section::create([
                        'test_id' => $test->id,
                        'type' => $sectionType,
                        'name' => $sectionType === Section::TYPE_RW ? 'Reading and Writing' : 'Math',
                        'order' => $sectionType === Section::TYPE_RW ? 1 : 2,
                        'created_by' => $userId,
                        'is_public' => false,
                    ]);
                }

                $section = $sections[$sectionType];
                $module = $this->createStandardModuleForSection(
                    $section,
                    (int) $moduleData['module_number'],
                    $moduleData['difficulty_level'],
                    (int) $moduleData['duration_minutes'],
                    (int) $moduleData['total_questions'],
                    $userId,
                    $index + 1
                );

                if (! empty($blueprint['populate_from_pool'])) {
                    $questions = $this->selectQuestionsForModule(
                        $sectionType,
                        (int) $moduleData['total_questions'],
                        $usedQuestionIds->all(),
                        $user
                    );

                    if ($questions->count() < (int) $moduleData['total_questions']) {
                        throw ValidationException::withMessages([
                            "modules.{$index}.total_questions" => sprintf(
                                'Not enough complete %s questions in the pool. Needed %d, found %d.',
                                $sectionType === Section::TYPE_RW ? 'Reading & Writing' : 'Math',
                                (int) $moduleData['total_questions'],
                                $questions->count()
                            ),
                        ]);
                    }

                    foreach ($questions->values() as $position => $question) {
                        $module->questions()->attach($question->id, ['position' => $position + 1]);
                        $usedQuestionIds->push($question->id);
                    }
                }
            }

            $test->refreshTotalDuration();

            return $test->load('sections.modules.questions');
        });

        if ($requestedActive) {
            return $this->publishTest($draft, $user);
        }

        return $draft;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function defaultBlueprintModules(string $testType): array
    {
        if ($testType === 'module_only') {
            return [
                $this->moduleRow(Section::TYPE_RW, 1, Module::DIFFICULTY_STANDARD, Module::RW_DURATION, Module::RW_QUESTIONS),
            ];
        }

        if ($testType === 'short_test') {
            return [
                $this->moduleRow(Section::TYPE_RW, 1, Module::DIFFICULTY_STANDARD, 20, 15),
                $this->moduleRow(Section::TYPE_MATH, 1, Module::DIFFICULTY_STANDARD, 20, 12),
            ];
        }

        if ($testType === Test::TYPE_FULL) {
            return [
                $this->moduleRow(Section::TYPE_RW, 1, Module::DIFFICULTY_STANDARD, Module::RW_DURATION, Module::RW_QUESTIONS),
                $this->moduleRow(Section::TYPE_RW, 2, Module::DIFFICULTY_STANDARD, Module::RW_DURATION, Module::RW_QUESTIONS),
                $this->moduleRow(Section::TYPE_MATH, 1, Module::DIFFICULTY_STANDARD, Module::MATH_DURATION, Module::MATH_QUESTIONS),
                $this->moduleRow(Section::TYPE_MATH, 2, Module::DIFFICULTY_STANDARD, Module::MATH_DURATION, Module::MATH_QUESTIONS),
            ];
        }

        return [
            $this->moduleRow(Section::TYPE_RW, 1, Module::DIFFICULTY_STANDARD, Module::RW_DURATION, Module::RW_QUESTIONS),
            $this->moduleRow(Section::TYPE_RW, 2, Module::DIFFICULTY_EASY, Module::RW_DURATION, Module::RW_QUESTIONS),
            $this->moduleRow(Section::TYPE_RW, 2, Module::DIFFICULTY_HARD, Module::RW_DURATION, Module::RW_QUESTIONS),
            $this->moduleRow(Section::TYPE_MATH, 1, Module::DIFFICULTY_STANDARD, Module::MATH_DURATION, Module::MATH_QUESTIONS),
            $this->moduleRow(Section::TYPE_MATH, 2, Module::DIFFICULTY_EASY, Module::MATH_DURATION, Module::MATH_QUESTIONS),
            $this->moduleRow(Section::TYPE_MATH, 2, Module::DIFFICULTY_HARD, Module::MATH_DURATION, Module::MATH_QUESTIONS),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function moduleRow(string $sectionType, int $moduleNumber, string $difficultyLevel, int $durationMinutes, int $totalQuestions): array
    {
        return [
            'section_type' => $sectionType,
            'module_number' => $moduleNumber,
            'difficulty_level' => $difficultyLevel,
            'duration_minutes' => $durationMinutes,
            'total_questions' => $totalQuestions,
        ];
    }

    /**
     * @param  array<int, int|string>  $excludedIds
     * @return Collection<int, Question>
     */
    private function selectQuestionsForModule(string $sectionType, int $limit, array $excludedIds, ?User $user): Collection
    {
        return Question::visibleTo($user)
            ->where('section_type', $sectionType)
            ->where('is_complete', true)
            ->when(! empty($excludedIds), fn ($query) => $query->whereNotIn('id', $excludedIds))
            ->orderBy('is_pretest')
            ->orderBy('difficulty')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Create standard module helper.
     */
    private function createStandardModuleForSection(Section $section, int $moduleNumber, string $difficultyLevel, int $duration, int $totalQuestions, ?int $userId = null, ?int $order = null): Module
    {
        $uniqueKey = strtoupper(substr($section->type, 0, 2)).'_M'.$moduleNumber.'_'.strtoupper($difficultyLevel).'_'.strtoupper(Str::random(6));
        $order ??= ($moduleNumber === 1) ? 1 : (($difficultyLevel === Module::DIFFICULTY_EASY) ? 2 : 3);

        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => $moduleNumber,
            'difficulty_level' => $difficultyLevel,
            'duration_minutes' => $duration,
            'total_questions' => $totalQuestions,
            'key' => $uniqueKey,
            'order' => $order,
            'created_by' => $userId,
            'is_public' => false,
        ]);

        $module->sections()->syncWithoutDetaching([$section->id]);

        return $module;
    }

    /**
     * Clone a Test (Hierarchy only).
     */
    public function cloneTest(Test|int $source, ?int $userId = null): Test
    {
        $test = $source instanceof Test ? $source : Test::findOrFail($source);

        return DB::transaction(function () use ($test, $userId) {
            $test->load('sections.modules.questions');
            $clone = $this->newDraft($test->title.' (Clone)', $test->test_type, $userId);
            $clone->description = $test->description;
            $clone->break_duration_minutes = $test->break_duration_minutes;
            $clone->save();
            foreach ($test->sections as $section) {
                $this->copySection($section, $clone, $userId);
            }

            return $clone->load('sections.modules.questions');
        });
    }

    /**
     * Clone a Module (Hierarchy only).
     */
    public function cloneModule(Module|int $source, Section|int|null $destination = null, ?int $userId = null): Module
    {
        $module = $source instanceof Module ? $source : Module::findOrFail($source);
        $destination = $destination instanceof Section ? $destination : ($destination ? Section::findOrFail($destination) : null);

        if ($destination) {
            $destTest = $destination->test;
            if ($destTest && ($destTest->version_number !== null || ($destTest->family && $destTest->family->is_published))) {
                throw ValidationException::withMessages(['destination_test_id' => 'Published versions are immutable.']);
            }

            if ($destination->modules()->where('module_number', $module->module_number)
                ->where('difficulty_level', $module->difficulty_level)->exists()) {
                throw ValidationException::withMessages(['destination_test_id' => 'Destination section already contains this module number and difficulty.']);
            }
        }

        return DB::transaction(function () use ($module, $destination, $userId) {
            $module->loadMissing('questions.answerChoices', 'questions.sprCorrectAnswers', 'questions.explanation', 'questions.passage');
            $clone = $module->replicate();
            $clone->ulid = (string) Str::ulid();
            $clone->key = ($module->key ?: 'MODULE').'_CLONE_'.strtoupper(Str::random(6));
            $clone->section_id = $destination?->id;
            $clone->created_by = $userId;
            $clone->is_public = false;
            $clone->save();
            if ($destination) {
                $clone->sections()->syncWithoutDetaching([$destination->id]);
            }

            foreach ($module->questions as $question) {
                $targetQuestionId = $question->id;
                if ($question->is_snapshot) {
                    if ($question->canonical_question_id && Question::where('id', $question->canonical_question_id)->where('is_snapshot', false)->exists()) {
                        $targetQuestionId = $question->canonical_question_id;
                    } else {
                        $targetQuestionId = $this->createEditableQuestionCopy($question, $userId);
                    }
                }
                $clone->questions()->attach($targetQuestionId, ['position' => $question->pivot->position]);
            }

            $clone->unsetRelation('questions');

            return $clone->load('questions');
        });
    }

    private function createEditableQuestionCopy(Question $question, ?int $userId = null): int
    {
        $clonedPassageId = null;
        if ($question->passage_id && $question->passage) {
            $clonedPassage = $question->passage->replicate(['created_at', 'updated_at', 'deleted_at']);
            $clonedPassage->save();
            $clonedPassageId = $clonedPassage->id;
        }

        $copy = $question->replicate(['created_at', 'updated_at', 'deleted_at']);
        $copy->is_snapshot = false;
        $copy->canonical_question_id = null;
        $copy->passage_id = $clonedPassageId;
        if ($userId) {
            $copy->created_by = $userId;
        }
        $copy->save();

        foreach ($question->answerChoices as $choice) {
            $choiceCopy = $choice->replicate(['created_at', 'updated_at']);
            $choiceCopy->question_id = $copy->id;
            $choiceCopy->save();
        }

        foreach ($question->sprCorrectAnswers as $spr) {
            DB::table('spr_correct_answers')->insert([
                'question_id' => $copy->id,
                'answer' => $spr->answer,
                'answer_type' => $spr->answer_type ?? 'exact',
                'created_at' => now(),
            ]);
        }

        if ($question->explanation) {
            $expCopy = $question->explanation->replicate(['created_at', 'updated_at']);
            $expCopy->question_id = $copy->id;
            $expCopy->save();
        }

        return $copy->id;
    }

    public function copySection(Section $source, Test $destination, ?int $userId = null): Section
    {
        if ($destination->version_number !== null || ($destination->family && $destination->family->is_published)) {
            throw ValidationException::withMessages(['destination_test_id' => 'Published versions are immutable.']);
        }

        if ($destination->sections()->where('type', $source->type)->exists()) {
            throw ValidationException::withMessages(['destination_test_id' => 'Destination already contains this section type.']);
        }

        return DB::transaction(function () use ($source, $destination, $userId) {
            $source->load('modules.questions');
            $section = $this->createSection($source, $destination, $userId);
            foreach ($source->modules as $module) {
                $this->cloneModule($module, $section, $userId);
            }
            $destination->refreshTotalDuration();

            return $section->load('modules.questions');
        });
    }

    public function deriveFromSection(Section $source, string $title, int $userId): Test
    {
        return DB::transaction(function () use ($source, $title, $userId) {
            $test = $this->newDraft($title, Test::TYPE_SECTION_ONLY, $userId);
            $this->copySection($source, $test, $userId);

            return $test->load('sections.modules.questions');
        });
    }

    public function deriveFromModule(Module $source, Section $sourceSection, string $title, int $userId): Test
    {
        return DB::transaction(function () use ($source, $sourceSection, $title, $userId) {
            $test = $this->newDraft($title, Test::TYPE_MODULE_ONLY, $userId);
            $section = $this->createSection($sourceSection, $test, $userId);
            $this->cloneModule($source, $section, $userId);
            $test->refreshTotalDuration();

            return $test->load('sections.modules.questions');
        });
    }

    public function ensureFamilyForTest(Test $test): TestFamily
    {
        if ($test->test_family_id && $test->family) {
            return $test->family;
        }

        return DB::transaction(function () use ($test) {
            $test->refresh();
            if ($test->test_family_id) {
                $family = TestFamily::find($test->test_family_id);
                if ($family) {
                    return $family;
                }
            }

            $isPublishedVersion = $test->version_number !== null;
            $family = TestFamily::create([
                'draft_test_id' => $isPublishedVersion ? null : $test->id,
                'current_published_test_id' => ($test->status === 'active' || $isPublishedVersion) ? $test->id : null,
                'version_counter' => $test->version_number ?? ($test->status === 'active' ? 1 : 0),
                'is_published' => $test->status === 'active',
            ]);

            $test->update(['test_family_id' => $family->id]);

            return $family;
        });
    }

    public function publishTest(Test $draft, ?User $user = null): Test
    {
        if ($draft->version_number !== null) {
            throw ValidationException::withMessages([
                'test' => 'Cannot publish an immutable published version. Publish the family draft instead.',
            ]);
        }

        $family = $this->ensureFamilyForTest($draft);

        return DB::transaction(function () use ($draft, $family, $user) {
            $family = TestFamily::where('id', $family->id)->lockForUpdate()->firstOrFail();
            $draft = Test::with([
                'sections.modules.questions.answerChoices',
                'sections.modules.questions.sprCorrectAnswers',
                'sections.modules.questions.passage',
                'sections.modules.questions.explanation',
            ])->where('id', $draft->id)->lockForUpdate()->firstOrFail();

            if ($user && $user->role !== 'admin' && $draft->created_by !== $user->id) {
                abort(403, 'Unauthorized to publish this test.');
            }

            $this->structures->validateForPublication($draft);

            $nextVersion = ($family->version_counter ?? 0) + 1;

            $publishedTest = $draft->replicate([
                'created_at',
                'updated_at',
                'deleted_at',
            ]);
            $publishedTest->test_family_id = $family->id;
            $publishedTest->version_number = $nextVersion;
            $publishedTest->published_at = now();
            $publishedTest->superseded_at = null;
            $publishedTest->has_unpublished_changes = false;
            $publishedTest->status = 'active';
            $publishedTest->is_public = $draft->is_public;
            $publishedTest->ulid = (string) Str::ulid();
            $publishedTest->save();

            $passageMap = [];
            foreach ($draft->sections as $sourceSection) {
                $section = Section::create([
                    'test_id' => $publishedTest->id,
                    'name' => $sourceSection->name,
                    'type' => $sourceSection->type,
                    'order' => $sourceSection->order,
                    'created_by' => $sourceSection->created_by,
                    'is_public' => false,
                ]);

                foreach ($sourceSection->modules as $sourceModule) {
                    $module = Module::create([
                        'section_id' => $section->id,
                        'module_number' => $sourceModule->module_number,
                        'difficulty_level' => $sourceModule->difficulty_level,
                        'duration_minutes' => $sourceModule->duration_minutes,
                        'total_questions' => $sourceModule->total_questions,
                        'key' => ($sourceModule->key ?: 'MOD').'_V'.$nextVersion.'_'.strtoupper(Str::random(4)),
                        'order' => $sourceModule->order,
                        'created_by' => $sourceModule->created_by,
                        'is_public' => false,
                    ]);
                    $module->sections()->syncWithoutDetaching([$section->id]);

                    foreach ($sourceModule->questions as $sourceQuestion) {
                        $clonedPassageId = null;
                        if ($sourceQuestion->passage_id && $sourceQuestion->passage) {
                            if (! isset($passageMap[$sourceQuestion->passage_id])) {
                                $clonedPassage = $sourceQuestion->passage->replicate();
                                $clonedPassage->save();
                                $passageMap[$sourceQuestion->passage_id] = $clonedPassage->id;
                            }
                            $clonedPassageId = $passageMap[$sourceQuestion->passage_id];
                        }

                        $snapshot = $sourceQuestion->replicate([
                            'created_at',
                            'updated_at',
                            'deleted_at',
                        ]);
                        $snapshot->is_snapshot = true;
                        $snapshot->canonical_question_id = $sourceQuestion->canonical_question_id ?: $sourceQuestion->id;
                        $snapshot->passage_id = $clonedPassageId;
                        $snapshot->save();

                        foreach ($sourceQuestion->answerChoices as $choice) {
                            $choiceClone = $choice->replicate();
                            $choiceClone->question_id = $snapshot->id;
                            $choiceClone->save();
                        }

                        foreach ($sourceQuestion->sprCorrectAnswers as $spr) {
                            DB::table('spr_correct_answers')->insert([
                                'question_id' => $snapshot->id,
                                'answer' => $spr->answer,
                                'answer_type' => $spr->answer_type ?? 'exact',
                                'created_at' => now(),
                            ]);
                        }

                        if ($sourceQuestion->explanation) {
                            $expClone = $sourceQuestion->explanation->replicate();
                            $expClone->question_id = $snapshot->id;
                            $expClone->save();
                        }

                        $module->questions()->attach($snapshot->id, [
                            'position' => $sourceQuestion->pivot->position,
                        ]);
                    }
                }
            }

            $publishedTest->refreshTotalDuration();

            $this->resolveInheritedScoreConversion($family, $publishedTest);

            if ($family->current_published_test_id) {
                $prev = Test::find($family->current_published_test_id);
                if ($prev && $prev->id !== $publishedTest->id) {
                    $prev->update(['superseded_at' => now()]);
                }
            }

            $family->update([
                'current_published_test_id' => $publishedTest->id,
                'version_counter' => $nextVersion,
                'is_published' => true,
            ]);

            $draft->update([
                'has_unpublished_changes' => false,
                'status' => 'active',
            ]);

            return $publishedTest->fresh(['sections.modules.questions']);
        });
    }

    public function unpublishTest(Test $draft, ?User $user = null): void
    {
        $family = $this->ensureFamilyForTest($draft);

        DB::transaction(function () use ($draft, $family, $user) {
            $family = TestFamily::where('id', $family->id)->lockForUpdate()->firstOrFail();
            if ($user && $user->role !== 'admin' && $draft->created_by !== $user->id) {
                abort(403, 'Unauthorized to unpublish this test.');
            }

            $family->update(['is_published' => false]);
            $draft->update(['status' => 'draft']);
        });
    }

    private function resolveInheritedScoreConversion(TestFamily $family, Test $newPublishedTest): ?ScoreConversionSet
    {
        $previousPublishedTestId = $family->current_published_test_id;
        $sourceSet = null;
        $sourceTest = null;

        // 1. Prefer newly approved conversions on the editable draft
        if ($family->draft_test_id) {
            $sourceSet = ScoreConversionSet::with('rows')
                ->where('test_id', $family->draft_test_id)
                ->where('status', ScoreConversionSet::STATUS_APPROVED)
                ->latest('version')
                ->first();
            if ($sourceSet) {
                $sourceTest = Test::find($family->draft_test_id);
            }
        }

        // 2. Otherwise fall back to inheriting from previous published version
        if (! $sourceSet && $previousPublishedTestId) {
            $sourceSet = ScoreConversionSet::with('rows')
                ->where('test_id', $previousPublishedTestId)
                ->where('status', ScoreConversionSet::STATUS_APPROVED)
                ->latest('version')
                ->first();
            if ($sourceSet) {
                $sourceTest = Test::find($previousPublishedTestId);
            }
        }

        if (! $sourceSet) {
            return null;
        }

        $newFingerprint = $this->scoringAudit->scoringFingerprint($newPublishedTest);
        $newFormChecksum = $this->scoringAudit->formChecksum($newPublishedTest);

        $sourceFingerprint = $sourceSet->scoring_fingerprint
            ?: ($sourceTest ? $this->scoringAudit->scoringFingerprint($sourceTest) : null);

        $isEligible = ($sourceFingerprint !== null && hash_equals($sourceFingerprint, $newFingerprint));

        $newSet = ScoreConversionSet::create([
            'test_id' => $newPublishedTest->id,
            'version' => 1,
            'status' => ScoreConversionSet::STATUS_DRAFT,
            'source_name' => $sourceSet->source_name,
            'source_url' => $sourceSet->source_url,
            'notes' => $sourceSet->notes,
            'checksum' => $sourceSet->checksum,
            'form_checksum' => $newFormChecksum,
            'inherited_from_set_id' => $sourceSet->id,
            'scoring_fingerprint' => $newFingerprint,
            'approved_by' => null,
            'approved_at' => null,
        ]);

        foreach ($sourceSet->rows as $row) {
            $newRow = $row->replicate();
            $newRow->score_conversion_set_id = $newSet->id;
            $newRow->save();
        }

        if ($isEligible) {
            $audit = $this->scoringAudit->audit($newPublishedTest, $newSet);
            if ($audit['eligible']) {
                $newSet->update([
                    'status' => ScoreConversionSet::STATUS_APPROVED,
                    'approved_by' => $sourceSet->approved_by,
                    'approved_at' => now(),
                ]);
            }
        }

        return $newSet;
    }

    private function newDraft(string $title, string $type, ?int $userId): Test
    {
        $test = Test::create([
            'title' => $title,
            'test_type' => $type,
            'status' => 'draft',
            'created_by' => $userId,
            'is_public' => false,
            'break_duration_minutes' => 0,
        ]);

        $family = TestFamily::create([
            'draft_test_id' => $test->id,
            'current_published_test_id' => null,
            'version_counter' => 0,
            'is_published' => false,
        ]);
        $test->update(['test_family_id' => $family->id]);

        return $test;
    }

    private function createSection(Section $source, Test $test, ?int $userId): Section
    {
        return Section::create([
            'test_id' => $test->id,
            'name' => $source->name,
            'type' => $source->type,
            'order' => $source->order,
            'created_by' => $userId,
            'is_public' => false,
        ]);
    }

    /**
     * Delete Test (with optional cascading deletion of children).
     */
    public function deleteTest(int $id, bool $deleteChildren, bool $forceDeleteAttempts = false): void
    {
        $test = Test::with('sections.modules.questions')->findOrFail($id);

        if ($forceDeleteAttempts) {
            $this->authorizeForceDelete();
        } else {
            if ($test->version_number !== null) {
                throw ValidationException::withMessages(['test' => 'Published test versions cannot be deleted directly.']);
            }

            if (DB::table('assignments')->where('test_id', $test->id)->exists()
                || DB::table('exam_sessions')->where('test_id', $test->id)->exists()) {
                throw ValidationException::withMessages(['test' => 'Cannot delete test with existing assignments or exam sessions.']);
            }

            if (DB::table('user_tests')->where('test_id', $test->id)->exists()) {
                throw ValidationException::withMessages(['test' => 'Cannot delete test with existing student attempts.']);
            }
        }

        DB::transaction(function () use ($test, $deleteChildren, $forceDeleteAttempts) {
            $batchId = (! $forceDeleteAttempts && $deleteChildren) ? (string) Str::uuid() : null;

            if ($test->test_family_id) {
                $family = TestFamily::where('id', $test->test_family_id)->lockForUpdate()->first();
                if ($family && ($family->draft_test_id === $test->id || $test->version_number === null)) {
                    $family->update(['is_published' => false]);
                }
            }

            if ($forceDeleteAttempts) {
                $this->preserveSharedModules($test);
                $this->purgeTestDependencies($test);
            }

            if ($deleteChildren) {
                $this->cascadeDeleteTestChildren($test, $forceDeleteAttempts, $batchId);
            }

            if ($batchId !== null) {
                $test->deletion_batch_id = $batchId;
                $test->save();
            }

            $forceDeleteAttempts ? $test->forceDelete() : $test->delete();
        });
    }

    private function authorizeForceDelete(): void
    {
        $user = auth()->user();
        if (! $user || $user->role !== 'admin') {
            abort(403, 'Only administrators can force-delete tests.');
        }
    }

    private function preserveSharedModules(Test $test): void
    {
        $sectionIds = DB::table('sections')->where('test_id', $test->id)->pluck('id');
        if ($sectionIds->isEmpty()) {
            return;
        }

        $attachedModuleIds = DB::table('section_modules')
            ->whereIn('section_id', $sectionIds)
            ->pluck('module_id')
            ->concat(DB::table('modules')->whereIn('section_id', $sectionIds)->pluck('id'))
            ->unique();

        foreach ($attachedModuleIds as $modId) {
            $otherSectionId = DB::table('section_modules')
                ->where('module_id', $modId)
                ->whereNotIn('section_id', $sectionIds)
                ->value('section_id');

            $mod = Module::withTrashed()->find($modId);
            if (! $mod) {
                continue;
            }

            $isAttachedElsewhere = $otherSectionId !== null
                || (! in_array($mod->section_id, $sectionIds->all()) && Section::where('id', $mod->section_id)->exists());

            if ($isAttachedElsewhere) {
                DB::table('section_modules')
                    ->where('module_id', $modId)
                    ->whereIn('section_id', $sectionIds)
                    ->delete();

                if (in_array($mod->section_id, $sectionIds->all()) && $otherSectionId !== null) {
                    $mod->update(['section_id' => $otherSectionId]);
                }
            }
        }
    }

    /**
     * Explicitly strip rows that block a hard delete but aren't covered by cascading FKs.
     */
    private function purgeTestDependencies(Test $test): void
    {
        $sectionIds = DB::table('sections')->where('test_id', $test->id)->pluck('id');
        $moduleIds = DB::table('modules')->whereIn('section_id', $sectionIds)->pluck('id');

        $exclusiveModuleIds = $moduleIds->filter(function ($moduleId) use ($sectionIds, $test) {
            if (DB::table('section_modules')->where('module_id', $moduleId)->whereNotIn('section_id', $sectionIds)->exists()) {
                return false;
            }
            $secId = DB::table('modules')->where('id', $moduleId)->value('section_id');
            if ($secId && DB::table('sections')->where('id', $secId)->where('test_id', '!=', $test->id)->exists()) {
                return false;
            }

            return true;
        })->values();

        $questionIds = collect();
        if ($exclusiveModuleIds->isNotEmpty()) {
            $questionIds = DB::table('module_questions')->whereIn('module_id', $exclusiveModuleIds)->pluck('question_id');
        }

        $exclusiveQuestionIds = $questionIds->filter(function ($questionId) use ($exclusiveModuleIds) {
            return ! DB::table('module_questions')
                ->where('question_id', $questionId)
                ->whereNotIn('module_id', $exclusiveModuleIds)
                ->exists();
        })->values();

        $userTestIds = DB::table('user_tests')->where('test_id', $test->id)->pluck('id');

        if ($exclusiveQuestionIds->isNotEmpty()) {
            DB::table('user_test_answers')->whereIn('question_id', $exclusiveQuestionIds)->delete();
        }

        if ($userTestIds->isNotEmpty()) {
            DB::table('user_test_answers')->whereIn('user_test_id', $userTestIds)->delete();
            DB::table('user_test_module_submissions')->whereIn('user_test_id', $userTestIds)->delete();
            DB::table('user_test_score_revisions')->whereIn('user_test_id', $userTestIds)->delete();
        }

        if ($exclusiveModuleIds->isNotEmpty()) {
            DB::table('user_test_module_submissions')->whereIn('module_id', $exclusiveModuleIds)->delete();
            DB::table('user_test_module_submissions')->whereIn('issued_next_module_id', $exclusiveModuleIds)->delete();
        }

        if ($userTestIds->isNotEmpty()) {
            DB::table('user_tests')->whereIn('id', $userTestIds)->delete();
        }

        $assignmentIds = DB::table('assignments')->where('test_id', $test->id)->pluck('id');
        if ($assignmentIds->isNotEmpty()) {
            DB::table('assignment_recipients')->whereIn('assignment_id', $assignmentIds)->delete();
            DB::table('assignments')->where('test_id', $test->id)->delete();
        }

        $sessionIds = DB::table('exam_sessions')->where('test_id', $test->id)->pluck('id');
        if ($sessionIds->isNotEmpty()) {
            DB::table('exam_sessions')->where('test_id', $test->id)->delete();
        }
    }

    private function cascadeDeleteTestChildren(Test $test, bool $force, ?string $batchId = null): void
    {
        $sectionIds = DB::table('sections')->where('test_id', $test->id)->pluck('id');
        $modules = $test->sections->flatMap(fn (Section $section) => $section->modules)->values();

        $exclusiveModules = $modules->filter(function ($module) use ($sectionIds, $test) {
            if (DB::table('section_modules')->where('module_id', $module->id)->whereNotIn('section_id', $sectionIds)->exists()) {
                return false;
            }
            if ($module->section_id && Section::where('id', $module->section_id)->where('test_id', '!=', $test->id)->exists()) {
                return false;
            }

            return true;
        })->values();

        $this->deleteQuestionsOwnedByModules($exclusiveModules, $force, $batchId);

        foreach ($test->sections as $section) {
            foreach ($section->modules as $module) {
                if (! $exclusiveModules->contains('id', $module->id)) {
                    continue;
                }
                if ($batchId !== null) {
                    $module->deletion_batch_id = $batchId;
                    $module->save();
                }
                $force ? $module->forceDelete() : $module->delete();
            }
            if ($batchId !== null) {
                $section->deletion_batch_id = $batchId;
                $section->save();
            }
            $force ? $section->forceDelete() : $section->delete();
        }
    }

    /**
     * Delete question rows only when the modules being deleted are their sole
     * owners. Test/module clones intentionally share question-bank rows.
     *
     * @param  iterable<int, Module>  $modules
     */
    private function deleteQuestionsOwnedByModules(iterable $modules, bool $force, ?string $batchId = null): void
    {
        $modules = collect($modules);
        $moduleIds = $modules->pluck('id')->filter()->values();

        if ($moduleIds->isEmpty()) {
            return;
        }

        $questionIds = DB::table('module_questions')
            ->whereIn('module_id', $moduleIds)
            ->distinct()
            ->pluck('question_id');

        foreach ($questionIds as $questionId) {
            $hasOtherModuleReference = DB::table('module_questions')
                ->where('question_id', $questionId)
                ->whereNotIn('module_id', $moduleIds)
                ->exists();

            if ($hasOtherModuleReference) {
                continue;
            }

            $question = Question::withTrashed()->find($questionId);
            if (! $question) {
                continue;
            }

            // Historical answers retain a restricted FK to the question. Keep
            // the row rather than breaking score history during a force purge.
            if ($force && DB::table('user_test_answers')->where('question_id', $questionId)->exists()) {
                continue;
            }

            if ($batchId !== null) {
                $question->deletion_batch_id = $batchId;
                $question->save();
            }

            $force ? $question->forceDelete() : $question->delete();
        }
    }

    /**
     * Delete Section (with optional cascading deletion of children).
     */
    public function deleteSection(int $id, bool $deleteChildren): void
    {
        $section = Section::with(['test', 'modules.questions'])->findOrFail($id);
        $test = $section->test;

        if ($test && DB::table('user_tests')->where('test_id', $test->id)->exists()) {
            throw ValidationException::withMessages(['section' => 'Cannot delete section of a test with existing student attempts.']);
        }

        DB::transaction(function () use ($section, $deleteChildren) {
            $batchId = $deleteChildren ? (string) Str::uuid() : null;

            if ($deleteChildren) {
                $this->deleteQuestionsOwnedByModules($section->modules, false, $batchId);
                foreach ($section->modules as $module) {
                    if ($batchId !== null) {
                        $module->deletion_batch_id = $batchId;
                        $module->save();
                    }
                    $module->delete();
                }
            }
            if ($batchId !== null) {
                $section->deletion_batch_id = $batchId;
                $section->save();
            }
            $section->delete();
        });

        if ($test) {
            $test->refreshTotalDuration();
        }
    }

    /**
     * Delete Module (with optional cascading deletion of children).
     */
    public function deleteModule(int $id, bool $deleteChildren): void
    {
        $module = Module::with(['section.test', 'questions'])->findOrFail($id);
        $test = $module->section->test ?? null;

        if ($test && DB::table('user_tests')->where('test_id', $test->id)->exists()) {
            throw ValidationException::withMessages(['module' => 'Cannot delete module of a test with existing student attempts.']);
        }

        DB::transaction(function () use ($module, $deleteChildren) {
            $batchId = $deleteChildren ? (string) Str::uuid() : null;

            if ($deleteChildren) {
                $this->deleteQuestionsOwnedByModules([$module], false, $batchId);
            }
            if ($batchId !== null) {
                $module->deletion_batch_id = $batchId;
                $module->save();
            }
            $module->delete();
        });

        if ($test) {
            $test->refreshTotalDuration();
        }
    }
}
