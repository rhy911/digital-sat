<?php

namespace App\Services;

use App\Models\CommerceOffer;
use App\Models\Module;
use App\Models\Question;
use App\Models\Section;
use App\Models\Test;
use App\Support\SatTaxonomy;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class TestStructureService
{
    public const FLOW_ADAPTIVE = 'adaptive';

    public const FLOW_LINEAR = 'linear';

    public const FLOW_SINGLE = 'single';

    /**
     * @var array{kind: 'question'|'module', question_id?: ?int, is_snapshot: bool, draft_already_ready?: bool, focus?: ?string, module_id?: ?int}|null
     */
    private ?array $lastFailureContext = null;

    /**
     * @return array{kind: 'question'|'module', question_id?: ?int, is_snapshot: bool, draft_already_ready?: bool, focus?: ?string, module_id?: ?int}|null
     */
    public function lastFailureContext(): ?array
    {
        return $this->lastFailureContext;
    }

    /**
     * @return array{sections: \Illuminate\Database\Eloquent\Collection<int, Section>, flows: Collection<int, string>}
     */
    public function validate(Test $test, bool $requireQuestions = true): array
    {
        $this->lastFailureContext = null;
        // loadMissing (not load): callers on the module-submit hot path already eager-load
        // this shape, so this only queries when it's genuinely missing.
        $test->loadMissing('sections.modules.questions');
        $sections = $test->sections->sortBy('order')->values();

        if ($sections->isEmpty()) {
            $this->fail('Test must contain at least one section.');
        }

        $flows = $sections->mapWithKeys(fn (Section $section) => [
            $section->id => $this->classifySection($section, $test->test_type),
        ]);

        match ($test->test_type) {
            'full_length' => $this->validateFullLength($sections, $flows),
            'adaptive_full_length' => $this->validateAdaptiveFullLength($sections, $flows),
            'short_test' => $this->validateShortTest($sections, $flows),
            'module_only' => $this->validateModuleOnly($sections),
            'section_only' => $this->validateSectionOnly($sections),
            default => $this->validateCustom($sections, $flows),
        };

        if ($requireQuestions) {
            foreach ($sections as $section) {
                foreach ($section->modules as $module) {
                    if ($module->questions->isEmpty()) {
                        $this->failModule($test, $section, $module, "{$section->name}, Module {$module->module_number} must contain at least one question.");
                    }
                }
            }
        }

        return ['sections' => $sections, 'flows' => $flows];
    }

    /**
     * @return array{sections: \Illuminate\Database\Eloquent\Collection<int, Section>, flows: Collection<int, string>}
     */
    public function validateForPublication(Test $test): array
    {
        $shape = $this->validate($test);

        // Run readiness checks on all questions across all test types
        foreach ($shape['sections'] as $section) {
            foreach ($section->modules as $module) {
                $module->loadMissing(['questions.answerChoices', 'questions.sprCorrectAnswers', 'questions.passage']);
                foreach ($module->questions as $question) {
                    $this->validateQuestionReadiness($question, $section, $module, $test);
                }
            }
        }

        if (! in_array($test->test_type, [Test::TYPE_FULL, Test::TYPE_ADAPTIVE_FULL], true)) {
            return $shape;
        }

        foreach ($shape['sections'] as $section) {
            $expectedCount = $section->type === Section::TYPE_RW ? Module::RW_QUESTIONS : Module::MATH_QUESTIONS;
            $expectedDuration = $section->type === Section::TYPE_RW ? Module::RW_DURATION : Module::MATH_DURATION;
            foreach ($section->modules as $module) {
                if ($module->questions->count() !== $expectedCount || (int) $module->total_questions !== $expectedCount) {
                    $this->failModule($test, $section, $module, "{$section->name}, Module {$module->module_number} requires exactly {$expectedCount} presented questions.");
                }
                if ((int) $module->duration_minutes !== $expectedDuration) {
                    $this->failModule($test, $section, $module, "{$section->name}, Module {$module->module_number} requires {$expectedDuration} minutes.");
                }
            }

            if ($test->test_type === Test::TYPE_ADAPTIVE_FULL) {
                $this->validateAdaptiveMeasurement($section, $test);
            }
        }

        return $shape;
    }

    public function validateForCommerce(Test $test): void
    {
        $shape = $this->validateForPublication($test);
        foreach ($shape['sections'] as $section) {
            foreach ($section->modules as $module) {
                $module->loadMissing('questions.explanation');
                foreach ($module->questions as $question) {
                    if (trim(strip_tags((string) $question->explanation?->explanation)) !== '') {
                        continue;
                    }

                    $resolved = $this->resolveEditableQuestion($question);
                    if ($resolved['is_snapshot'] && $resolved['editable'] && trim(strip_tags((string) $resolved['question']?->explanation?->explanation)) !== '') {
                        $location = $this->questionLocation($section, $module, $question);
                        $locSuffix = $location !== '' ? " ({$location})" : '';
                        $this->fail(
                            "Published version of Question #{$resolved['id']}{$locSuffix} is missing an explanation. The draft already has one — republish the test in Test Builder.",
                            [
                                'kind' => 'question',
                                'question_id' => $resolved['id'],
                                'is_snapshot' => true,
                                'draft_already_ready' => true,
                                'focus' => 'explanation',
                            ]
                        );
                    }

                    $this->failQuestion($question, $section, $module, 'explanation', 'needs an explanation before it can be offered for practice.');
                }
            }
        }
    }

    public function validateQuestionReadiness(Question $question, Section $section, ?Module $module = null, ?Test $test = null): void
    {
        if (empty(trim(strip_tags((string) $question->stem)))) {
            $this->failQuestion($question, $section, $module, 'stem', 'must have a non-empty stem.');
        }

        if (! $question->is_complete) {
            $this->failQuestion($question, $section, $module, 'meta', 'is marked as incomplete.');
        }

        if ($question->section_type !== $section->type) {
            $this->failQuestion($question, $section, $module, 'meta', "subject ({$question->section_type}) does not match section subject ({$section->type}).");
        }

        if (! SatTaxonomy::isValidDomain($question->skill_domain)) {
            $this->failQuestion($question, $section, $module, 'meta', "has an invalid skill domain '{$question->skill_domain}'.");
        }

        if (! empty($question->skill_subdomain) && ! SatTaxonomy::isValidSubdomain($question->skill_domain, $question->skill_subdomain)) {
            $this->failQuestion($question, $section, $module, 'meta', "has an invalid skill subdomain '{$question->skill_subdomain}'.");
        }

        if ($section->type === Section::TYPE_RW) {
            if (! $question->passage || empty(trim(strip_tags((string) $question->passage->content)))) {
                $this->failQuestion($question, $section, $module, 'passage', 'is a Reading & Writing question and must include a passage with content.');
            }
        }

        if ($question->question_type === Question::TYPE_SPR) {
            if ($section->type !== Section::TYPE_MATH) {
                $this->failQuestion($question, $section, $module, 'meta', 'is a Student Produced Response question, which is only allowed in Math.');
            }
            $answers = $question->sprCorrectAnswers;
            if ($answers->isEmpty() || $answers->every(fn ($a) => trim((string) $a->answer) === '')) {
                $this->failQuestion($question, $section, $module, 'spr', 'is a Student Produced Response question and requires at least one accepted answer.');
            }
        } elseif ($question->question_type === Question::TYPE_MCQ) {
            $inspection = self::inspectMcqChoices($question->answerChoices);
            if ($inspection['count'] !== 4) {
                $this->failQuestion($question, $section, $module, 'choices', 'requires exactly 4 answer choices (A, B, C, D).');
            }
            if (! $inspection['is_valid_abcd']) {
                $this->failQuestion($question, $section, $module, 'choices', 'must have four distinct answer choices (A, B, C, D).');
            }
            if ($inspection['has_empty_content']) {
                $this->failQuestion($question, $section, $module, 'choices', 'has empty answer choice content.');
            }
            $correctCount = count($inspection['correct_labels']);
            if ($correctCount !== 1) {
                $this->failQuestion($question, $section, $module, 'choices', "must have exactly one correct answer choice, found {$correctCount}.");
            }
        }
    }

    /**
     * Inspect and normalize multiple-choice options across request, import, and test structure checks.
     *
     * @param  iterable<mixed>  $choices
     * @return array{
     *     count: int,
     *     labels: list<string>,
     *     has_empty_content: bool,
     *     correct_labels: list<string>,
     *     is_valid_abcd: bool
     * }
     */
    public static function inspectMcqChoices(iterable $choices): array
    {
        $count = 0;
        $labels = [];
        $hasEmptyContent = false;
        $correctLabels = [];

        foreach ($choices as $choice) {
            $count++;
            if (is_array($choice)) {
                $rawLabel = (string) ($choice['label'] ?? '');
                $rawContent = (string) ($choice['content'] ?? '');
                $isCorrect = ! empty($choice['is_correct']);
            } elseif (is_object($choice)) {
                $rawLabel = (string) ($choice->label ?? '');
                $rawContent = (string) ($choice->content ?? '');
                $isCorrect = ! empty($choice->is_correct);
            } else {
                continue;
            }

            $label = strtoupper(trim($rawLabel));
            $content = trim(strip_tags($rawContent, '<img><svg><math><picture><audio><video>'));

            if ($content === '') {
                $hasEmptyContent = true;
            }
            if ($label !== '') {
                $labels[] = $label;
                if ($isCorrect) {
                    $correctLabels[] = $label;
                }
            }
        }

        sort($labels);
        $isValidAbcd = $count === 4 && $labels === ['A', 'B', 'C', 'D'];

        return [
            'count' => $count,
            'labels' => $labels,
            'has_empty_content' => $hasEmptyContent,
            'correct_labels' => $correctLabels,
            'is_valid_abcd' => $isValidAbcd,
        ];
    }

    /**
     * Shared validator for public trial experiences:
     * - RW: active/public module_only with 1 RW module (27 questions, 32 minutes)
     * - Math: active/public module_only with 1 Math module (22 questions, 35 minutes)
     * - Full: active/public adaptive_full_length passing publication checks (98 questions, 134 minutes) + configured break
     *
     * @return array{sections: \Illuminate\Database\Eloquent\Collection<int, Section>, flows: Collection<int, string>}
     */
    public function validatePublicTrial(Test $test, ?string $key = null): array
    {
        if (config('commerce.enabled')) {
            $offer = CommerceOffer::forTest($test);
            if (! $offer?->isFreeLive() || (int) $offer->liveTest()?->id !== (int) $test->id) {
                $this->fail('This test is not currently available for free practice.');
            }

            return $this->validate($test);
        }
        if ($test->status !== 'active' || ! $test->is_public) {
            $this->fail('Public trial tests must be active and public.');
        }

        $test->loadMissing('sections.modules.questions');
        $resolvedKey = $key;
        if (! $resolvedKey) {
            if ($test->test_type === Test::TYPE_ADAPTIVE_FULL) {
                $resolvedKey = 'full';
            } elseif ($test->test_type === Test::TYPE_MODULE_ONLY) {
                $firstSection = $test->sections->first();
                $resolvedKey = $firstSection?->type === Section::TYPE_RW ? 'reading_writing' : ($firstSection?->type === Section::TYPE_MATH ? 'math' : null);
            }
        }

        if (! in_array($resolvedKey, ['reading_writing', 'math', 'full'], true)) {
            $this->fail('Unsupported or invalid public trial test configuration.');
        }

        if ($resolvedKey === 'full') {
            if ($test->test_type !== Test::TYPE_ADAPTIVE_FULL) {
                $this->fail('Full practice trial requires an adaptive full-length test.');
            }
            $shape = $this->validateForPublication($test);
            if ((int) $test->break_duration_minutes <= 0) {
                $this->fail('Full practice trial requires a configured break duration.');
            }

            return $shape;
        }

        if ($test->test_type !== Test::TYPE_MODULE_ONLY) {
            $this->fail('Module practice trial requires a module-only test.');
        }

        $shape = $this->validate($test);
        $sections = $shape['sections'];
        if ($sections->count() !== 1) {
            $this->fail('Module trial tests require exactly one section.');
        }

        $section = $sections->first();
        $expectedSectionType = $resolvedKey === 'reading_writing' ? Section::TYPE_RW : Section::TYPE_MATH;
        if ($section->type !== $expectedSectionType) {
            $this->fail("Section type mismatch for public trial: expected {$expectedSectionType}.");
        }

        if ($section->modules->count() !== 1) {
            $this->fail('Module trial tests require exactly one module.');
        }

        $module = $section->modules->first();
        $expectedCount = $resolvedKey === 'reading_writing' ? Module::RW_QUESTIONS : Module::MATH_QUESTIONS;
        $expectedDuration = $resolvedKey === 'reading_writing' ? Module::RW_DURATION : Module::MATH_DURATION;

        if ($module->questions->count() !== $expectedCount || (int) $module->total_questions !== $expectedCount) {
            $this->fail("Module trial requires exactly {$expectedCount} questions (found {$module->questions->count()}).");
        }

        if ((int) $module->duration_minutes !== $expectedDuration) {
            $this->fail("Module trial requires {$expectedDuration} minutes duration (configured {$module->duration_minutes}).");
        }

        return $shape;
    }

    /**
     * @param  array<string, mixed>  $blueprint
     */
    public function validateBlueprint(array $blueprint): void
    {
        $rows = collect((array) ($blueprint['modules'] ?? []))->map(fn (array $row, int $index) => (object) [
            'section_type' => $row['section_type'],
            'module_number' => (int) $row['module_number'],
            'difficulty_level' => $row['difficulty_level'],
            'order' => $index + 1,
        ]);

        if ($rows->isEmpty()) {
            $this->fail('At least one module is required.');
        }

        $groups = $rows->groupBy('section_type');
        $type = $blueprint['test_type'] ?? 'custom_test';

        if ($type === 'module_only') {
            if ($rows->count() !== 1) {
                $this->fail('Module-only tests require exactly one module.');
            }

            return;
        }

        if ($type === 'short_test') {
            if ($groups->keys()->sort()->values()->all() !== collect([Section::TYPE_MATH, Section::TYPE_RW])->sort()->values()->all()
                || $groups->contains(fn ($modules) => $modules->count() !== 1 || $modules->first()->difficulty_level !== Module::DIFFICULTY_STANDARD)) {
                $this->fail('Short tests require one standard Reading & Writing module and one standard Math module.');
            }

            return;
        }

        if ($type === 'full_length') {
            if ($groups->count() !== 2 || $groups->contains(fn ($modules) => ! $this->isNormalFullRows($modules))) {
                $this->fail('Normal full tests require one fixed Module 1 and Module 2 in both sections.');
            }

            return;
        }

        if ($type === 'adaptive_full_length') {
            if ($groups->count() !== 2 || $groups->contains(fn ($modules) => ! $this->isStrictAdaptiveRows($modules))) {
                $this->fail('Adaptive full tests require standard Module 1 plus easy and hard Module 2 branches in both sections.');
            }

            return;
        }

        if ($type === 'section_only') {
            if ($groups->count() !== 1 || ! ($this->isAdaptiveRows($rows) || $this->isLinearRows($rows))) {
                $this->fail('Section-only tests require one adaptive section or one linear sequence of standard modules.');
            }

            return;
        }

        if ($type === 'custom_test' && ($groups->count() > 2 || $groups->contains(fn ($modules) => ! $this->isLinearRows($modules)))) {
            $this->fail('Custom tests require contiguous standard modules in each section.');
        }
    }

    public function classifySection(Section $section, string $testType): string
    {
        $modules = $section->modules->sortBy([['module_number', 'asc'], ['order', 'asc']])->values();
        if ($testType === 'module_only' && $modules->count() === 1) {
            return self::FLOW_SINGLE;
        }
        if ($testType === 'full_length' && $this->isNormalFullRows($modules)) {
            return self::FLOW_LINEAR;
        }
        if ($testType === 'adaptive_full_length' && $this->isStrictAdaptiveRows($modules)) {
            return self::FLOW_ADAPTIVE;
        }
        if (in_array($testType, ['full_length', 'adaptive_full_length'], true)) {
            $this->fail("{$section->name} does not match the selected full-test type.");
        }
        if ($this->isAdaptiveRows($modules)) {
            return self::FLOW_ADAPTIVE;
        }
        if ($this->isLinearRows($modules)) {
            return self::FLOW_LINEAR;
        }

        $this->fail("{$section->name} has an unsupported or ambiguous module structure.");
    }

    /**
     * @return Collection<int, Module>
     */
    public function orderedModules(Section $section): Collection
    {
        return $section->modules->sortBy([['module_number', 'asc'], ['order', 'asc'], ['id', 'asc']])->values();
    }

    /**
     * @param  Collection<int, Section>  $sections
     * @param  Collection<int, string>  $flows
     */
    private function validateFullLength(Collection $sections, Collection $flows): void
    {
        $types = $sections->pluck('type')->sort()->values()->all();
        $expected = collect([Section::TYPE_RW, Section::TYPE_MATH])->sort()->values()->all();
        if ($types !== $expected || $sections->count() !== 2 || $flows->contains(fn ($flow) => $flow !== self::FLOW_LINEAR)) {
            $this->fail('Normal full tests require fixed Reading & Writing and Math sections.');
        }
    }

    /**
     * @param  Collection<int, Section>  $sections
     * @param  Collection<int, string>  $flows
     */
    private function validateAdaptiveFullLength(Collection $sections, Collection $flows): void
    {
        $types = $sections->pluck('type')->sort()->values()->all();
        $expected = collect([Section::TYPE_RW, Section::TYPE_MATH])->sort()->values()->all();
        if ($types !== $expected || $sections->count() !== 2 || $flows->contains(fn ($flow) => $flow !== self::FLOW_ADAPTIVE)) {
            $this->fail('Adaptive full tests require complete adaptive Reading & Writing and Math sections. Convert this draft to Normal Full if only one Module 2 is available.');
        }
    }

    /**
     * @param  Collection<int, Section>  $sections
     * @param  Collection<int, string>  $flows
     */
    private function validateShortTest(Collection $sections, Collection $flows): void
    {
        $types = $sections->pluck('type')->sort()->values()->all();
        $expected = collect([Section::TYPE_RW, Section::TYPE_MATH])->sort()->values()->all();
        if ($types !== $expected || $sections->count() !== 2 || $flows->contains(fn ($flow) => $flow !== self::FLOW_LINEAR)
            || $sections->contains(fn ($section) => $section->modules->count() !== 1)) {
            $this->fail('Short tests require one standard module in each section.');
        }
    }

    /**
     * @param  Collection<int, Section>  $sections
     */
    private function validateModuleOnly(Collection $sections): void
    {
        if ($sections->count() !== 1 || $sections->first()->modules->count() !== 1) {
            $this->fail('Module-only tests require exactly one section and one module.');
        }
    }

    /**
     * @param  Collection<int, Section>  $sections
     */
    private function validateSectionOnly(Collection $sections): void
    {
        if ($sections->count() !== 1) {
            $this->fail('Section-only tests require exactly one section.');
        }
    }

    /**
     * @param  Collection<int, Section>  $sections
     * @param  Collection<int, string>  $flows
     */
    private function validateCustom(Collection $sections, Collection $flows): void
    {
        if ($sections->count() > 2 || $flows->contains(fn ($flow) => $flow !== self::FLOW_LINEAR)) {
            $this->fail('Custom tests support one or two linear sections.');
        }
    }

    /**
     * @param  Collection<int, mixed>  $modules
     */
    private function isAdaptiveRows(Collection $modules): bool
    {
        if ($modules->count() < 2 || $modules->count() > 3) {
            return false;
        }
        $m1 = $modules->where('module_number', 1)->where('difficulty_level', Module::DIFFICULTY_STANDARD);
        $easy = $modules->where('module_number', 2)->where('difficulty_level', Module::DIFFICULTY_EASY);
        $hard = $modules->where('module_number', 2)->where('difficulty_level', Module::DIFFICULTY_HARD);

        return $m1->count() === 1
            && $easy->count() <= 1
            && $hard->count() <= 1
            && ($easy->count() + $hard->count()) >= 1
            && $modules->count() === 1 + $easy->count() + $hard->count();
    }

    /**
     * @param  Collection<int, mixed>  $modules
     */
    private function isStrictAdaptiveRows(Collection $modules): bool
    {
        return $modules->count() === 3
            && $modules->where('module_number', 1)->where('difficulty_level', Module::DIFFICULTY_STANDARD)->count() === 1
            && $modules->where('module_number', 2)->where('difficulty_level', Module::DIFFICULTY_EASY)->count() === 1
            && $modules->where('module_number', 2)->where('difficulty_level', Module::DIFFICULTY_HARD)->count() === 1;
    }

    /**
     * @param  Collection<int, mixed>  $modules
     */
    private function isNormalFullRows(Collection $modules): bool
    {
        return $modules->count() === 2
            && $modules->where('module_number', 1)->where('difficulty_level', Module::DIFFICULTY_STANDARD)->count() === 1
            && $modules->where('module_number', 2)->count() === 1;
    }

    private function validateAdaptiveMeasurement(Section $section, Test $test): void
    {
        foreach ($section->modules as $module) {
            if ($module->questions->where('is_pretest', true)->count() !== Module::PRETEST_QUESTIONS_PER_MODULE) {
                $this->failModule($test, $section, $module, "{$section->name}, Module {$module->module_number} requires exactly ".Module::PRETEST_QUESTIONS_PER_MODULE.' pretest questions for Adaptive Full.');
            }
            foreach ($module->questions->where('is_pretest', false) as $question) {
                if ((float) $question->irt_a <= 0.0 || (float) $question->irt_a > 4.0
                    || (float) $question->irt_b < -6.0 || (float) $question->irt_b > 6.0
                    || (float) $question->irt_c < 0.0 || (float) $question->irt_c >= 1.0) {
                    $this->failQuestion($question, $section, $module, 'irt', 'has invalid IRT parameters for Adaptive Full.');
                }
            }
        }
    }

    /**
     * @param  Collection<int, mixed>  $modules
     */
    private function isLinearRows(Collection $modules): bool
    {
        if ($modules->isEmpty() || $modules->contains(fn ($module) => $module->difficulty_level !== Module::DIFFICULTY_STANDARD)) {
            return false;
        }
        $numbers = $modules->pluck('module_number')->map(fn ($number) => (int) $number)->sort()->values();

        return $numbers->all() === range(1, $modules->count());
    }

    /**
     * @return array{id: int, editable: bool, is_snapshot: bool, question: ?Question}
     */
    private function resolveEditableQuestion(Question $question): array
    {
        if (! $question->is_snapshot) {
            return [
                'id' => (int) $question->id,
                'editable' => true,
                'is_snapshot' => false,
                'question' => $question,
            ];
        }

        if ($question->exists && $question->canonical_question_id) {
            $canonical = Question::with('explanation')
                ->whereKey($question->canonical_question_id)
                ->where('is_snapshot', false)
                ->first();
            if ($canonical !== null) {
                return [
                    'id' => (int) $canonical->id,
                    'editable' => true,
                    'is_snapshot' => true,
                    'question' => $canonical,
                ];
            }
        }

        return [
            'id' => (int) $question->id,
            'editable' => false,
            'is_snapshot' => true,
            'question' => null,
        ];
    }

    private function findDraftModule(?Test $test, ?Section $section, ?Module $module): ?Module
    {
        if (! $test || ! $section || ! $module || ! $test->exists) {
            return null;
        }
        if ($test->version_number === null) {
            return $module;
        }

        $draft = $test->family?->draftTest;
        if (! $draft || $draft->trashed()) {
            return null;
        }

        $draftSection = $draft->sections()->where('type', $section->type)->first();
        if (! $draftSection) {
            return null;
        }

        return $draftSection->modules()
            ->where('module_number', $module->module_number)
            ->where('difficulty_level', $module->difficulty_level)
            ->first();
    }

    private function questionLocation(?Section $section, ?Module $module, Question $question): string
    {
        $parts = [];
        if ($section !== null) {
            $parts[] = $section->type === Section::TYPE_RW ? 'Reading & Writing' : ($section->type === Section::TYPE_MATH ? 'Math' : $section->name);
        }
        if ($module !== null) {
            $modLabel = "Module {$module->module_number}";
            if ($module->difficulty_level !== Module::DIFFICULTY_STANDARD) {
                $modLabel .= ' ('.ucfirst($module->difficulty_level).')';
            }
            $parts[] = $modLabel;
        }
        $position = $question->pivot?->position;
        if ($position !== null) {
            $parts[] = "Q{$position}";
        }

        return implode(' · ', $parts);
    }

    private function failQuestion(Question $question, ?Section $section, ?Module $module, ?string $focus, string $reason): never
    {
        $resolved = $this->resolveEditableQuestion($question);
        $location = $this->questionLocation($section, $module, $question);
        $locSuffix = $location !== '' ? " ({$location})" : '';
        $label = ($resolved['editable'] ? "Question #{$resolved['id']}" : "Published snapshot question #{$question->id}").$locSuffix;
        $message = "{$label} {$reason}";
        if ($resolved['is_snapshot']) {
            $message .= ' Update it in Test Builder and republish the test.';
        }

        $this->fail($message, [
            'kind' => 'question',
            'question_id' => $resolved['editable'] ? $resolved['id'] : null,
            'is_snapshot' => $resolved['is_snapshot'],
            'focus' => $focus,
        ]);
    }

    private function failModule(Test $test, Section $section, Module $module, string $message): never
    {
        $draftModule = $this->findDraftModule($test, $section, $module);
        $this->fail($message, [
            'kind' => 'module',
            'module_id' => $draftModule?->id,
            'is_snapshot' => $test->version_number !== null,
        ]);
    }

    /**
     * @param  array{kind: 'question'|'module', question_id?: ?int, is_snapshot: bool, draft_already_ready?: bool, focus?: ?string, module_id?: ?int}|null  $context
     */
    private function fail(string $message, ?array $context = null): never
    {
        $this->lastFailureContext = $context;

        throw ValidationException::withMessages(['test_structure' => $message]);
    }
}
