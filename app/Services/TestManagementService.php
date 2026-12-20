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
                        $copyId = $this->createEditableQuestionCopy($question, $userId);
                        $module->questions()->attach($copyId, ['position' => $position + 1]);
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
            $clone->library_order = null;
            $clone->featured_order = null;
            $clone->is_featured = false;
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
            if ($destTest && $destTest->hasImmutableContent()) {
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
                $this->markDraftDirty($destination->test);
            }

            foreach ($module->questions as $question) {
                $targetQuestionId = $this->createEditableQuestionCopy($question, $userId);
                $clone->questions()->attach($targetQuestionId, ['position' => $question->pivot->position]);
            }

            $clone->unsetRelation('questions');

            return $clone->load('questions');
        });
    }

    public function createEditableQuestionCopy(Question $question, ?int $userId = null): int
    {
        $question->loadMissing('passage', 'answerChoices', 'sprCorrectAnswers', 'explanation');
        $clonedPassageId = null;
        if ($question->passage_id && $question->passage) {
            $clonedPassage = $question->passage->replicate(['created_at', 'updated_at', 'deleted_at']);
            $clonedPassage->save();
            $clonedPassageId = $clonedPassage->id;
        }

        $copy = $question->replicate(['created_at', 'updated_at', 'deleted_at']);
        $copy->is_snapshot = false;
        $copy->canonical_question_id = null;
        $copy->deletion_batch_id = null;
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
        if ($destination->hasImmutableContent()) {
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
            $this->markDraftDirty($destination);

            return $section->load('modules.questions');
        });
    }

    public function markDraftDirty(?Test $test): void
    {
        if (! $test || $test->version_number !== null) {
            return;
        }

        if ($test->test_family_id
            && TestFamily::where('id', $test->test_family_id)->where('is_published', true)->exists()
            && ! $test->has_unpublished_changes
        ) {
            $test->update(['has_unpublished_changes' => true]);
        }
    }

    /**
     * Resolve a module's primary or pivot section without firing hidden queries on unloaded relations.
     */
    public function resolveModuleSection(Module $module): ?Section
    {
        if ($module->relationLoaded('section')) {
            /** @var Section|null $section */
            $section = $module->getRelation('section');
            if ($section !== null) {
                return $section;
            }
        }
        if ($module->relationLoaded('sections')) {
            /** @var Section|null $pivotSection */
            $pivotSection = $module->getRelation('sections')->first();
            if ($pivotSection !== null) {
                return $pivotSection;
            }
        }
        if (! $module->exists) {
            return null;
        }

        return $module->section ?? $module->sections()->first();
    }

    /**
     * @param  Module|Question|\Illuminate\Support\Collection<int, Test>  $target
     */
    public function hasImmutableContent(Module|Question|\Illuminate\Support\Collection $target): bool
    {
        if ($target instanceof Question) {
            $target->loadMissing('modules.section.test', 'modules.sections.test');

            return $target->is_snapshot || $target->modules->contains(fn (Module $module): bool => $this->hasImmutableContent($module));
        }

        $tests = $target instanceof Module ? $this->attachedTestsForModule($target) : $target;

        return $tests->contains(fn (Test $test): bool => $test->hasImmutableContent());
    }

    /**
     * @param  Module|\Illuminate\Support\Collection<int, Test>  $target
     */
    public function hasArchivedTest(Module|\Illuminate\Support\Collection $target): bool
    {
        $tests = $target instanceof Module ? $this->attachedTestsForModule($target) : $target;

        return $tests->contains(fn (Test $test): bool => $test->status === 'archived');
    }

    /**
     * Build the canonical HTTP 409 capacity-confirmation payload.
     *
     * @param  list<array{module_id: ?int, label: string, current_count: int, projected_count: int, limit: int, excess: int}>  $warnings
     * @return array<string, mixed>
     */
    public function capacityConfirmationPayload(array $warnings, ?string $mode = null): array
    {
        return [
            'status' => 'confirmation_required',
            'requires_confirmation' => true,
            'message' => $this->formatCapacityWarningMessage($warnings, $mode),
            'capacity_warnings' => $warnings,
        ];
    }

    /**
     * Collect every unique Test attached to a module via legacy `section_id` or `section_modules`.
     *
     * @return \Illuminate\Support\Collection<int, Test>
     */
    public function attachedTestsForModule(Module $module): \Illuminate\Support\Collection
    {
        if ($module->section_id) {
            $module->loadMissing('section.test');
        }
        $module->loadMissing('sections.test');

        return $module->sections->map->test->filter()
            ->push($module->section?->test)
            ->filter()
            ->unique('id')
            ->values();
    }

    public function markModuleTestDirty(Module $module): void
    {
        foreach ($this->attachedTestsForModule($module) as $test) {
            $this->markDraftDirty($test);
        }
    }

    public function markQuestionTestsDirty(Question $question): void
    {
        $question->loadMissing('modules.section.test', 'modules.sections.test');
        foreach ($question->modules as $module) {
            $this->markModuleTestDirty($module);
        }
    }

    /**
     * Two-phase positive-offset shift avoids unique collisions on uq_module_position.
     */
    public function shiftModulePositions(int $moduleId, int $startPos, int $delta): void
    {
        if ($delta <= 0) {
            return;
        }

        DB::transaction(function () use ($moduleId, $startPos, $delta): void {
            $rows = DB::table('module_questions')
                ->where('module_id', $moduleId)
                ->orderBy('position')
                ->orderBy('id')
                ->get(['id', 'position']);

            $shiftRows = $rows->filter(fn ($row) => (int) $row->position >= $startPos)->values();
            if ($shiftRows->isEmpty()) {
                return;
            }

            $base = max(100000, ((int) $rows->max('position')) + $delta + 1000);
            foreach ($shiftRows as $idx => $row) {
                DB::table('module_questions')->where('id', $row->id)->update(['position' => $base + $idx]);
            }
            foreach ($shiftRows as $row) {
                DB::table('module_questions')->where('id', $row->id)->update(['position' => (int) $row->position + $delta]);
            }
        });
    }

    /**
     * Compact module question positions to 1..N, optionally applying an explicit question ID order.
     *
     * @param  array<int, int|string>|null  $orderedQuestionIds
     */
    public function resequenceModuleQuestions(int $moduleId, ?array $orderedQuestionIds = null): void
    {
        DB::transaction(function () use ($moduleId, $orderedQuestionIds): void {
            $rows = DB::table('module_questions')
                ->where('module_id', $moduleId)
                ->orderBy('position')
                ->orderBy('id')
                ->get(['id', 'question_id', 'position']);

            if ($rows->isEmpty()) {
                return;
            }

            $rowsByQuestionId = $rows->keyBy('question_id');
            $ordered = [];
            $seen = [];

            if ($orderedQuestionIds !== null) {
                foreach ($orderedQuestionIds as $qid) {
                    $qid = (int) $qid;
                    if ($rowsByQuestionId->has($qid) && ! isset($seen[$qid])) {
                        $ordered[] = $rowsByQuestionId->get($qid);
                        $seen[$qid] = true;
                    }
                }
            }

            foreach ($rows as $row) {
                if (! isset($seen[(int) $row->question_id])) {
                    $ordered[] = $row;
                }
            }

            if (array_map(fn ($r): int => (int) $r->position, $ordered) === range(1, count($ordered))) {
                return;
            }

            $base = max(100000, ((int) $rows->max('position')) + 1000);
            foreach ($ordered as $idx => $row) {
                DB::table('module_questions')->where('id', $row->id)->update(['position' => $base + $idx + 1]);
            }
            foreach ($ordered as $idx => $row) {
                DB::table('module_questions')->where('id', $row->id)->update(['position' => $idx + 1]);
            }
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
            $publishedTest->library_order = $family->library_order ?? $draft->library_order;
            $publishedTest->featured_order = $family->featured_order ?? $draft->featured_order;
            $publishedTest->is_featured = $family->version_counter > 0
                ? (bool) $family->is_featured
                : (bool) ($family->is_featured || $draft->is_featured);
            $publishedTest->library_category = $family->version_counter > 0
                ? $family->library_category
                : ($family->library_category ?? $draft->library_category);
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
                'library_order' => $publishedTest->library_order,
                'featured_order' => $publishedTest->featured_order,
                'is_featured' => (bool) $publishedTest->is_featured,
                'library_category' => $publishedTest->library_category,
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

        if ($test?->hasImmutableContent()) {
            throw ValidationException::withMessages(['section' => 'Published or commercial test content cannot be deleted.']);
        }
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
        $module = Module::with(['section.test', 'sections.test', 'questions'])->findOrFail($id);
        $attachedTests = $this->attachedTestsForModule($module);
        $testIds = $attachedTests->pluck('id')->all();

        if ($this->hasImmutableContent($attachedTests)) {
            throw ValidationException::withMessages(['module' => 'Published or commercial test content cannot be deleted.']);
        }
        if ($testIds !== [] && DB::table('user_tests')->whereIn('test_id', $testIds)->exists()) {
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

        foreach ($attachedTests as $attachedTest) {
            $attachedTest->refreshTotalDuration();
        }
    }

    /**
     * Compute why each test's test_type is locked from quick-editing in Test Library.
     *
     * @param  iterable<int, Test>  $tests
     * @return array<int, ?string>
     */
    public function libraryTypeLockReasons(iterable $tests): array
    {
        $testList = collect($tests)->values();
        if ($testList->isEmpty()) {
            return [];
        }

        $familyIds = $testList->pluck('test_family_id')->filter()->unique()->values();
        $familyTestMap = $familyIds->isNotEmpty()
            ? Test::withTrashed()
                ->whereIn('test_family_id', $familyIds)
                ->get(['id', 'test_family_id'])
                ->groupBy('test_family_id')
                ->map(fn ($group) => $group->pluck('id')->all())
                ->all()
            : [];

        $scopeByTestId = [];
        $allIds = [];
        foreach ($testList as $test) {
            $scopeIds = ($test->test_family_id && isset($familyTestMap[$test->test_family_id]))
                ? $familyTestMap[$test->test_family_id]
                : [$test->id];
            $scopeByTestId[$test->id] = $scopeIds;
            foreach ($scopeIds as $id) {
                $allIds[$id] = true;
            }
        }

        $idPool = array_keys($allIds);
        $usedByAttempts = array_flip(DB::table('user_tests')->whereIn('test_id', $idPool)->distinct()->pluck('test_id')->all());
        $usedByAssignments = array_flip(DB::table('assignments')->whereIn('test_id', $idPool)->distinct()->pluck('test_id')->all());
        $usedBySessions = array_flip(DB::table('exam_sessions')->whereIn('test_id', $idPool)->distinct()->pluck('test_id')->all());

        $reasons = [];
        foreach ($scopeByTestId as $testId => $scopeIds) {
            $reason = null;
            foreach ($scopeIds as $id) {
                if (isset($usedByAttempts[$id])) {
                    $reason = 'Locked because student attempts already exist.';
                    break;
                }
                if (isset($usedByAssignments[$id])) {
                    $reason = 'Locked because classroom assignments reference this test.';
                } elseif (isset($usedBySessions[$id]) && $reason === null) {
                    $reason = 'Locked because exam sessions reference this test.';
                }
            }
            $reasons[$testId] = $reason;
        }

        return $reasons;
    }

    public function libraryTypeLockReason(Test $test): ?string
    {
        return $this->libraryTypeLockReasons([$test])[$test->id] ?? null;
    }

    /**
     * Persist manual display order for active Test Library items.
     *
     * @param  array<int, int|string>  $orderedTestIds
     */
    public function reorderLibrary(array $orderedTestIds, string $scope = 'library'): void
    {
        $ids = collect($orderedTestIds)->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values();
        if ($ids->isEmpty()) {
            return;
        }

        $column = $scope === 'featured' ? 'featured_order' : 'library_order';

        DB::transaction(function () use ($ids, $column): void {
            $testsById = Test::whereIn('id', $ids)
                ->where('status', 'active')
                ->whereNull('superseded_at')
                ->where('title', '!=', 'Test Preview')
                ->get()
                ->keyBy('id');

            $familyIds = $testsById->pluck('test_family_id')->filter()->unique()->values();
            if ($familyIds->isNotEmpty()) {
                TestFamily::whereIn('id', $familyIds)->lockForUpdate()->get();
            }

            $seenFamilies = [];
            $position = 1;
            foreach ($ids as $id) {
                /** @var ?Test $test */
                $test = $testsById->get($id);
                if (! $test) {
                    continue;
                }

                if ($test->test_family_id) {
                    if (isset($seenFamilies[$test->test_family_id])) {
                        continue;
                    }
                    $seenFamilies[$test->test_family_id] = true;
                    TestFamily::where('id', $test->test_family_id)->update([$column => $position]);
                    Test::withTrashed()->where('test_family_id', $test->test_family_id)->update([$column => $position]);
                } else {
                    $test->forceFill([$column => $position])->save();
                }

                $position++;
            }
        });
    }

    /**
     * Bulk-update library grouping, visibility, featured status, or group ordering.
     *
     * @param  array<string, mixed>  $payload
     */
    public function bulkUpdateLibrary(array $payload): void
    {
        $action = (string) ($payload['action'] ?? '');

        DB::transaction(function () use ($action, $payload): void {
            if (in_array($action, ['set_category', 'set_featured', 'set_public'], true)) {
                $ids = collect((array) ($payload['test_ids'] ?? []))->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values();
                if ($ids->isEmpty()) {
                    return;
                }

                $tests = Test::whereIn('id', $ids)
                    ->where('status', 'active')
                    ->whereNull('superseded_at')
                    ->where('title', '!=', 'Test Preview')
                    ->get();

                $updates = match ($action) {
                    'set_category' => [
                        'library_category' => ($cat = trim((string) ($payload['library_category'] ?? ''))) !== '' ? $cat : null,
                    ],
                    'set_featured' => ($flag = (bool) ($payload['value'] ?? false))
                        ? ['is_featured' => true]
                        : ['is_featured' => false, 'featured_order' => null],
                    'set_public' => ['is_public' => (bool) ($payload['value'] ?? false)],
                };

                $familyUpdates = $action === 'set_public' ? [] : $updates;

                $familyIds = $tests->pluck('test_family_id')->filter()->unique()->values();
                if ($familyIds->isNotEmpty()) {
                    TestFamily::whereIn('id', $familyIds)->lockForUpdate()->get();
                    if ($familyUpdates !== []) {
                        TestFamily::whereIn('id', $familyIds)->update($familyUpdates);
                    }
                    Test::withTrashed()
                        ->whereIn('test_family_id', $familyIds)
                        ->where(function ($q) {
                            $q->whereNull('version_number')->orWhereNull('superseded_at');
                        })
                        ->update($updates);
                }

                $unfamiliedIds = $tests->whereNull('test_family_id')->pluck('id')->all();
                if ($unfamiliedIds !== []) {
                    Test::whereIn('id', $unfamiliedIds)->update($updates);
                }

                if ($action === 'set_category' && ! empty($payload['ordered_test_ids'])) {
                    $this->reorderLibrary((array) $payload['ordered_test_ids'], 'library');
                }

                return;
            }

            if ($action === 'rename_group' || $action === 'delete_group') {
                $from = trim((string) ($payload['from_category'] ?? ''));
                if ($from === '') {
                    throw ValidationException::withMessages(['from_category' => 'Source group name is required.']);
                }

                $to = $action === 'rename_group' ? trim((string) ($payload['to_category'] ?? '')) : null;
                if ($action === 'rename_group' && ($to === null || $to === '')) {
                    throw ValidationException::withMessages(['to_category' => 'Enter a new group name.']);
                }

                $familyIds = TestFamily::where('library_category', $from)->pluck('id');
                if ($familyIds->isNotEmpty()) {
                    TestFamily::whereIn('id', $familyIds)->update(['library_category' => $to]);
                    Test::withTrashed()->whereIn('test_family_id', $familyIds)->update(['library_category' => $to]);
                }
                Test::withTrashed()->whereNull('test_family_id')->where('library_category', $from)->update(['library_category' => $to]);

                return;
            }

            if ($action === 'reorder_groups') {
                $orderedCategories = collect((array) ($payload['ordered_categories'] ?? []))
                    ->map(fn ($name) => trim((string) $name))
                    ->filter(fn ($name) => $name !== '')
                    ->unique()
                    ->values()
                    ->all();

                $activeTests = Test::query()
                    ->leftJoin('test_families', 'test_families.id', '=', 'tests.test_family_id')
                    ->select('tests.*')
                    ->with('family')
                    ->where('tests.status', 'active')
                    ->whereNull('tests.superseded_at')
                    ->where('tests.title', '!=', 'Test Preview')
                    ->where(function ($q) {
                        $q->whereNull('tests.test_family_id')
                            ->orWhere(function ($fq) {
                                $fq->whereNotNull('tests.version_number')
                                    ->where('test_families.is_published', true)
                                    ->whereColumn('test_families.current_published_test_id', 'tests.id');
                            });
                    })
                    ->orderByRaw('CASE WHEN COALESCE(test_families.library_order, tests.library_order) IS NULL THEN 1 ELSE 0 END ASC')
                    ->orderByRaw('COALESCE(test_families.library_order, tests.library_order) ASC')
                    ->orderByDesc('tests.id')
                    ->get();

                $grouped = $activeTests->groupBy(fn (Test $t) => trim((string) ($t->libraryCategory() ?? '')));
                $remainingCategories = $grouped->keys()
                    ->filter(fn ($k) => $k !== '' && ! in_array($k, $orderedCategories, true))
                    ->values()
                    ->all();

                $orderedIds = [];
                foreach (array_merge($orderedCategories, $remainingCategories, ['']) as $catKey) {
                    foreach ($grouped->get($catKey, collect()) as $test) {
                        $orderedIds[] = $test->id;
                    }
                }

                $this->reorderLibrary($orderedIds, 'library');
            }
        });
    }

    /**
     * Update Test Library metadata and visibility directly on live tests without unpublishing.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function updateLibraryMetadata(Test $test, array $attributes): Test
    {
        if ($test->isPreview() || $test->status !== 'active' || $test->superseded_at !== null) {
            throw ValidationException::withMessages([
                'test' => 'Only active, current library tests can be updated here.',
            ]);
        }

        return DB::transaction(function () use ($test, $attributes): Test {
            $family = null;
            $liveTest = Test::lockForUpdate()->findOrFail($test->id);

            if ($liveTest->test_family_id) {
                $family = TestFamily::where('id', $liveTest->test_family_id)->lockForUpdate()->firstOrFail();
                if (! $family->is_published || ! $family->current_published_test_id) {
                    throw ValidationException::withMessages([
                        'test' => 'Only published tests can be managed in Test Library.',
                    ]);
                }
                if ((int) $family->current_published_test_id !== (int) $liveTest->id) {
                    $liveTest = Test::lockForUpdate()->findOrFail($family->current_published_test_id);
                }
            }

            $testUpdates = [];
            $familyUpdates = [];

            if (array_key_exists('title', $attributes)) {
                $title = trim((string) $attributes['title']);
                if ($title === '' || $title === 'Test Preview') {
                    throw ValidationException::withMessages([
                        'title' => 'Enter a valid test title.',
                    ]);
                }
                $testUpdates['title'] = $title;
            }

            if (array_key_exists('description', $attributes)) {
                $description = trim((string) ($attributes['description'] ?? ''));
                $testUpdates['description'] = $description !== '' ? $description : null;
            }

            if (array_key_exists('library_category', $attributes)) {
                $category = trim((string) ($attributes['library_category'] ?? ''));
                $normalizedCategory = $category !== '' ? $category : null;
                $testUpdates['library_category'] = $normalizedCategory;
                $familyUpdates['library_category'] = $normalizedCategory;
            }

            if (array_key_exists('is_featured', $attributes)) {
                $isFeatured = (bool) $attributes['is_featured'];
                $testUpdates['is_featured'] = $isFeatured;
                $familyUpdates['is_featured'] = $isFeatured;
                if (! $isFeatured) {
                    $testUpdates['featured_order'] = null;
                    $familyUpdates['featured_order'] = null;
                }
            }

            if (array_key_exists('is_public', $attributes)) {
                $testUpdates['is_public'] = (bool) $attributes['is_public'];
            }

            if (array_key_exists('test_type', $attributes) && (string) $attributes['test_type'] !== $liveTest->test_type) {
                $lockReason = $this->libraryTypeLockReason($liveTest);
                if ($lockReason !== null) {
                    throw ValidationException::withMessages([
                        'test_type' => $lockReason,
                    ]);
                }

                $newType = (string) $attributes['test_type'];
                $liveTest->test_type = $newType;
                try {
                    $this->structures->validateForPublication($liveTest);
                } catch (ValidationException $e) {
                    $message = collect($e->errors())->flatten()->first()
                        ?: 'Test structure is incompatible with the selected test type.';
                    throw ValidationException::withMessages(['test_type' => $message]);
                }
                $testUpdates['test_type'] = $newType;
            }

            if ($testUpdates !== []) {
                $liveTest->forceFill($testUpdates)->save();
            }

            if ($family) {
                if ($familyUpdates !== []) {
                    $family->update($familyUpdates);
                }
                if ($family->draft_test_id) {
                    $draft = Test::lockForUpdate()->find($family->draft_test_id);
                    if ($draft && $testUpdates !== []) {
                        $draft->forceFill($testUpdates)->save();
                    }
                }
            }

            return $liveTest->fresh(['family', 'sections.modules']) ?? $liveTest;
        });
    }

    /**
     * Build a capacity warning payload if projected question count exceeds a module's target.
     *
     * @return array{module_id: ?int, label: string, current_count: int, projected_count: int, limit: int, excess: int}|null
     */
    public function moduleCapacityWarning(Module $module, int $currentCount, int $projectedCount, ?int $limitOverride = null): ?array
    {
        return $this->buildCapacityWarning(
            $module->id,
            $this->resolveModuleSection($module)?->type,
            (int) $module->module_number,
            (string) $module->difficulty_level,
            $currentCount,
            $projectedCount,
            $limitOverride ?? (int) $module->total_questions
        );
    }

    /**
     * Build a capacity warning for a whole-test bucket whose draft module has not been created yet.
     *
     * @return array{module_id: ?int, label: string, current_count: int, projected_count: int, limit: int, excess: int}|null
     */
    public function descriptorCapacityWarning(string $sectionType, int $moduleNumber, string $difficultyLevel, int $projectedCount): ?array
    {
        return $this->buildCapacityWarning(
            null,
            $sectionType,
            $moduleNumber,
            $difficultyLevel,
            0,
            $projectedCount,
            $sectionType === Section::TYPE_RW ? Module::RW_QUESTIONS : Module::MATH_QUESTIONS
        );
    }

    /**
     * @return array{module_id: ?int, label: string, current_count: int, projected_count: int, limit: int, excess: int}|null
     */
    private function buildCapacityWarning(
        ?int $moduleId,
        ?string $sectionType,
        int $moduleNumber,
        string $difficultyLevel,
        int $currentCount,
        int $projectedCount,
        int $limit
    ): ?array {
        if ($limit < 1 || $projectedCount <= $limit) {
            return null;
        }

        $sectionLabel = match ($sectionType) {
            Section::TYPE_RW => 'R&W',
            Section::TYPE_MATH => 'Math',
            default => 'Module',
        };
        $diff = ucfirst($difficultyLevel !== '' ? $difficultyLevel : Module::DIFFICULTY_STANDARD);

        return [
            'module_id' => $moduleId,
            'label' => "{$sectionLabel} - Mod {$moduleNumber} ({$diff})",
            'current_count' => $currentCount,
            'projected_count' => $projectedCount,
            'limit' => $limit,
            'excess' => $projectedCount - $limit,
        ];
    }

    /**
     * Format capacity warnings for confirmation dialogs and API error messages.
     *
     * @param  list<array{module_id: ?int, label: string, current_count: int, projected_count: int, limit: int, excess: int}>  $warnings
     */
    public function formatCapacityWarningMessage(array $warnings, ?string $mode = null): string
    {
        $lines = array_map(
            fn (array $w): string => "{$w['label']}: {$w['current_count']} → {$w['projected_count']} / {$w['limit']} (+{$w['excess']} over)",
            $warnings
        );

        if ($mode === 'insert') {
            $lines[] = 'Tip: Cancel and switch Import Mode to Upsert or Replace if you meant to update existing questions.';
        }

        $lines[] = 'Proceed anyway?';

        return implode("\n", $lines);
    }
}
