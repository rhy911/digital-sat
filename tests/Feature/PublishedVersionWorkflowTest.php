<?php

namespace Tests\Feature;

use App\Http\Controllers\Engine\AttemptController;
use App\Models\AnswerChoice;
use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\ExamSession;
use App\Models\Module;
use App\Models\Passage;
use App\Models\Question;
use App\Models\ScoreConversionSet;
use App\Models\Section;
use App\Models\Test;
use App\Models\TestFamily;
use App\Models\User;
use App\Models\UserTest;
use App\Services\AssignmentService;
use App\Services\ExamSessionService;
use App\Services\FormScoringAuditService;
use App\Services\RecycleBinService;
use App\Services\TestManagementService;
use App\Services\TestStructureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PublishedVersionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $teacher;

    protected TestManagementService $testManagement;

    protected FormScoringAuditService $scoringAudit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testManagement = app(TestManagementService::class);
        $this->scoringAudit = app(FormScoringAuditService::class);
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->teacher = User::factory()->create(['role' => 'teacher']);
    }

    protected function createCompleteDraftTest(string $title = 'Draft SAT 1'): Test
    {
        $test = $this->testManagement->generateFullSatStructure($title, Test::TYPE_MODULE_ONLY);
        $test->created_by = $this->teacher->id;
        $test->save();

        // Populate questions in each module so the test passes readiness validation
        foreach ($test->sections as $section) {
            foreach ($section->modules as $module) {
                for ($i = 1; $i <= 2; $i++) {
                    $domain = $section->type === Section::TYPE_RW ? 'standard_english_conventions' : 'algebra';
                    $subdomain = $section->type === Section::TYPE_RW ? 'boundaries' : 'linear_equations_in_one_variable';

                    $passageId = null;
                    if ($section->type === Section::TYPE_RW) {
                        $passage = Passage::create([
                            'content' => "Passage content for question {$i} in module {$module->id}",
                        ]);
                        $passageId = $passage->id;
                    }

                    $q = Question::create([
                        'stem' => "Test question {$i} for module {$module->id}",
                        'passage_id' => $passageId,
                        'section_type' => $section->type,
                        'question_type' => Question::TYPE_MCQ,
                        'difficulty' => 'medium',
                        'skill_domain' => $domain,
                        'skill_subdomain' => $subdomain,
                        'created_by' => $this->teacher->id,
                        'is_complete' => true,
                    ]);

                    foreach (['A', 'B', 'C', 'D'] as $idx => $label) {
                        AnswerChoice::create([
                            'question_id' => $q->id,
                            'label' => $label,
                            'content' => "Choice {$label} text",
                            'is_correct' => $label === 'A',
                            'order' => $idx + 1,
                        ]);
                    }

                    $module->questions()->attach($q->id, ['position' => $i]);
                }
            }
        }

        return $test->fresh(['sections.modules.questions.answerChoices', 'sections.modules.questions.passage']);
    }

    public function test_publishing_draft_creates_versioned_snapshot_and_updates_family(): void
    {
        $draft = $this->createCompleteDraftTest('Family Test Draft');

        $published = $this->testManagement->publishTest($draft, $this->admin);

        $this->assertInstanceOf(Test::class, $published);
        $this->assertSame(1, $published->version_number);
        $this->assertSame('active', $published->status);
        $this->assertTrue($published->isPublishedVersion());
        $this->assertFalse($published->isDraft());

        // Family assertions
        $family = $draft->fresh()->family;
        $this->assertNotNull($family);
        $this->assertTrue($family->is_published);
        $this->assertSame(1, $family->version_counter);
        $this->assertSame($published->id, $family->current_published_test_id);
        $this->assertSame($draft->id, $family->draft_test_id);

        // Snapshot question assertions
        $snapshotQuestions = Question::where('is_snapshot', true)->get();
        $this->assertNotEmpty($snapshotQuestions);
        foreach ($snapshotQuestions as $sq) {
            $this->assertNotNull($sq->canonical_question_id);
        }

        // Draft assertions
        $refreshedDraft = $draft->fresh();
        $this->assertNull($refreshedDraft->version_number);
        $this->assertFalse((bool) $refreshedDraft->has_unpublished_changes);
    }

    public function test_unpublishing_allows_draft_edits_while_preserving_published_version(): void
    {
        $draft = $this->createCompleteDraftTest('Test to Unpublish');
        $published = $this->testManagement->publishTest($draft, $this->admin);

        $this->testManagement->unpublishTest($draft, $this->admin);

        $family = $draft->fresh()->family;
        $this->assertFalse($family->is_published);
        $this->assertSame($published->id, $family->current_published_test_id);

        // Draft can be updated
        $draft->update(['title' => 'Updated Draft Title']);
        $this->assertSame('Updated Draft Title', $draft->fresh()->title);
        $this->assertSame('Test to Unpublish', $published->fresh()->title);
    }

    public function test_republishing_creates_v2_and_supersedes_v1(): void
    {
        $draft = $this->createCompleteDraftTest('Republish Test');
        $v1 = $this->testManagement->publishTest($draft, $this->admin);
        $this->testManagement->unpublishTest($draft, $this->admin);

        $v2 = $this->testManagement->publishTest($draft, $this->admin);

        $this->assertSame(2, $v2->version_number);
        $this->assertNotNull($v1->fresh()->superseded_at);

        $family = $draft->fresh()->family;
        $this->assertSame(2, $family->version_counter);
        $this->assertSame($v2->id, $family->current_published_test_id);
        $this->assertTrue($family->is_published);
    }

    public function test_published_version_is_immutable_against_direct_modifications(): void
    {
        $draft = $this->createCompleteDraftTest('Immutable Published Test');
        $published = $this->testManagement->publishTest($draft, $this->admin);

        $this->actingAs($this->admin);

        // 1. Updating published test directly returns 409
        $response = $this->putJson("/admin/tests/{$published->id}", [
            'title' => 'Direct Modification Attempt',
        ]);
        $response->assertStatus(409);

        // 2. Attaching question to a module in published test returns 422
        $publishedModule = $published->sections->first()->modules->first();
        $newQ = Question::create([
            'stem' => 'Attempt to attach',
            'section_type' => Section::TYPE_RW,
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'easy',
            'skill_domain' => 'standard_english_conventions',
            'created_by' => $this->admin->id,
            'is_complete' => true,
        ]);
        $responseAttach = $this->postJson('/admin/questions/attach', [
            'question_id' => $newQ->id,
            'module_id' => $publishedModule->id,
        ]);
        $responseAttach->assertStatus(422);

        // 3. Updating a snapshot question returns 422
        $snapshotQuestion = $publishedModule->questions->first();
        $responseUpdateQ = $this->putJson("/admin/questions/{$snapshotQuestion->id}", [
            'stem' => 'Modified Snapshot Stem',
            'question_type' => Question::TYPE_MCQ,
            'correct_choice' => 'A',
            'choices' => [
                ['label' => 'A', 'content' => 'Choice A'],
                ['label' => 'B', 'content' => 'Choice B'],
                ['label' => 'C', 'content' => 'Choice C'],
                ['label' => 'D', 'content' => 'Choice D'],
            ],
        ]);
        $responseUpdateQ->assertStatus(422);
    }

    public function test_editing_bank_question_updates_draft_and_flags_unpublished_changes(): void
    {
        $draft = $this->createCompleteDraftTest('Question Bank Sync Test');
        $published = $this->testManagement->publishTest($draft, $this->admin);

        $draftModule = $draft->fresh()->sections->first()->modules->first();
        $bankQuestion = $draftModule->questions->first();

        $this->actingAs($this->admin);
        $response = $this->putJson("/admin/questions/{$bankQuestion->id}", [
            'stem' => 'Updated Bank Question Stem',
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'medium',
            'skill_domain' => 'standard_english_conventions',
            'correct_choice' => 'A',
            'choices' => [
                ['label' => 'A', 'content' => 'Updated Choice A'],
                ['label' => 'B', 'content' => 'Updated Choice B'],
                ['label' => 'C', 'content' => 'Updated Choice C'],
                ['label' => 'D', 'content' => 'Updated Choice D'],
            ],
        ]);
        $response->assertOk();

        // Check canonical bank question stem was updated
        $this->assertSame('Updated Bank Question Stem', $bankQuestion->fresh()->stem);

        // Check snapshot question under published version remains unchanged
        $snapshotQuestion = Question::where('canonical_question_id', $bankQuestion->id)
            ->where('is_snapshot', true)
            ->first();
        $this->assertNotNull($snapshotQuestion);
        $this->assertNotEquals('Updated Bank Question Stem', $snapshotQuestion->stem);

        // Check draft was marked with has_unpublished_changes = true
        $this->assertTrue((bool) $draft->fresh()->has_unpublished_changes);
    }

    public function test_assignment_update_version_rules(): void
    {
        $draft = $this->createCompleteDraftTest('Assignment Version Test');
        $v1 = $this->testManagement->publishTest($draft, $this->admin);
        $this->testManagement->unpublishTest($draft, $this->admin);
        $v2 = $this->testManagement->publishTest($draft, $this->admin);

        $classroom = Classroom::create([
            'owner_id' => $this->teacher->id,
            'name' => 'Math Classroom',
            'status' => 'active',
        ]);

        $assignment = Assignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $this->teacher->id,
            'test_id' => $v1->id,
            'title' => 'Homework 1',
            'status' => 'active',
        ]);

        $assignmentService = app(AssignmentService::class);

        // 1. Update version with 0 attempts succeeds (expectedVersion: 1, requestedVersion: 2)
        $assignmentService->updateVersion($assignment, 1, 2, $this->teacher);
        $this->assertSame($v2->id, $assignment->fresh()->test_id);

        // Downgrade with 0 attempts fails with 422
        try {
            $assignmentService->updateVersion($assignment, 2, 1, $this->teacher);
            $this->fail('Expected downgrade to fail with 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        // 2. Add an attempt
        UserTest::create([
            'user_id' => $this->teacher->id,
            'test_id' => $v2->id,
            'assignment_id' => $assignment->id,
            'status' => 'in_progress',
        ]);

        // 3. Update version with >= 1 attempt fails
        $this->expectException(HttpException::class);
        $assignmentService->updateVersion($assignment, 2, 1, $this->teacher);
    }

    public function test_exam_session_update_version_rules(): void
    {
        $draft = $this->createCompleteDraftTest('Exam Session Version Test');
        $v1 = $this->testManagement->publishTest($draft, $this->admin);
        $this->testManagement->unpublishTest($draft, $this->admin);
        $v2 = $this->testManagement->publishTest($draft, $this->admin);

        $examSession = ExamSession::create([
            'teacher_id' => $this->teacher->id,
            'test_id' => $v1->id,
            'title' => 'Midterm Exam Session',
            'status' => 'active',
        ]);

        $examSessionService = app(ExamSessionService::class);

        // 1. Update version with 0 attempts succeeds (expectedVersion: 1, requestedVersion: 2)
        $examSessionService->updateVersion($examSession, 1, 2, $this->teacher);
        $this->assertSame($v2->id, $examSession->fresh()->test_id);

        // Downgrade with 0 attempts fails with 422
        try {
            $examSessionService->updateVersion($examSession, 2, 1, $this->teacher);
            $this->fail('Expected downgrade to fail with 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        // 2. Add an attempt
        UserTest::create([
            'user_id' => $this->teacher->id,
            'test_id' => $v2->id,
            'exam_session_id' => $examSession->id,
            'status' => 'completed',
        ]);

        // 3. Update version with >= 1 attempt fails with 409
        $this->expectException(HttpException::class);
        $examSessionService->updateVersion($examSession, 2, 1, $this->teacher);
    }

    public function test_inherited_score_conversion_workflow(): void
    {
        $draft = $this->createCompleteDraftTest('Score Conversion Version Test');
        $v1 = $this->testManagement->publishTest($draft, $this->admin);

        // Create an approved score conversion on v1
        $fingerprint = $this->scoringAudit->scoringFingerprint($v1);
        $scoreSet = ScoreConversionSet::create([
            'test_id' => $v1->id,
            'version' => 1,
            'source_name' => 'Official V1 Conversion',
            'form_checksum' => $this->scoringAudit->formChecksum($v1),
            'scoring_fingerprint' => $fingerprint,
            'status' => ScoreConversionSet::STATUS_APPROVED,
            'approved_at' => now(),
            'approved_by' => $this->admin->id,
        ]);
        $scoreSet->rows()->create([
            'section_type' => Section::TYPE_RW,
            'm2_difficulty' => Module::DIFFICULTY_STANDARD,
            'raw_score' => 20,
            'scaled_score' => 500,
        ]);

        // Mock audit to return eligible when form and conversion pass
        $auditMock = \Mockery::mock(FormScoringAuditService::class, [$this->app->make(TestStructureService::class)])->makePartial();
        $auditMock->shouldReceive('audit')->andReturn(['eligible' => true]);
        $this->app->instance(FormScoringAuditService::class, $auditMock);
        $testManagement = $this->app->make(TestManagementService::class);

        // Republish without modifying scoring content
        $testManagement->unpublishTest($draft, $this->admin);
        $v2 = $testManagement->publishTest($draft, $this->admin);

        // v2 should inherit an approved score conversion set
        $inherited = ScoreConversionSet::where('test_id', $v2->id)->first();
        $this->assertNotNull($inherited);
        $this->assertSame(ScoreConversionSet::STATUS_APPROVED, $inherited->status);
        $this->assertSame($scoreSet->id, $inherited->inherited_from_set_id);
        $this->assertSame($this->scoringAudit->formChecksum($v2), $inherited->form_checksum);
        $this->assertSame($fingerprint, $inherited->scoring_fingerprint);
    }

    public function test_superseded_version_cleanup_lifecycle(): void
    {
        $draft = $this->createCompleteDraftTest('Cleanup Version Test');
        $v1 = $this->testManagement->publishTest($draft, $this->admin);
        $this->testManagement->unpublishTest($draft, $this->admin);
        $v2 = $this->testManagement->publishTest($draft, $this->admin);

        // Manually age v1's superseded_at to 8 days ago
        $v1->superseded_at = now()->subDays(8);
        $v1->save();

        $recycleBin = app(RecycleBinService::class);

        // Dry-run check
        $dryRunResult = $recycleBin->cleanupSupersededVersions(true);
        $this->assertSame(1, $dryRunResult['purged']);
        $this->assertNotNull(Test::find($v1->id));

        // Real cleanup
        $cleanupResult = $recycleBin->cleanupSupersededVersions(false);
        $this->assertSame(1, $cleanupResult['purged']);
        $this->assertNull(Test::find($v1->id));
    }

    public function test_rejected_module_creation_does_not_create_section_on_published_test(): void
    {
        $draft = $this->createCompleteDraftTest('Module Immutability Test');
        $v1 = $this->testManagement->publishTest($draft, $this->admin);

        $initialSectionCount = Section::where('test_id', $v1->id)->count();

        $response = $this->actingAs($this->admin)->postJson(route('home-dashboard.modules.store'), [
            'test_id' => $v1->id,
            'section_type' => Section::TYPE_MATH,
            'module_number' => 1,
            'difficulty_level' => 'standard',
        ]);

        $response->assertStatus(422);
        $this->assertSame($initialSectionCount, Section::where('test_id', $v1->id)->count());
    }

    public function test_scope_assignable_to_excludes_editable_drafts(): void
    {
        $draft = $this->createCompleteDraftTest('Assignable Test');
        $v1 = $this->testManagement->publishTest($draft, $this->admin);

        $assignableIds = Test::assignableTo($this->admin)->pluck('id')->all();

        $this->assertContains($v1->id, $assignableIds);
        $this->assertNotContains($draft->id, $assignableIds);
    }

    public function test_cloned_module_attaches_editable_bank_questions_not_snapshots(): void
    {
        $draft = $this->createCompleteDraftTest('Clone Bank Test');
        $v1 = $this->testManagement->publishTest($draft, $this->admin);

        /** @var Section $publishedSection */
        $publishedSection = $v1->sections()->firstOrFail();
        /** @var Module $publishedModule */
        $publishedModule = $publishedSection->modules()->firstOrFail();
        /** @var Question|null $firstQ */
        $firstQ = $publishedModule->questions()->first();
        $this->assertNotNull($firstQ);
        $this->assertTrue($firstQ->is_snapshot);

        $targetDraft = Test::create([
            'title' => 'Target Draft',
            'test_type' => Test::TYPE_MODULE_ONLY,
            'status' => 'draft',
            'created_by' => $this->admin->id,
        ]);
        $targetSection = Section::create([
            'test_id' => $targetDraft->id,
            'name' => 'Math Section',
            'type' => Section::TYPE_MATH,
            'order' => 1,
            'created_by' => $this->admin->id,
        ]);

        $clonedModule = $this->testManagement->cloneModule($publishedModule, $targetSection, $this->admin->id);

        foreach ($clonedModule->questions as $clonedQ) {
            $this->assertFalse($clonedQ->is_snapshot, 'Cloned questions must not be snapshots');
        }
    }

    public function test_republish_prefers_draft_newly_approved_score_conversion(): void
    {
        $draft = $this->createCompleteDraftTest('Draft Preferred Score Test');
        $v1 = $this->testManagement->publishTest($draft, $this->admin);

        // v1 has approved conversion mapping raw 20 to 500
        $fingerprint = $this->scoringAudit->scoringFingerprint($v1);
        $v1Set = ScoreConversionSet::create([
            'test_id' => $v1->id,
            'version' => 1,
            'source_name' => 'Old V1 Conversion',
            'form_checksum' => $this->scoringAudit->formChecksum($v1),
            'scoring_fingerprint' => $fingerprint,
            'status' => ScoreConversionSet::STATUS_APPROVED,
            'approved_at' => now(),
            'approved_by' => $this->admin->id,
        ]);
        $v1Set->rows()->create([
            'section_type' => Section::TYPE_RW,
            'm2_difficulty' => Module::DIFFICULTY_STANDARD,
            'raw_score' => 20,
            'scaled_score' => 500,
        ]);

        $this->testManagement->unpublishTest($draft, $this->admin);

        // Teacher approves a new conversion set on draft mapping raw 20 to 510
        $draftSet = ScoreConversionSet::create([
            'test_id' => $draft->id,
            'version' => 1,
            'source_name' => 'New Draft Conversion',
            'form_checksum' => $this->scoringAudit->formChecksum($draft),
            'scoring_fingerprint' => $fingerprint,
            'status' => ScoreConversionSet::STATUS_APPROVED,
            'approved_at' => now(),
            'approved_by' => $this->admin->id,
        ]);
        $draftSet->rows()->create([
            'section_type' => Section::TYPE_RW,
            'm2_difficulty' => Module::DIFFICULTY_STANDARD,
            'raw_score' => 20,
            'scaled_score' => 510,
        ]);

        $auditMock = \Mockery::mock(FormScoringAuditService::class, [$this->app->make(TestStructureService::class)])->makePartial();
        $auditMock->shouldReceive('audit')->andReturn(['eligible' => true]);
        $this->app->instance(FormScoringAuditService::class, $auditMock);
        $testManagement = $this->app->make(TestManagementService::class);

        $v2 = $testManagement->publishTest($draft, $this->admin);

        $inherited = ScoreConversionSet::where('test_id', $v2->id)->first();
        $this->assertNotNull($inherited);
        $this->assertSame($draftSet->id, $inherited->inherited_from_set_id);
        $inheritedRow = $inherited->rows()->first();
        $this->assertNotNull($inheritedRow);
        $this->assertSame(510, $inheritedRow->scaled_score);
    }

    public function test_cloned_module_replicates_passage_graph_when_canonical_missing(): void
    {
        $draft = $this->createCompleteDraftTest('Draft Passage Clone Test');
        $v1 = $this->testManagement->publishTest($draft, $this->admin);

        $publishedModule = $v1->sections()->where('type', Section::TYPE_RW)->firstOrFail()->modules()->firstOrFail();
        $publishedQ = $publishedModule->questions->first();
        $this->assertInstanceOf(Question::class, $publishedQ);
        $publishedPassage = $publishedQ->passage;
        $this->assertNotNull($publishedPassage);

        // Delete canonical question to force fallback copy
        Question::where('id', $publishedQ->canonical_question_id)->forceDelete();

        $targetDraft = Test::create([
            'title' => 'Target Draft Passage',
            'test_type' => Test::TYPE_MODULE_ONLY,
            'status' => 'draft',
            'created_by' => $this->admin->id,
        ]);
        $targetSection = Section::create([
            'test_id' => $targetDraft->id,
            'name' => 'Target RW',
            'type' => Section::TYPE_RW,
            'order' => 1,
            'created_by' => $this->admin->id,
        ]);

        $clonedModule = $this->testManagement->cloneModule($publishedModule, $targetSection, $this->admin->id);
        $clonedQ = $clonedModule->questions->first();
        $this->assertInstanceOf(Question::class, $clonedQ);

        $this->assertFalse($clonedQ->is_snapshot);
        $this->assertNotEquals($publishedQ->id, $clonedQ->id);
        $this->assertNotNull($clonedQ->passage_id);
        $this->assertNotEquals($publishedPassage->id, $clonedQ->passage_id);

        // Modifying cloned passage does not affect published passage
        $clonedPassage = $clonedQ->passage;
        $this->assertNotNull($clonedPassage);
        $clonedPassage->update(['content' => 'Mutated Passage Content']);
        $publishedPassage->refresh();
        $this->assertNotEquals('Mutated Passage Content', $publishedPassage->content);
    }

    public function test_cleanup_preserves_snapshot_questions_referenced_by_other_published_versions(): void
    {
        $draft = $this->createCompleteDraftTest('Draft Cleanup Shared Test');
        $v1 = $this->testManagement->publishTest($draft, $this->admin);
        $this->testManagement->unpublishTest($draft, $this->admin);
        $v2 = $this->testManagement->publishTest($draft, $this->admin);

        // Simulate a shared snapshot question between v1 and v2
        $v1Module = $v1->sections()->firstOrFail()->modules()->firstOrFail();
        $v2Module = $v2->sections()->firstOrFail()->modules()->firstOrFail();
        $sharedSnapshotQ = $v1Module->questions->first();
        $this->assertInstanceOf(Question::class, $sharedSnapshotQ);
        $v2Module->questions()->attach($sharedSnapshotQ->id, ['position' => 99]);

        $v1->update(['superseded_at' => now()->subDays(8)]);

        $recycleBin = app(RecycleBinService::class);
        $result = $recycleBin->cleanupSupersededVersions();

        $this->assertSame(1, $result['purged']);
        $this->assertDatabaseMissing('tests', ['id' => $v1->id]);
        $this->assertDatabaseHas('questions', ['id' => $sharedSnapshotQ->id]);
        $this->assertDatabaseHas('tests', ['id' => $v2->id]);
    }

    public function test_shared_teacher_can_access_published_version_sections(): void
    {
        $draft = $this->createCompleteDraftTest('Draft Shared Teacher Test');
        $draft->shares()->create([
            'user_id' => $this->teacher->id,
            'permission' => 'edit',
        ]);

        $v1 = $this->testManagement->publishTest($draft, $this->admin);
        $publishedSection = $v1->sections()->firstOrFail();

        $visibleSections = Section::visibleTo($this->teacher)->pluck('sections.id')->all();
        $this->assertContains($publishedSection->id, $visibleSections);
    }

    public function test_practice_attempt_resolves_attributes_from_current_published_version(): void
    {
        $draft = $this->createCompleteDraftTest('Draft Practice Version Switch Test');
        $v1 = $this->testManagement->publishTest($draft, $this->admin);

        $attemptController = app(AttemptController::class);
        $student = User::factory()->create(['role' => 'student']);

        // Starting with v1 (which has an active published family)
        $attempt = $attemptController->startPracticeAttempt($student, $v1, 'fresh');
        $this->assertSame($v1->id, $attempt->test_id);

        // Now unpublish, alter draft section type, and republish to v2
        $this->testManagement->unpublishTest($draft, $this->admin);
        $v2 = $this->testManagement->publishTest($draft, $this->admin);

        // Starting with older v1 should resolve to current v2
        $attempt2 = $attemptController->startPracticeAttempt($student, $v1, 'fresh', false, true);
        $this->assertSame($v2->id, $attempt2->test_id);
    }

    public function test_backfill_splits_shared_legacy_modules_and_isolates_published_duration(): void
    {
        // Create a retained test (with an attempt) and a draft test sharing a module
        $retained = $this->createCompleteDraftTest('Retained Test');
        $draft = $this->createCompleteDraftTest('Draft Test');

        // Simulate legacy unbackfilled tests
        if ($retained->test_family_id) {
            $fId = $retained->test_family_id;
            $retained->update(['test_family_id' => null, 'version_number' => null, 'status' => 'active']);
            TestFamily::where('id', $fId)->delete();
        }
        if ($draft->test_family_id) {
            $fId = $draft->test_family_id;
            $draft->update(['test_family_id' => null, 'version_number' => null, 'status' => 'draft']);
            TestFamily::where('id', $fId)->delete();
        }

        $sharedModule = $retained->sections()->firstOrFail()->modules()->firstOrFail();
        $draftSection = $draft->sections()->firstOrFail();
        // Attach the shared module to the draft section via section_modules pivot
        $draftSection->modules()->syncWithoutDetaching([$sharedModule->id]);

        $student = User::factory()->create(['role' => 'student']);
        UserTest::create([
            'user_id' => $student->id,
            'test_id' => $retained->id,
            'status' => 'completed',
        ]);

        $this->artisan('tests:backfill-families-and-versions')->assertSuccessful();

        $retained->refresh();
        $this->assertNotNull($retained->version_number);

        // Update module on draft via ModuleController update endpoint
        $draftModule = $draftSection->fresh()->modules()->firstOrFail();
        $response = $this->actingAs($this->admin)->patchJson("/admin/modules/{$draftModule->id}", [
            'duration_minutes' => 99,
        ]);
        $response->assertOk();

        // Published version's module duration must NOT have changed to 99
        $publishedModule = $retained->sections()->firstOrFail()->modules()->firstOrFail();
        $this->assertNotEquals(99, $publishedModule->duration_minutes);
    }

    public function test_deleting_draft_unpublishes_family_and_blocks_new_practice_starts(): void
    {
        $draft = $this->createCompleteDraftTest('Draft To Be Deleted');
        $v1 = $this->testManagement->publishTest($draft, $this->admin);
        $family = $draft->family;
        $this->assertNotNull($family);
        $this->assertTrue($family->fresh()->is_published);

        // Delete draft test
        $this->testManagement->deleteTest($draft->id, false);

        $this->assertFalse($family->fresh()->is_published);
        $this->assertDatabaseHas('tests', ['id' => $v1->id]);

        $student = User::factory()->create(['role' => 'student']);
        $attemptController = app(AttemptController::class);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('This practice test is currently unpublished and not available for new starts.');
        $attemptController->startPracticeAttempt($student, $v1, 'fresh');
    }

    public function test_direct_deletion_of_published_version_or_pinned_session_is_rejected(): void
    {
        $draft = $this->createCompleteDraftTest('Pinned Exam Test');
        $v1 = $this->testManagement->publishTest($draft, $this->admin);

        $teacher = User::factory()->teacher()->create(['teacher_approval_status' => 'approved']);
        $session = ExamSession::create([
            'teacher_id' => $teacher->id,
            'test_id' => $v1->id,
            'title' => 'Pinned Session',
            'session_code' => 'PIN123',
            'status' => 'active',
            'allow_guest' => true,
        ]);

        // Attempting ordinary deletion of published version v1 must fail
        try {
            $this->testManagement->deleteTest($v1->id, false);
            $this->fail('Expected ValidationException when deleting published version directly');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('test', $e->errors());
        }

        // Pinned exam session must still have its test intact
        $this->assertNotNull($session->fresh()->test);
        $this->assertSame($v1->id, $session->fresh()->test_id);

        // Even on a draft test, if pinned to an assignment or exam session, deletion must fail
        $draftSession = ExamSession::create([
            'teacher_id' => $teacher->id,
            'test_id' => $draft->id,
            'title' => 'Draft Session',
            'session_code' => 'DRF123',
            'status' => 'active',
            'allow_guest' => true,
        ]);

        try {
            $this->testManagement->deleteTest($draft->id, false);
            $this->fail('Expected ValidationException when deleting draft with pinned exam session');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('test', $e->errors());
        }

        $this->assertNotNull($draftSession->fresh()->test);
    }

    public function test_cleanup_preserves_shared_modules_for_other_published_versions(): void
    {
        $draftA = $this->createCompleteDraftTest('Draft Test A');
        $vA1 = $this->testManagement->publishTest($draftA, $this->admin);

        $draftB = $this->createCompleteDraftTest('Draft Test B');
        $vB1 = $this->testManagement->publishTest($draftB, $this->admin);

        // Share vA1's first module with vB1's first section via section_modules
        $moduleA = $vA1->sections()->firstOrFail()->modules()->firstOrFail();
        $sectionB = $vB1->sections()->firstOrFail();
        $sectionB->modules()->syncWithoutDetaching([$moduleA->id]);

        $this->assertCount(2, $sectionB->fresh()->modules);

        // Republish A to create vA2, superseding vA1
        $this->testManagement->unpublishTest($draftA, $this->admin);
        $this->testManagement->publishTest($draftA, $this->admin);

        // Manually age vA1 to 8 days ago
        $vA1->update(['superseded_at' => now()->subDays(8)]);

        $recycleBin = app(RecycleBinService::class);
        $res = $recycleBin->cleanupSupersededVersions(false);

        $this->assertSame(1, $res['purged']);
        $this->assertDatabaseMissing('tests', ['id' => $vA1->id]);

        // vB1 must still retain its modules and not be reduced to zero
        $freshSectionB = $sectionB->fresh();
        $this->assertNotEmpty($freshSectionB->modules);
        $this->assertDatabaseHas('modules', ['id' => $moduleA->id]);
    }
}
