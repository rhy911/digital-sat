<?php

namespace Tests\Feature;

use App\Models\Module;
use App\Models\Question;
use App\Models\QuestionExplanation;
use App\Models\Section;
use App\Models\Test;
use App\Models\TestFamily;
use App\Models\User;
use App\Services\BulkQuestionImportService;
use App\Services\RecycleBinService;
use App\Services\TestManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TestBuilderAuditRemediationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected TestManagementService $testManagement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testManagement = app(TestManagementService::class);
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_spr_preserves_zero_and_supports_delimiters(): void
    {
        $this->actingAs($this->admin);

        // 1. Create a Math SPR question and update spr_answers with '0' and delimiters
        $question = Question::create([
            'stem' => 'What is 5 - 5?',
            'section_type' => Section::TYPE_MATH,
            'question_type' => Question::TYPE_SPR,
            'difficulty' => 'easy',
            'skill_domain' => 'algebra',
            'skill_subdomain' => 'linear_equations_in_one_variable',
            'created_by' => $this->admin->id,
            'is_complete' => true,
        ]);

        $response = $this->putJson("/admin/questions/{$question->id}", [
            'stem' => 'What is 5 - 5?',
            'question_type' => Question::TYPE_SPR,
            'difficulty' => 'easy',
            'skill_domain' => 'algebra',
            'spr_answers' => '0, 0.0; |0.00',
        ]);

        $response->assertOk();

        $answers = DB::table('spr_correct_answers')
            ->where('question_id', $question->id)
            ->pluck('answer')
            ->toArray();

        $this->assertContains('0', $answers);
        $this->assertContains('0.0', $answers);
        $this->assertContains('0.00', $answers);

        // 2. Bulk question import service validation with '0'
        $importService = app(BulkQuestionImportService::class);
        $module = Module::create([
            'module_number' => 1,
            'difficulty_level' => Module::DIFFICULTY_STANDARD,
            'duration_minutes' => 35,
            'total_questions' => 22,
            'key' => 'MOD_MATH_SPR_ZERO',
            'order' => 1,
        ]);
        $test = $this->testManagement->generateFullSatStructure('Import Test', 'full_length');
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math Section',
            'type' => Section::TYPE_MATH,
            'order' => 1,
        ]);
        $module->section_id = $section->id;
        $module->save();

        $validation = $importService->validate([
            'module_id' => $module->id,
            'items' => [
                [
                    'order' => 1,
                    'stem' => 'Solve for x: x = 0',
                    'question_type' => Question::TYPE_SPR,
                    'section_type' => Section::TYPE_MATH,
                    'spr_correct_answers' => ['0', '0.0'],
                ],
            ],
        ]);
        $this->assertNotEmpty($validation['items']);
        $this->assertContains('0', $validation['items'][0]['spr_correct_answers']);
    }

    public function test_partial_explanation_updates_preserves_existing_fields(): void
    {
        $this->actingAs($this->admin);

        $question = Question::create([
            'stem' => 'Initial Question Stem',
            'section_type' => Section::TYPE_RW,
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'medium',
            'skill_domain' => 'information_and_ideas',
            'skill_subdomain' => 'central_ideas_and_details',
            'created_by' => $this->admin->id,
            'is_complete' => true,
        ]);

        QuestionExplanation::create([
            'question_id' => $question->id,
            'explanation' => 'Initial detailed explanation',
            'strategy_tip' => 'Read carefully',
            'rationale_a' => 'Rationale A text',
        ]);

        // Partial update: only update explanation and rationale_b; do NOT pass strategy_tip or rationale_a
        $response = $this->putJson("/admin/questions/{$question->id}", [
            'stem' => 'Updated Question Stem',
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'medium',
            'skill_domain' => 'information_and_ideas',
            'correct_choice' => 'A',
            'choices' => [
                ['label' => 'A', 'content' => 'Choice A'],
                ['label' => 'B', 'content' => 'Choice B'],
                ['label' => 'C', 'content' => 'Choice C'],
                ['label' => 'D', 'content' => 'Choice D'],
            ],
            'explanation' => 'Updated explanation only',
            'rationale_b' => 'New Rationale B',
        ]);

        $response->assertOk();

        $explanation = $question->fresh()->explanation;
        $this->assertNotNull($explanation);
        $this->assertSame('Updated explanation only', $explanation->explanation);
        $this->assertSame('New Rationale B', $explanation->rationale_b);
        // Preserved existing fields
        $this->assertSame('Read carefully', $explanation->strategy_tip);
        $this->assertSame('Rationale A text', $explanation->rationale_a);
    }

    public function test_subject_mismatch_and_non_math_spr_rejection(): void
    {
        $this->actingAs($this->admin);

        $test = $this->testManagement->generateFullSatStructure('Subject Test', 'full_length');
        $rwModule = $test->sections->where('type', Section::TYPE_RW)->first()->modules->first();
        $mathModule = $test->sections->where('type', Section::TYPE_MATH)->first()->modules->first();

        // 1. Math question cannot attach to RW module
        $mathQ = Question::create([
            'stem' => 'Math Question',
            'section_type' => Section::TYPE_MATH,
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'easy',
            'skill_domain' => 'algebra',
            'created_by' => $this->admin->id,
            'is_complete' => true,
        ]);

        $response1 = $this->postJson('/admin/questions/attach', [
            'question_id' => $mathQ->id,
            'module_id' => $rwModule->id,
        ]);
        $response1->assertStatus(422);

        // 2. Non-Math SPR question is rejected
        $sprRwQ = Question::create([
            'stem' => 'Invalid RW SPR',
            'section_type' => Section::TYPE_RW,
            'question_type' => Question::TYPE_SPR,
            'difficulty' => 'easy',
            'skill_domain' => 'standard_english_conventions',
            'created_by' => $this->admin->id,
            'is_complete' => true,
        ]);

        $response2 = $this->postJson('/admin/questions/attach', [
            'question_id' => $sprRwQ->id,
            'module_id' => $mathModule->id,
        ]);
        $response2->assertStatus(422);
    }

    public function test_cascaded_soft_delete_and_scoped_restore_with_deletion_batch_id(): void
    {
        $test = $this->testManagement->generateFullSatStructure('Cascade Batch Test', 'full_length');
        $section = $test->sections->first();
        $module = $section->modules->first();

        // Soft delete test
        $this->testManagement->deleteTest($test->id, true);

        $this->assertSoftDeleted('tests', ['id' => $test->id]);
        $this->assertSoftDeleted('sections', ['id' => $section->id]);
        $this->assertSoftDeleted('modules', ['id' => $module->id]);

        $deletedBatchId = Test::withTrashed()->find($test->id)->deletion_batch_id;
        $this->assertNotNull($deletedBatchId);
        $this->assertSame($deletedBatchId, Section::withTrashed()->find($section->id)->deletion_batch_id);
        $this->assertSame($deletedBatchId, Module::withTrashed()->find($module->id)->deletion_batch_id);

        // Scoped restore
        $recycleBin = app(RecycleBinService::class);
        $recycleBin->restoreItem('test', $test->id, $this->admin);

        $this->assertNotSoftDeleted('tests', ['id' => $test->id]);
        $this->assertNotSoftDeleted('sections', ['id' => $section->id]);
        $this->assertNotSoftDeleted('modules', ['id' => $module->id]);

        // Batch ID should be cleared
        $this->assertNull(Test::find($test->id)->deletion_batch_id);
        $this->assertNull(Section::find($section->id)->deletion_batch_id);
        $this->assertNull(Module::find($module->id)->deletion_batch_id);
    }

    public function test_backfill_command_creates_families_and_versions(): void
    {
        // Create an un-familied test simulating legacy data
        $legacyTest = Test::create([
            'title' => 'Legacy SAT Test',
            'test_type' => Test::TYPE_FULL,
            'status' => 'active',
        ]);

        $this->artisan('tests:backfill-families-and-versions --limit=10')
            ->assertSuccessful();

        $legacyTest->refresh();
        $this->assertNotNull($legacyTest->test_family_id);

        $family = TestFamily::find($legacyTest->test_family_id);
        $this->assertNotNull($family);
        $this->assertSame($legacyTest->id, $family->current_published_test_id);
        $this->assertSame(1, $legacyTest->version_number);
        $this->assertNotNull($family->draft_test_id);
        $this->assertNotEquals($legacyTest->id, $family->draft_test_id);
    }
}
