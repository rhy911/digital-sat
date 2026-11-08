<?php

namespace Tests\Unit;

use App\Models\AnswerChoice;
use App\Models\Module;
use App\Models\Passage;
use App\Models\Question;
use App\Models\Section;
use App\Models\SprCorrectAnswer;
use App\Models\Test as TestModel;
use App\Services\TestStructureService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TestStructureServiceTest extends TestCase
{
    private TestStructureService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new TestStructureService;
    }

    public function test_validate_blueprint_validates_module_only(): void
    {
        // 1 module succeeds
        $this->service->validateBlueprint([
            'test_type' => 'module_only',
            'modules' => [
                ['section_type' => Section::TYPE_RW, 'module_number' => 1, 'difficulty_level' => Module::DIFFICULTY_STANDARD],
            ],
        ]);

        // 2 modules fails
        $this->expectException(ValidationException::class);
        $this->service->validateBlueprint([
            'test_type' => 'module_only',
            'modules' => [
                ['section_type' => Section::TYPE_RW, 'module_number' => 1, 'difficulty_level' => Module::DIFFICULTY_STANDARD],
                ['section_type' => Section::TYPE_RW, 'module_number' => 2, 'difficulty_level' => Module::DIFFICULTY_STANDARD],
            ],
        ]);
    }

    public function test_validate_blueprint_validates_short_test(): void
    {
        // Valid short test
        $this->service->validateBlueprint([
            'test_type' => 'short_test',
            'modules' => [
                ['section_type' => Section::TYPE_RW, 'module_number' => 1, 'difficulty_level' => Module::DIFFICULTY_STANDARD],
                ['section_type' => Section::TYPE_MATH, 'module_number' => 1, 'difficulty_level' => Module::DIFFICULTY_STANDARD],
            ],
        ]);

        // Missing Math section
        $this->expectException(ValidationException::class);
        $this->service->validateBlueprint([
            'test_type' => 'short_test',
            'modules' => [
                ['section_type' => Section::TYPE_RW, 'module_number' => 1, 'difficulty_level' => Module::DIFFICULTY_STANDARD],
                ['section_type' => Section::TYPE_RW, 'module_number' => 2, 'difficulty_level' => Module::DIFFICULTY_STANDARD],
            ],
        ]);
    }

    public function test_validate_blueprint_validates_adaptive_full_length(): void
    {
        $validAdaptive = [
            'test_type' => 'adaptive_full_length',
            'modules' => [
                ['section_type' => Section::TYPE_RW, 'module_number' => 1, 'difficulty_level' => Module::DIFFICULTY_STANDARD],
                ['section_type' => Section::TYPE_RW, 'module_number' => 2, 'difficulty_level' => Module::DIFFICULTY_EASY],
                ['section_type' => Section::TYPE_RW, 'module_number' => 2, 'difficulty_level' => Module::DIFFICULTY_HARD],
                ['section_type' => Section::TYPE_MATH, 'module_number' => 1, 'difficulty_level' => Module::DIFFICULTY_STANDARD],
                ['section_type' => Section::TYPE_MATH, 'module_number' => 2, 'difficulty_level' => Module::DIFFICULTY_EASY],
                ['section_type' => Section::TYPE_MATH, 'module_number' => 2, 'difficulty_level' => Module::DIFFICULTY_HARD],
            ],
        ];

        $this->service->validateBlueprint($validAdaptive);
        $this->addToAssertionCount(1);
    }

    public function test_validate_blueprint_throws_on_empty_modules(): void
    {
        $this->expectException(ValidationException::class);
        $this->service->validateBlueprint(['test_type' => 'custom_test', 'modules' => []]);
    }

    public function test_classify_section_identifies_flows(): void
    {
        $section = new Section(['name' => 'Reading and Writing', 'type' => Section::TYPE_RW]);

        // Module only -> FLOW_SINGLE
        $m1 = new Module(['module_number' => 1, 'difficulty_level' => Module::DIFFICULTY_STANDARD, 'order' => 1]);
        $section->setRelation('modules', collect([$m1]));
        $this->assertSame(TestStructureService::FLOW_SINGLE, $this->service->classifySection($section, 'module_only'));

        // Normal full length -> FLOW_LINEAR
        $m2 = new Module(['module_number' => 2, 'difficulty_level' => Module::DIFFICULTY_STANDARD, 'order' => 2]);
        $section->setRelation('modules', collect([$m1, $m2]));
        $this->assertSame(TestStructureService::FLOW_LINEAR, $this->service->classifySection($section, 'full_length'));

        // Strict adaptive -> FLOW_ADAPTIVE
        $m2Easy = new Module(['module_number' => 2, 'difficulty_level' => Module::DIFFICULTY_EASY, 'order' => 2]);
        $m2Hard = new Module(['module_number' => 2, 'difficulty_level' => Module::DIFFICULTY_HARD, 'order' => 3]);
        $section->setRelation('modules', collect([$m1, $m2Easy, $m2Hard]));
        $this->assertSame(TestStructureService::FLOW_ADAPTIVE, $this->service->classifySection($section, 'adaptive_full_length'));
    }

    public function test_validate_question_readiness_validates_mcq_and_passage(): void
    {
        $section = new Section(['name' => 'RW', 'type' => Section::TYPE_RW]);
        $question = new Question([
            'stem' => 'Valid stem',
            'is_complete' => true,
            'section_type' => Section::TYPE_RW,
            'skill_domain' => 'craft_and_structure',
            'skill_subdomain' => 'words_in_context',
            'question_type' => Question::TYPE_MCQ,
        ]);
        $passage = new Passage(['content' => 'Sample Passage']);
        $question->setRelation('passage', $passage);

        $choices = collect([
            new AnswerChoice(['choice_letter' => 'A', 'content' => 'Option A', 'is_correct' => true]),
            new AnswerChoice(['choice_letter' => 'B', 'content' => 'Option B', 'is_correct' => false]),
            new AnswerChoice(['choice_letter' => 'C', 'content' => 'Option C', 'is_correct' => false]),
            new AnswerChoice(['choice_letter' => 'D', 'content' => 'Option D', 'is_correct' => false]),
        ]);
        $question->setRelation('answerChoices', $choices);

        $this->service->validateQuestionReadiness($question, $section);
        $this->addToAssertionCount(1);
    }

    public function test_validate_question_readiness_fails_without_passage_for_rw(): void
    {
        $section = new Section(['name' => 'RW', 'type' => Section::TYPE_RW]);
        $question = new Question([
            'stem' => 'Stem without passage',
            'is_complete' => true,
            'section_type' => Section::TYPE_RW,
            'skill_domain' => 'craft_and_structure',
            'question_type' => Question::TYPE_MCQ,
        ]);
        $question->setRelation('passage', null);

        $this->expectException(ValidationException::class);
        $this->service->validateQuestionReadiness($question, $section);
    }

    public function test_validate_question_readiness_validates_math_spr(): void
    {
        $section = new Section(['name' => 'Math', 'type' => Section::TYPE_MATH]);
        $question = new Question([
            'stem' => 'What is 2 + 2?',
            'is_complete' => true,
            'section_type' => Section::TYPE_MATH,
            'skill_domain' => 'algebra',
            'question_type' => Question::TYPE_SPR,
        ]);
        $sprAnswers = collect([
            new SprCorrectAnswer(['answer' => '4']),
        ]);
        $question->setRelation('sprCorrectAnswers', $sprAnswers);

        $this->service->validateQuestionReadiness($question, $section);
        $this->addToAssertionCount(1);
    }

    public function test_validate_public_trial_requires_active_and_public(): void
    {
        $test = new TestModel([
            'status' => 'draft',
            'is_public' => false,
            'test_type' => TestModel::TYPE_MODULE_ONLY,
        ]);

        $this->expectException(ValidationException::class);
        $this->service->validatePublicTrial($test);
    }
}
