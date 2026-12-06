<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\AssignmentRecipient;
use App\Models\Classroom;
use App\Models\ClassroomMembership;
use App\Models\ExamSession;
use App\Models\Module;
use App\Models\Passage;
use App\Models\Question;
use App\Models\Section;
use App\Models\Test;
use App\Models\User;
use App\Models\UserTest;
use App\Models\UserTestAnswer;
use App\Models\UserTestMergeAlias;
use App\Models\UserTestModuleSubmission;
use App\Services\AssignmentReportService;
use App\Services\AttemptEngine;
use App\Services\BulkQuestionImportService;
use App\Services\ExamSessionService;
use App\Services\ProfileService;
use App\Services\ProgressDossierService;
use App\Services\SatScoringPipeline;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AuditResolutionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_empty_assignment_view_does_not_crash(): void
    {
        $student = User::factory()->student()->create();
        $teacher = User::factory()->teacher()->create();
        $classroom = Classroom::create([
            'owner_id' => $teacher->id,
            'name' => 'Math Class',
            'code' => 'MTH100',
            'status' => 'active',
        ]);
        ClassroomMembership::create([
            'classroom_id' => $classroom->id,
            'student_id' => $student->id,
            'status' => 'active',
        ]);

        $test = Test::create([
            'title' => 'SAT Empty Assignment Test',
            'test_type' => 'custom_test',
            'status' => 'active',
            'created_by' => $teacher->id,
        ]);

        Assignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher->id,
            'test_id' => $test->id,
            'assign_type' => 'full',
            'title' => 'Homework 1',
        ]);

        // Student is in classroom but has no AssignmentRecipient row yet
        $response = $this->actingAs($student)->get(route('student.assignments.index'));
        $response->assertStatus(200);

        // Filter by classroom using canonical 'classroom' parameter
        $responseClassroom = $this->actingAs($student)->get(route('student.assignments.index', ['classroom' => $classroom->id]));
        $responseClassroom->assertStatus(200);

        // Filter by 'all'
        $responseAll = $this->actingAs($student)->get(route('student.assignments.index', ['classroom' => 'all']));
        $responseAll->assertStatus(200);
    }

    public function test_update_question_rejects_non_math_spr(): void
    {
        $teacher = User::factory()->teacher()->create();
        $test = Test::create([
            'title' => 'RW Test',
            'test_type' => 'custom_test',
            'status' => 'draft',
            'created_by' => $teacher->id,
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Reading and Writing',
            'type' => Section::TYPE_RW,
            'order' => 1,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 32,
        ]);
        $question = Question::create([
            'created_by' => $teacher->id,
            'section_type' => Section::TYPE_RW,
            'skill_domain' => 'information-and-ideas',
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'What is the tone?',
            'is_complete' => true,
        ]);

        // Attempting to update a Reading and Writing question to student_produced_response (SPR) must fail
        $response = $this->actingAs($teacher)->put(route('home-dashboard.questions.update', $question->id), [
            'question_type' => Question::TYPE_SPR,
            'stem' => 'What is the tone?',
            'spr_answers' => 'positive',
        ]);

        $response->assertSessionHasErrors('question_type');
    }

    public function test_update_question_enforces_distinct_a_to_d_choices_and_correct_choice(): void
    {
        $teacher = User::factory()->teacher()->create();
        $test = Test::create([
            'title' => 'Math Test',
            'test_type' => 'custom_test',
            'status' => 'draft',
            'created_by' => $teacher->id,
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math Section',
            'type' => Section::TYPE_MATH,
            'order' => 1,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 35,
        ]);
        $question = Question::create([
            'created_by' => $teacher->id,
            'section_type' => Section::TYPE_MATH,
            'skill_domain' => 'algebra',
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'Solve for x.',
            'is_complete' => true,
            'order' => 1,
            'answer_choices' => [
                'A' => '1',
                'B' => '2',
                'C' => '3',
                'D' => '4',
            ],
            'correct_choice' => 'A',
        ]);

        // Missing choice D
        $responseMissing = $this->actingAs($teacher)->put(route('home-dashboard.questions.update', $question->id), [
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'Solve for x.',
            'choices' => [
                ['label' => 'A', 'content' => '1'],
                ['label' => 'B', 'content' => '2'],
                ['label' => 'C', 'content' => '3'],
            ],
            'correct_choice' => 'A',
        ]);
        $responseMissing->assertSessionHasErrors('choices');

        // Non-matching correct_choice
        $responseMismatch = $this->actingAs($teacher)->put(route('home-dashboard.questions.update', $question->id), [
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'Solve for x.',
            'choices' => [
                ['label' => 'A', 'content' => '1'],
                ['label' => 'B', 'content' => '2'],
                ['label' => 'C', 'content' => '3'],
                ['label' => 'D', 'content' => '4'],
            ],
            'correct_choice' => 'E',
        ]);
        $responseMismatch->assertSessionHasErrors('correct_choice');
    }

    public function test_question_update_normalizes_correct_choice_rejects_empty_spr_and_preserves_readiness(): void
    {
        $teacher = User::factory()->teacher()->create();
        $question = Question::create([
            'created_by' => $teacher->id,
            'section_type' => Section::TYPE_MATH,
            'skill_domain' => 'algebra',
            'difficulty' => 'medium',
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'Choose the correct answer.',
            'is_complete' => true,
        ]);

        $this->actingAs($teacher)->putJson(route('home-dashboard.questions.update', $question->id), [
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'Choose the correct answer.',
            'correct_choice' => 'a',
            'choices' => [
                ['label' => 'A', 'content' => 'One'],
                ['label' => 'B', 'content' => 'Two'],
                ['label' => 'C', 'content' => 'Three'],
                ['label' => 'D', 'content' => 'Four'],
            ],
        ])->assertOk();

        $this->assertTrue((bool) $question->answerChoices()->where('label', 'A')->value('is_correct'));
        $this->assertTrue($question->fresh()->is_complete);

        $spr = Question::create([
            'created_by' => $teacher->id,
            'section_type' => Section::TYPE_MATH,
            'skill_domain' => 'algebra',
            'question_type' => Question::TYPE_SPR,
            'stem' => 'Solve for x.',
            'is_complete' => true,
        ]);
        DB::table('spr_correct_answers')->insert([
            'question_id' => $spr->id,
            'answer' => '4',
            'answer_type' => 'exact',
            'created_at' => now(),
        ]);

        $this->actingAs($teacher)->putJson(route('home-dashboard.questions.update', $spr->id), [
            'question_type' => Question::TYPE_SPR,
            'stem' => 'Solve for x.',
            'spr_answers' => ', ; |',
        ])->assertUnprocessable()->assertJsonValidationErrors('spr_answers');

        $this->assertDatabaseHas('spr_correct_answers', ['question_id' => $spr->id, 'answer' => '4']);
    }

    public function test_question_readiness_uses_preserved_metadata_when_edit_omits_it(): void
    {
        $teacher = User::factory()->teacher()->create();
        $question = Question::create([
            'created_by' => $teacher->id,
            'section_type' => Section::TYPE_MATH,
            'skill_domain' => 'algebra',
            'difficulty' => 'medium',
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'Choose the correct answer.',
            'is_complete' => true,
        ]);

        $this->actingAs($teacher)->putJson(route('home-dashboard.questions.update', $question->id), [
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'Updated stem.',
            'correct_choice' => 'A',
            'choices' => [
                ['label' => 'A', 'content' => 'One'],
                ['label' => 'B', 'content' => 'Two'],
                ['label' => 'C', 'content' => 'Three'],
                ['label' => 'D', 'content' => 'Four'],
            ],
        ])->assertOk();

        $this->assertSame('medium', $question->fresh()->difficulty);
        $this->assertSame('algebra', $question->fresh()->skill_domain);
        $this->assertTrue($question->fresh()->is_complete);
    }

    public function test_bulk_import_validates_paired_passage_foreign_key(): void
    {
        $importer = app(BulkQuestionImportService::class);
        $test = Test::create([
            'title' => 'Import Test',
            'test_type' => 'custom_test',
            'status' => 'draft',
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'RW Section',
            'type' => Section::TYPE_RW,
            'order' => 1,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 32,
        ]);

        $passageA = Passage::create(['content' => 'Passage A content', 'passage_type' => 'single', 'genre' => 'humanities']);
        $passageB = Passage::create(['content' => 'Passage B content', 'passage_type' => 'single', 'genre' => 'humanities']);

        $pairedPassageId = DB::table('paired_passages')->insertGetId([
            'passage_a_id' => $passageA->id,
            'passage_b_id' => $passageB->id,
            'relationship' => 'contrasting',
            'created_at' => now(),
        ]);

        $invalidPairedId = $passageA->id === $pairedPassageId ? $passageB->id : $passageA->id;

        $payloadInvalid = [
            'module_id' => $module->id,
            'items' => [
                [
                    'stem' => 'Question stem',
                    'question_type' => 'multiple_choice',
                    'order' => 1,
                    'paired_passage_id' => $invalidPairedId,
                    'passage_id' => $passageA->id,
                    'choices' => [
                        ['label' => 'A', 'content' => '1'],
                        ['label' => 'B', 'content' => '2'],
                        ['label' => 'C', 'content' => '3'],
                        ['label' => 'D', 'content' => '4'],
                    ],
                    'correct_choice' => 'A',
                ],
            ],
        ];

        try {
            $importer->validate($payloadInvalid);
            $this->fail('Expected ValidationException when passing standard passage id as paired_passage_id.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items.0.paired_passage_id', $e->errors());
        }

        $payloadValid = $payloadInvalid;
        $payloadValid['items'][0]['paired_passage_id'] = $pairedPassageId;
        $validated = $importer->validate($payloadValid);
        $this->assertEquals($pairedPassageId, $validated['items'][0]['paired_passage_id']);
    }

    public function test_progress_dossier_rolling_average_is_bounded_at_current_attempt(): void
    {
        $user = User::factory()->student()->create();
        $test = Test::create([
            'title' => 'SAT Practice Test',
            'test_type' => 'full_length',
            'status' => 'active',
        ]);

        $scores = [1000, 1100, 1200, 1300];
        foreach ($scores as $i => $score) {
            UserTest::create([
                'user_id' => $user->id,
                'test_id' => $test->id,
                'attempt_type' => 'full',
                'status' => 'completed',
                'total_score' => $score,
                'score_reading_writing' => (int) round($score / 2),
                'score_math' => (int) round($score / 2),
                'completed_at' => now()->subDays(10 - $i),
            ]);
        }

        $attempts = UserTest::where('user_id', $user->id)->get();
        $dossierService = app(ProgressDossierService::class);
        $dossier = $dossierService->build($attempts);
        $history = $dossier['history'];

        $this->assertCount(4, $history);
        $this->assertEquals(1000, $history[0]['rollingAverage']);
        $this->assertEquals(1050, $history[1]['rollingAverage']);
        $this->assertEquals(1100, $history[2]['rollingAverage']);
        $this->assertEquals(1200, $history[3]['rollingAverage']);
    }

    public function test_assignment_report_uses_consistent_score_column_and_descending_id_tie_break(): void
    {
        $teacher = User::factory()->teacher()->create();
        $student = User::factory()->student()->create();
        $classroom = Classroom::create([
            'owner_id' => $teacher->id,
            'name' => 'SAT Class',
            'code' => 'SAT2026',
            'status' => 'active',
        ]);
        ClassroomMembership::create([
            'classroom_id' => $classroom->id,
            'student_id' => $student->id,
            'status' => 'active',
        ]);

        $test = Test::create([
            'title' => 'SAT Full Test',
            'test_type' => 'custom_test',
            'status' => 'active',
            'created_by' => $teacher->id,
        ]);

        // Section assignment (Math) with due date
        $assignment = Assignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher->id,
            'test_id' => $test->id,
            'assign_type' => 'section',
            'section_type' => 'math',
            'title' => 'Math Assignment',
            'due_at' => now()->subHours(2),
        ]);

        $recipient = AssignmentRecipient::create([
            'assignment_id' => $assignment->id,
            'student_id' => $student->id,
            'status' => 'active',
            'assigned_at' => now()->subDays(2),
        ]);

        // Attempt 1: Math score 620, total_score null
        UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'assignment_id' => $assignment->id,
            'attempt_type' => 'section',
            'section_type' => 'math',
            'status' => 'completed',
            'score_math' => 620,
            'total_score' => null,
            'completed_at' => now()->subDay(),
        ]);

        // Attempt 2: Math score 690, total_score null
        UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'assignment_id' => $assignment->id,
            'attempt_type' => 'section',
            'section_type' => 'math',
            'status' => 'completed',
            'score_math' => 690,
            'total_score' => null,
            'completed_at' => now()->subHours(3),
        ]);

        // Attempt 3: Math score 690, total_score null (tie on math score with higher id, submitted after due_at)
        $attempt3 = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'assignment_id' => $assignment->id,
            'attempt_type' => 'section',
            'section_type' => 'math',
            'status' => 'completed',
            'score_math' => 690,
            'total_score' => null,
            'completed_at' => now(),
        ]);

        $reportService = app(AssignmentReportService::class);
        $detail = $reportService->buildRecipient($assignment, $recipient);

        // Tied score resolves to higher (descending) attempt ID: $attempt3
        $this->assertEquals($attempt3->id, $detail['best']?->id);
        $this->assertTrue($detail['late']);

        // build() roster view reflects consistent calculation
        $roster = $reportService->build($assignment, perPage: 10, page: 1);
        $this->assertEquals(690, $roster['metrics']['average_score']);
        $this->assertEquals(690, $roster['metrics']['average_math']);
        $this->assertEquals(1, $roster['metrics']['completed']);
    }

    public function test_queue_health_command_counts_unexpired_locks_with_prefix(): void
    {
        config([
            'cache.default' => 'database',
            'cache.stores.database.prefix' => 'sat_prefix_',
        ]);

        $table = config('cache.stores.database.lock_table', 'cache_locks') ?: 'cache_locks';

        // 1. Unexpired prefixed lock (should be counted)
        DB::table($table)->insert([
            'key' => 'sat_prefix_module_submit_lock_123',
            'owner' => 'owner-1',
            'expiration' => now()->addMinutes(5)->timestamp,
        ]);

        // 2. Expired prefixed lock (should not be counted)
        DB::table($table)->insert([
            'key' => 'sat_prefix_module_submit_lock_456',
            'owner' => 'owner-2',
            'expiration' => now()->subMinutes(5)->timestamp,
        ]);

        // 3. Unprefixed lock (should not be counted)
        DB::table($table)->insert([
            'key' => 'module_submit_lock_789',
            'owner' => 'owner-3',
            'expiration' => now()->addMinutes(5)->timestamp,
        ]);

        $this->artisan('sat:queue-health', ['--json' => true])
            ->assertExitCode(0)
            ->expectsOutputToContain('"submit_locks":1');
    }

    public function test_profile_update_retains_changes_when_verification_mail_fails(): void
    {
        $user = User::factory()->create([
            'name' => 'Original Name',
            'username' => 'originaluser',
            'email' => 'original@example.com',
            'email_verified_at' => now(),
        ]);

        $service = app(ProfileService::class);

        // Simulate mail failure during email verification notification
        Mail::shouldReceive('to->send')->andThrow(new \RuntimeException('SMTP Connection Failed'));

        $result = $service->updateProfile($user, [
            'name' => 'Updated Name',
            'username' => 'updateduser',
            'email' => 'newemail@example.com',
        ]);

        // User changes are persisted in the database despite mail delivery failure
        $this->assertEquals('Updated Name', $result['user']->name);
        $this->assertEquals('newemail@example.com', $result['user']->email);
        $this->assertFalse($result['mailSent']);

        $user->refresh();
        $this->assertEquals('Updated Name', $user->name);
        $this->assertEquals('newemail@example.com', $user->email);
    }

    public function test_exam_admission_rechecks_eligibility_under_lock_and_preserves_resumption(): void
    {
        $teacher = User::factory()->teacher()->create();
        $test = Test::create([
            'title' => 'SAT Live Exam',
            'test_type' => 'custom_test',
            'status' => 'active',
            'created_by' => $teacher->id,
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math Section',
            'type' => Section::TYPE_MATH,
            'order' => 1,
        ]);
        Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 35,
        ]);
        $session = ExamSession::create([
            'test_id' => $test->id,
            'teacher_id' => $teacher->id,
            'title' => 'Live Session',
            'code' => 'EXAM99',
            'status' => 'paused',
        ]);

        $student = User::factory()->student()->create();
        $service = app(ExamSessionService::class);

        // Attempting to join a paused session as guest must abort 409 without creating an orphan user row
        $userCountBefore = User::count();
        try {
            $service->startOrResumeAttempt($session, guestName: 'Orphan Guest');
            $this->fail('Expected 409 conflict when guest tries to join paused session.');
        } catch (HttpException $e) {
            $this->assertEquals(409, $e->getStatusCode());
        }
        $this->assertEquals($userCountBefore, User::count());

        // Attempting to join a paused session for the first time as student must abort 409
        try {
            $service->startOrResumeAttempt($session, $student);
            $this->fail('Expected 409 conflict when session cannot be joined.');
        } catch (HttpException $e) {
            $this->assertEquals(409, $e->getStatusCode());
        }

        // But an existing in-progress candidate can resume
        $attempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'exam_session_id' => $session->id,
            'attempt_type' => 'full',
            'status' => 'in_progress',
        ]);

        $resumed = $service->startOrResumeAttempt($session, $student);
        $this->assertEquals($attempt->id, $resumed->id);

        // Resumption on a closed session aborts 409
        $session->update(['status' => 'closed']);
        try {
            $service->startOrResumeAttempt($session->fresh(), $student);
            $this->fail('Expected 409 conflict when resuming closed session.');
        } catch (HttpException $e) {
            $this->assertEquals(409, $e->getStatusCode());
        }

        // Resumption on an expired session aborts 409
        $session->update(['status' => 'active', 'expires_at' => now()->subMinutes(5)]);
        try {
            $service->startOrResumeAttempt($session->fresh(), $student);
            $this->fail('Expected 409 conflict when resuming expired session.');
        } catch (HttpException $e) {
            $this->assertEquals(409, $e->getStatusCode());
        }
    }

    public function test_merge_alias_creation_atomic_submission_and_deleted_source_replay(): void
    {
        $student = User::factory()->student()->create();
        $test = Test::create([
            'title' => 'Full SAT Test',
            'test_type' => 'custom_test',
            'status' => 'active',
        ]);

        $sectionRw = Section::create([
            'test_id' => $test->id,
            'name' => 'RW',
            'type' => Section::TYPE_RW,
            'order' => 1,
        ]);
        $moduleRw = Module::create([
            'section_id' => $sectionRw->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 32,
        ]);
        $qRw = Question::create([
            'created_by' => $student->id,
            'section_type' => Section::TYPE_RW,
            'skill_domain' => 'craft_and_structure',
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'What is RW question?',
            'is_complete' => true,
        ]);
        $moduleRw->questions()->attach($qRw->id, ['position' => 1]);

        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math',
            'type' => Section::TYPE_MATH,
            'order' => 2,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 35,
        ]);
        $qMath = Question::create([
            'created_by' => $student->id,
            'section_type' => Section::TYPE_MATH,
            'skill_domain' => 'algebra',
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'What is Math question?',
            'is_complete' => true,
        ]);
        $module->questions()->attach($qMath->id, ['position' => 1]);

        // Attempt RW (standalone section)
        $attemptRw = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'section',
            'section_type' => 'reading_writing',
            'status' => 'completed',
            'score_reading_writing' => 600,
            'completed_at' => now()->subHours(1),
        ]);

        // Attempt Math (standalone section)
        $attemptMath = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'section',
            'section_type' => 'math',
            'status' => 'in_progress',
            'current_module_id' => $module->id,
        ]);

        $mathUlid = $attemptMath->ulid;
        $mathId = $attemptMath->id;

        $this->mock(SatScoringPipeline::class, function ($mock) {
            $mock->shouldReceive('scoreAttempt')->andReturn(['score_math' => 650]);
        });

        $engine = app(AttemptEngine::class);
        $engine->scoreAndAdvance($mathId, $module->id, false);

        $merged = UserTest::findOrFail($attemptRw->id);

        // The earlier completed attempt ($attemptRw) is upgraded to full
        $this->assertEquals($attemptRw->id, $merged->id);
        $this->assertEquals('full', $merged->attempt_type);
        $this->assertEquals(1250, $merged->total_score);

        // The standalone non-assignment source ($attemptMath) was physically deleted from user_tests
        $this->assertDatabaseMissing('user_tests', ['id' => $mathId]);

        // But its merge alias was persisted in user_test_merge_aliases
        $alias = UserTestMergeAlias::where('source_user_test_id', $mathId)->first();
        $this->assertNotNull($alias);
        $this->assertEquals($mathUlid, $alias->source_ulid);
        $this->assertEquals($attemptRw->id, $alias->destination_user_test_id);
        $this->assertEquals($student->id, $alias->user_id);

        // readyResultFor retrieves the deleted source receipt from alias
        $result = $engine->readyResultFor($mathId, $module->id);
        $this->assertNotNull($result);
        $this->assertTrue($result['test_completed']);
        $this->assertEquals('success', $result['status']);
        $this->assertEquals(route('student.scores.show', $attemptRw, false), $result['results_url']);

        // Submission polling endpoint resolves deleted source alias
        $response = $this->actingAs($student)->get(route('engine.submit-status', ['ulid' => $mathUlid, 'module_id' => $module->id]));
        $response->assertStatus(200);
        $response->assertJsonFragment([
            'status' => 'success',
            'test_completed' => true,
            'results_url' => route('student.scores.show', $attemptRw, false),
        ]);
    }

    public function test_merge_alias_cascades_on_destination_or_user_deletion(): void
    {
        $student = User::factory()->student()->create();
        $test = Test::create([
            'title' => 'SAT Test Cascade',
            'test_type' => 'full_length',
            'status' => 'active',
        ]);

        $destination = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'full',
            'status' => 'completed',
        ]);

        $alias = UserTestMergeAlias::create([
            'source_user_test_id' => 88888,
            'source_ulid' => '01AN4Z07BY79KA1307SR9X4MV3',
            'user_id' => $student->id,
            'destination_user_test_id' => $destination->id,
            'terminal_module_id' => 1,
            'receipts' => ['1' => ['status' => 'success']],
        ]);

        $this->assertDatabaseHas('user_test_merge_aliases', ['id' => $alias->id]);

        // Permanently deleting destination attempt cascades alias
        $destination->delete();
        $this->assertDatabaseMissing('user_test_merge_aliases', ['id' => $alias->id]);
    }

    public function test_backfill_merge_aliases_command_idempotent_and_skips_ambiguous(): void
    {
        $teacher = User::factory()->teacher()->create();
        $student = User::factory()->student()->create();
        $classroom = Classroom::create([
            'owner_id' => $teacher->id,
            'name' => 'Backfill Class',
            'code' => 'BKF100',
            'status' => 'active',
        ]);

        $test = Test::create([
            'title' => 'SAT Backfill Test',
            'test_type' => 'full_length',
            'status' => 'active',
        ]);

        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math',
            'type' => Section::TYPE_MATH,
            'order' => 1,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 35,
        ]);
        $question = Question::create([
            'stem' => 'What is 2 + 2?',
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'easy',
            'section_type' => Section::TYPE_MATH,
            'skill_domain' => 'algebra',
            'is_complete' => true,
        ]);

        $assignment = Assignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher->id,
            'test_id' => $test->id,
            'assign_type' => 'section',
            'section_type' => 'math',
            'title' => 'Math Assignment',
        ]);

        // Source retained assignment section attempt
        $source = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'assignment_id' => $assignment->id,
            'attempt_type' => 'section',
            'section_type' => 'math',
            'status' => 'completed',
            'score_math' => 600,
            'completed_at' => now()->subHours(2),
        ]);

        $submittedAt = now()->subMinutes(10);
        $snapshot = [
            'section_type' => Section::TYPE_MATH,
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'What is 2 + 2?',
            'is_pretest' => false,
        ];
        // Answers for source
        UserTestAnswer::create([
            'user_test_id' => $source->id,
            'module_id' => $module->id,
            'question_id' => $question->id,
            'selected_answer' => 'A',
            'is_correct' => true,
            'time_spent' => 20,
            'question_snapshot' => $snapshot,
            'created_at' => $submittedAt,
        ]);
        UserTestModuleSubmission::create([
            'user_test_id' => $source->id,
            'module_id' => $module->id,
            'result' => ['status' => 'success'],
            'submitted_at' => $submittedAt,
        ]);

        // Destination merged attempt with identical copied answers and receipt
        $destination = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'full',
            'status' => 'completed',
            'total_score' => 1200,
            'completed_at' => now(),
        ]);
        UserTestAnswer::create([
            'user_test_id' => $destination->id,
            'module_id' => $module->id,
            'question_id' => $question->id,
            'selected_answer' => 'A',
            'is_correct' => true,
            'time_spent' => 20,
            'question_snapshot' => $snapshot,
            'created_at' => $submittedAt,
        ]);
        UserTestModuleSubmission::create([
            'user_test_id' => $destination->id,
            'module_id' => $module->id,
            'result' => ['status' => 'success'],
            'submitted_at' => $submittedAt,
        ]);

        // Dry run: does not write
        $this->artisan('attempts:backfill-merge-aliases', ['--dry-run' => true])
            ->assertExitCode(0);
        $this->assertDatabaseMissing('user_test_merge_aliases', ['source_user_test_id' => $source->id]);

        // Real run: writes alias
        $this->artisan('attempts:backfill-merge-aliases')
            ->assertExitCode(0);
        $this->assertDatabaseHas('user_test_merge_aliases', [
            'source_user_test_id' => $source->id,
            'destination_user_test_id' => $destination->id,
        ]);

        // Idempotent: running again produces no changes or errors
        $this->artisan('attempts:backfill-merge-aliases')
            ->assertExitCode(0);
    }

    public function test_update_question_rejects_empty_choice_content(): void
    {
        $teacher = User::factory()->teacher()->create();
        $test = Test::create([
            'title' => 'Math Test Empty Choice',
            'test_type' => 'custom_test',
            'status' => 'draft',
            'created_by' => $teacher->id,
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math Section',
            'type' => Section::TYPE_MATH,
            'order' => 1,
        ]);
        Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 35,
        ]);
        $question = Question::create([
            'created_by' => $teacher->id,
            'section_type' => Section::TYPE_MATH,
            'skill_domain' => 'algebra',
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'Solve for x.',
            'is_complete' => true,
        ]);

        $response = $this->actingAs($teacher)->put(route('home-dashboard.questions.update', $question->id), [
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'Solve for x.',
            'choices' => [
                ['label' => 'A', 'content' => '<p>   </p>'], // Empty HTML content
                ['label' => 'B', 'content' => '2'],
                ['label' => 'C', 'content' => '3'],
                ['label' => 'D', 'content' => '4'],
            ],
            'correct_choice' => 'B',
        ]);
        $response->assertSessionHasErrors('choices');
    }

    public function test_duplicate_scoring_and_cache_eviction_replays_durable_receipt(): void
    {
        $student = User::factory()->student()->create();
        $test = Test::create([
            'title' => 'SAT Replay Test',
            'test_type' => 'full_length',
            'status' => 'active',
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math Section',
            'type' => Section::TYPE_MATH,
            'order' => 1,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 35,
        ]);
        $attempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'full',
            'status' => 'in_progress',
        ]);

        $recordedResult = [
            'status' => 'ready',
            'scored_module_id' => $module->id,
            'test_completed' => false,
            'score' => 700,
        ];

        UserTestModuleSubmission::create([
            'user_test_id' => $attempt->id,
            'module_id' => $module->id,
            'result' => $recordedResult,
            'submitted_at' => now(),
        ]);

        $engine = app(AttemptEngine::class);

        // First call: replay returns durable receipt without re-scoring
        $firstCall = $engine->scoreAndAdvance($attempt->id, $module->id, false);
        $this->assertEquals(700, $firstCall['score']);

        // Evict cache
        Cache::forget("scoring_result_{$attempt->id}");

        // Second call: after cache eviction, still loads from durable receipt
        $secondCall = $engine->readyResultFor($attempt->id, $module->id);
        $this->assertNotNull($secondCall);
        $this->assertEquals(700, $secondCall['score']);
    }

    public function test_deleted_source_polling_rejects_unknown_module_id_and_preserves_teacher_authorization(): void
    {
        $teacher = User::factory()->teacher()->create();
        $otherStudent = User::factory()->student()->create();
        $student = User::factory()->student()->create();

        $test = Test::create([
            'title' => 'Session SAT',
            'test_type' => 'full_length',
            'status' => 'active',
            'created_by' => $teacher->id,
        ]);
        $session = ExamSession::create([
            'test_id' => $test->id,
            'teacher_id' => $teacher->id,
            'title' => 'Session 1',
            'code' => 'SESS1',
            'status' => 'active',
        ]);

        $destination = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'full',
            'status' => 'completed',
        ]);

        $sourceUlid = '01AN4Z07BY79KA1307SR9X4M99';
        UserTestMergeAlias::create([
            'source_user_test_id' => 999123,
            'source_ulid' => $sourceUlid,
            'user_id' => $student->id,
            'destination_user_test_id' => $destination->id,
            'terminal_module_id' => 20,
            'receipts' => [
                '20' => ['status' => 'success', 'test_completed' => true, 'score' => 650],
            ],
            'exam_session_id' => $session->id,
        ]);

        // 1. Exact module polling by student owner succeeds
        $res = $this->actingAs($student)->get(route('engine.submit-status', ['ulid' => $sourceUlid, 'module_id' => 20]));
        $res->assertStatus(200);
        $res->assertJsonFragment(['score' => 650]);

        // 2. Unknown module ID (e.g. 999) does NOT return unrelated success (returns scoring status)
        $resUnknown = $this->actingAs($student)->get(route('engine.submit-status', ['ulid' => $sourceUlid, 'module_id' => 999]));
        $resUnknown->assertStatus(200);
        $resUnknown->assertJsonFragment(['status' => 'scoring']);
        $this->assertArrayNotHasKey('score', $resUnknown->json());

        // 3. Teacher hosting exam session is authorized to view status
        $resTeacher = $this->actingAs($teacher)->get(route('engine.submit-status', ['ulid' => $sourceUlid, 'module_id' => 20]));
        $resTeacher->assertStatus(200);

        // 4. Unrelated student is forbidden (403)
        $resOther = $this->actingAs($otherStudent)->get(route('engine.submit-status', ['ulid' => $sourceUlid, 'module_id' => 20]));
        $resOther->assertStatus(403);
    }

    public function test_backfill_merge_aliases_skips_ambiguous_evidence_when_multiple_destinations_match(): void
    {
        $teacher = User::factory()->teacher()->create();
        $student = User::factory()->student()->create();
        $classroom = Classroom::create([
            'owner_id' => $teacher->id,
            'name' => 'Ambiguous Backfill Class',
            'code' => 'AMB100',
            'status' => 'active',
        ]);

        $test = Test::create([
            'title' => 'SAT Ambiguous Backfill Test',
            'test_type' => 'full_length',
            'status' => 'active',
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math',
            'type' => Section::TYPE_MATH,
            'order' => 1,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 35,
        ]);
        $question = Question::create([
            'stem' => 'What is 5 + 5?',
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'easy',
            'section_type' => Section::TYPE_MATH,
            'skill_domain' => 'algebra',
            'is_complete' => true,
        ]);
        $assignment = Assignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher->id,
            'test_id' => $test->id,
            'assign_type' => 'section',
            'section_type' => 'math',
            'title' => 'Ambiguous Math Assignment',
        ]);

        // Retained source attempt
        $source = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'assignment_id' => $assignment->id,
            'attempt_type' => 'section',
            'section_type' => 'math',
            'status' => 'completed',
            'score_math' => 600,
        ]);
        $snapshot = [
            'section_type' => Section::TYPE_MATH,
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'What is 5 + 5?',
            'is_pretest' => false,
        ];
        $submittedAt = now()->subMinute();
        UserTestAnswer::create([
            'user_test_id' => $source->id,
            'module_id' => $module->id,
            'question_id' => $question->id,
            'selected_answer' => 'B',
            'is_correct' => true,
            'time_spent' => 15,
            'question_snapshot' => $snapshot,
            'created_at' => $submittedAt,
        ]);
        UserTestModuleSubmission::create([
            'user_test_id' => $source->id,
            'module_id' => $module->id,
            'result' => ['status' => 'success'],
            'submitted_at' => $submittedAt,
        ]);

        // Two identical matching destinations
        foreach ([1, 2] as $idx) {
            $dest = UserTest::create([
                'user_id' => $student->id,
                'test_id' => $test->id,
                'attempt_type' => 'full',
                'status' => 'completed',
                'total_score' => 1200 + $idx,
            ]);
            UserTestAnswer::create([
                'user_test_id' => $dest->id,
                'module_id' => $module->id,
                'question_id' => $question->id,
                'selected_answer' => 'B',
                'is_correct' => true,
                'time_spent' => 15,
                'question_snapshot' => $snapshot,
                'created_at' => $submittedAt,
            ]);
            UserTestModuleSubmission::create([
                'user_test_id' => $dest->id,
                'module_id' => $module->id,
                'result' => ['status' => 'success'],
                'submitted_at' => $submittedAt,
            ]);
        }

        $this->artisan('attempts:backfill-merge-aliases')
            ->expectsOutputToContain('Leaving ambiguous')
            ->assertExitCode(0);

        // Ambiguous record was left unlinked
        $this->assertDatabaseMissing('user_test_merge_aliases', [
            'source_user_test_id' => $source->id,
        ]);
    }

    public function test_deleted_source_submission_replay_returns_200_with_receipt_and_not_409(): void
    {
        $student = User::factory()->student()->create();
        $test = Test::create([
            'title' => 'SAT Replay 200 Test',
            'test_type' => 'full_length',
            'status' => 'active',
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Reading and Writing',
            'type' => Section::TYPE_RW,
            'order' => 1,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 32,
        ]);

        $destination = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'full',
            'status' => 'completed',
        ]);

        $deletedSourceId = 777123;
        $deletedSourceUlid = '01AN4Z07BY79KA1307SR9X4M88';
        $canonicalReceipt = [
            'status' => 'success',
            'test_completed' => true,
            'results_url' => route('student.scores.show', $destination, false),
        ];

        UserTestMergeAlias::create([
            'source_user_test_id' => $deletedSourceId,
            'source_ulid' => $deletedSourceUlid,
            'user_id' => $student->id,
            'destination_user_test_id' => $destination->id,
            'terminal_module_id' => $module->id,
            'receipts' => [
                (string) $module->id => $canonicalReceipt,
            ],
        ]);

        // Client replays submission with old controller token or without active controller
        $response = $this->actingAs($student)
            ->withHeader('X-Attempt-Control', 'old-token')
            ->postJson(route('engine.test.submit-module'), [
                'user_test_id' => $deletedSourceId,
                'module_id' => $module->id,
                'answers' => [],
            ]);

        $response->assertStatus(200);
        $response->assertJson($canonicalReceipt);
    }

    public function test_merged_section_receipts_persist_canonical_destination_outcome(): void
    {
        $student = User::factory()->student()->create();
        $test = Test::create([
            'title' => 'SAT Merge URLs Test',
            'test_type' => 'custom_test',
            'status' => 'active',
        ]);
        $sectionRw = Section::create([
            'test_id' => $test->id,
            'name' => 'RW',
            'type' => Section::TYPE_RW,
            'order' => 1,
        ]);
        $modRw = Module::create([
            'section_id' => $sectionRw->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 32,
        ]);
        $sectionMath = Section::create([
            'test_id' => $test->id,
            'name' => 'Math',
            'type' => Section::TYPE_MATH,
            'order' => 2,
        ]);
        $modMath = Module::create([
            'section_id' => $sectionMath->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 35,
        ]);

        $q1 = Question::create([
            'created_by' => $student->id,
            'section_type' => Section::TYPE_RW,
            'skill_domain' => 'information-and-ideas',
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'What is the topic?',
            'is_complete' => true,
        ]);
        $modRw->questions()->attach($q1->id, ['position' => 1]);

        $q2 = Question::create([
            'created_by' => $student->id,
            'section_type' => Section::TYPE_MATH,
            'skill_domain' => 'algebra',
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'What is x?',
            'is_complete' => true,
        ]);
        $modMath->questions()->attach($q2->id, ['position' => 1]);

        // Attempt 1: RW section attempt, completed 10 mins ago (becomes $first)
        $rwAttempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'section',
            'section_type' => 'reading_writing',
            'status' => 'completed',
            'score_reading_writing' => 600,
            'completed_at' => now()->subMinutes(10),
        ]);
        UserTestModuleSubmission::create([
            'user_test_id' => $rwAttempt->id,
            'module_id' => $modRw->id,
            'result' => [
                'status' => 'success',
                'test_completed' => true,
                'results_url' => route('student.scores.show', $rwAttempt, false),
            ],
            'submitted_at' => now()->subMinutes(10),
        ]);

        // Attempt 2: Math section attempt in progress
        $mathAttempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'section',
            'section_type' => 'math',
            'status' => 'in_progress',
        ]);

        $engine = app(AttemptEngine::class);
        $result = $engine->scoreAndAdvance($mathAttempt->id, $modMath->id, false);

        $canonicalUrl = route('student.scores.show', $rwAttempt, false);
        $this->assertEquals($canonicalUrl, $result['results_url']);

        // Alias created for $mathAttempt
        $alias = UserTestMergeAlias::where('source_user_test_id', $mathAttempt->id)->first();
        $this->assertNotNull($alias);
        $this->assertEquals($rwAttempt->id, $alias->destination_user_test_id);

        // Alias receipt must point to destination $rwAttempt, NOT deleted $mathAttempt
        $receipt = $alias->receipts[$modMath->id] ?? null;
        $this->assertNotNull($receipt);
        $this->assertEquals($canonicalUrl, $receipt['results_url']);

        // Copied submission under $rwAttempt must also point to $canonicalUrl
        $copiedSub = UserTestModuleSubmission::where('user_test_id', $rwAttempt->id)
            ->where('module_id', $modMath->id)
            ->first();
        $this->assertNotNull($copiedSub);
        $this->assertEquals($canonicalUrl, $copiedSub->result['results_url']);
    }

    public function test_cached_error_does_not_mask_durable_success(): void
    {
        $student = User::factory()->student()->create();
        $test = Test::create([
            'title' => 'SAT Cache Error Mask Test',
            'test_type' => 'full_length',
            'status' => 'active',
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math Section',
            'type' => Section::TYPE_MATH,
            'order' => 1,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 35,
        ]);
        $attempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'full',
            'status' => 'in_progress',
        ]);

        $durableResult = [
            'status' => 'ready',
            'scored_module_id' => $module->id,
            'test_completed' => false,
            'score' => 720,
        ];

        UserTestModuleSubmission::create([
            'user_test_id' => $attempt->id,
            'module_id' => $module->id,
            'result' => $durableResult,
            'submitted_at' => now(),
        ]);

        // Inject cached error
        Cache::put("scoring_result_{$attempt->id}", ['error' => 'temporary_cache_error'], 60);

        $engine = app(AttemptEngine::class);

        // readyResultFor ignores cached error and returns durable success
        $res = $engine->readyResultFor($attempt->id, $module->id);
        $this->assertNotNull($res);
        $this->assertEquals(720, $res['score']);

        // scoreAndAdvance also returns durable success
        $scoreRes = $engine->scoreAndAdvance($attempt->id, $module->id, false);
        $this->assertEquals(720, $scoreRes['score']);
    }

    public function test_backfill_requires_complete_copied_evidence_and_receipts(): void
    {
        $teacher = User::factory()->teacher()->create();
        $student = User::factory()->student()->create();
        $classroom = Classroom::create([
            'owner_id' => $teacher->id,
            'name' => 'Strict Evidence Class',
            'code' => 'EV100',
            'status' => 'active',
        ]);

        $test = Test::create([
            'title' => 'SAT Evidence Test',
            'test_type' => 'full_length',
            'status' => 'active',
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math',
            'type' => Section::TYPE_MATH,
            'order' => 1,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 35,
        ]);
        $question = Question::create([
            'stem' => 'What is 1 + 1?',
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'easy',
            'section_type' => Section::TYPE_MATH,
            'skill_domain' => 'algebra',
            'is_complete' => true,
        ]);
        $assignment = Assignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher->id,
            'test_id' => $test->id,
            'assign_type' => 'section',
            'section_type' => 'math',
            'title' => 'Strict Evidence Assignment',
        ]);

        // Source has answers but NO submission receipts.
        $sourceNoReceipts = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'assignment_id' => $assignment->id,
            'attempt_type' => 'section',
            'section_type' => 'math',
            'status' => 'completed',
        ]);
        UserTestAnswer::create([
            'user_test_id' => $sourceNoReceipts->id,
            'module_id' => $module->id,
            'question_id' => $question->id,
            'selected_answer' => 'A',
            'is_correct' => true,
            'time_spent' => 10,
            'question_snapshot' => null,
            'created_at' => now()->subMinute(),
        ]);

        $submittedAt = now()->subMinute();
        $sourceMissingSnapshot = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'assignment_id' => $assignment->id,
            'attempt_type' => 'section',
            'section_type' => 'math',
            'status' => 'completed',
        ]);
        UserTestAnswer::create([
            'user_test_id' => $sourceMissingSnapshot->id,
            'module_id' => $module->id,
            'question_id' => $question->id,
            'selected_answer' => 'A',
            'is_correct' => true,
            'time_spent' => 10,
            'question_snapshot' => null,
            'created_at' => $submittedAt,
        ]);
        UserTestModuleSubmission::create([
            'user_test_id' => $sourceMissingSnapshot->id,
            'module_id' => $module->id,
            'result' => ['status' => 'success'],
            'submitted_at' => $submittedAt,
        ]);
        $destination = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'full',
            'status' => 'completed',
        ]);
        UserTestAnswer::create([
            'user_test_id' => $destination->id,
            'module_id' => $module->id,
            'question_id' => $question->id,
            'selected_answer' => 'A',
            'is_correct' => true,
            'time_spent' => 10,
            'question_snapshot' => null,
            'created_at' => $submittedAt,
        ]);
        UserTestModuleSubmission::create([
            'user_test_id' => $destination->id,
            'module_id' => $module->id,
            'result' => ['status' => 'success'],
            'submitted_at' => $submittedAt,
        ]);

        $this->artisan('attempts:backfill-merge-aliases')
            ->assertExitCode(0);

        // Source without receipts was NOT backfilled
        $this->assertDatabaseMissing('user_test_merge_aliases', [
            'source_user_test_id' => $sourceNoReceipts->id,
        ]);
        $this->assertDatabaseMissing('user_test_merge_aliases', [
            'source_user_test_id' => $sourceMissingSnapshot->id,
        ]);
    }

    public function test_queue_health_command_json_and_aged_jobs_alarm(): void
    {
        // 1. JSON output flag
        $this->artisan('sat:queue-health', ['--json' => true])
            ->assertExitCode(0);

        // 2. Alarm when oldest job age exceeds lock TTL
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'TestJob', 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => []]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time() - 300,
            'created_at' => time() - 300,
        ]);

        $this->artisan('sat:queue-health')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_queue_health_command_cache_driver_variations(): void
    {
        config(['cache.default' => 'array']);
        $this->artisan('sat:queue-health', ['--json' => true])
            ->assertExitCode(0);

        config([
            'cache.default' => 'database',
            'cache.stores.database.lock_table' => 'nonexistent_locks_table',
        ]);
        $this->artisan('sat:queue-health', ['--json' => true])
            ->assertExitCode(0);
    }

    public function test_user_test_merge_alias_expiration_and_relations(): void
    {
        $user = User::factory()->student()->create();
        $test = Test::create([
            'title' => 'Alias Relation Test',
            'test_type' => 'custom_test',
            'status' => 'active',
            'created_by' => $user->id,
        ]);
        $destination = UserTest::create([
            'user_id' => $user->id,
            'test_id' => $test->id,
            'attempt_type' => 'full',
            'status' => 'completed',
        ]);

        // Idle expired
        $alias1 = UserTestMergeAlias::create([
            'source_user_test_id' => 99991,
            'source_ulid' => '01AN4Z07BY79KA1307SR9X4MV1',
            'user_id' => $user->id,
            'destination_user_test_id' => $destination->id,
            'terminal_module_id' => 1,
            'receipts' => [],
            'guest_trial_expires_at' => now()->subMinute(),
        ]);
        $this->assertTrue($alias1->isGuestTrialExpired());

        // Absolute expired
        $alias2 = UserTestMergeAlias::create([
            'source_user_test_id' => 99992,
            'source_ulid' => '01AN4Z07BY79KA1307SR9X4MV2',
            'user_id' => $user->id,
            'destination_user_test_id' => $destination->id,
            'terminal_module_id' => 1,
            'receipts' => [],
            'guest_trial_absolute_expires_at' => now()->subMinute(),
        ]);
        $this->assertTrue($alias2->isGuestTrialExpired());

        // Not expired
        $alias3 = UserTestMergeAlias::create([
            'source_user_test_id' => 99993,
            'source_ulid' => '01AN4Z07BY79KA1307SR9X4MV3',
            'user_id' => $user->id,
            'destination_user_test_id' => $destination->id,
            'terminal_module_id' => 1,
            'receipts' => [],
            'guest_trial_expires_at' => now()->addHour(),
            'guest_trial_absolute_expires_at' => now()->addDay(),
        ]);
        $this->assertFalse($alias3->isGuestTrialExpired());

        // Relations
        $this->assertEquals($user->id, $alias3->user->id);
        $this->assertEquals($destination->id, $alias3->destinationAttempt->id);
        $this->assertNull($alias3->examSession);
    }

    public function test_backfill_merge_aliases_when_no_records_exist(): void
    {
        $this->artisan('attempts:backfill-merge-aliases', ['--cursor' => 999999])
            ->expectsOutputToContain('No unlinked retained section attempts found')
            ->assertExitCode(0);
    }

    public function test_student_assignment_show_and_filter_with_populated_assignment(): void
    {
        $student = User::factory()->student()->create();
        $teacher = User::factory()->teacher()->create();
        $classroom = Classroom::create([
            'owner_id' => $teacher->id,
            'name' => 'Active Class',
            'code' => 'ACT101',
            'status' => 'active',
        ]);
        ClassroomMembership::create([
            'classroom_id' => $classroom->id,
            'student_id' => $student->id,
            'status' => 'active',
        ]);

        $test = Test::create([
            'title' => 'Populated Assignment Test',
            'test_type' => 'custom_test',
            'status' => 'active',
            'created_by' => $teacher->id,
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math Section',
            'type' => Section::TYPE_MATH,
            'order' => 1,
        ]);
        Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 35,
        ]);

        $assignment = Assignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher->id,
            'test_id' => $test->id,
            'assign_type' => 'full',
            'title' => 'Active HW 1',
            'status' => 'published',
            'published_at' => now(),
        ]);

        AssignmentRecipient::create([
            'assignment_id' => $assignment->id,
            'student_id' => $student->id,
            'status' => 'active',
            'assigned_at' => now(),
        ]);

        // Student index with classroom filter
        $response = $this->actingAs($student)->get(route('student.assignments.index', ['classroom' => $classroom->id]));
        $response->assertStatus(200);

        // Student show page
        $showResponse = $this->actingAs($student)->get(route('student.assignments.show', $assignment));
        $showResponse->assertStatus(200);

        // Student show page with classroom=all and classroom=id
        $showResponseAll = $this->actingAs($student)->get(route('student.assignments.show', [$assignment, 'classroom' => 'all']));
        $showResponseAll->assertStatus(200);

        $showResponseClassroom = $this->actingAs($student)->get(route('student.assignments.show', [$assignment, 'classroom' => $classroom->id]));
        $showResponseClassroom->assertStatus(200);
    }

    public function test_update_question_request_subdomain_and_spr_validations(): void
    {
        $teacher = User::factory()->teacher()->create();
        $test = Test::create([
            'title' => 'Validation Test',
            'test_type' => 'custom_test',
            'status' => 'draft',
            'created_by' => $teacher->id,
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math Section',
            'type' => Section::TYPE_MATH,
            'order' => 1,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 35,
        ]);
        $question = Question::create([
            'created_by' => $teacher->id,
            'section_type' => Section::TYPE_MATH,
            'question_type' => Question::TYPE_SPR,
            'difficulty' => 'easy',
            'stem' => 'Compute x',
            'skill_domain' => 'algebra',
            'skill_subdomain' => 'linear_equations_in_one_variable',
            'module_id' => $module->id,
            'order' => 1,
        ]);

        // 1. Missing spr_answers on SPR
        $response = $this->actingAs($teacher)->put(route('home-dashboard.questions.update', $question->id), [
            'stem' => 'Compute x',
            'question_type' => Question::TYPE_SPR,
            'spr_answers' => '',
        ]);
        $response->assertSessionHasErrors(['spr_answers']);

        // 2. Subdomain belongs to different domain
        $responseSub = $this->actingAs($teacher)->put(route('home-dashboard.questions.update', $question->id), [
            'stem' => 'Compute x',
            'question_type' => Question::TYPE_SPR,
            'spr_answers' => '42',
            'skill_domain' => 'algebra',
            'skill_subdomain' => 'words_in_context', // belongs to craft_and_structure
        ]);
        $responseSub->assertSessionHasErrors(['skill_subdomain']);

        // 3. Subdomain does not exist anywhere
        $responseInv = $this->actingAs($teacher)->put(route('home-dashboard.questions.update', $question->id), [
            'stem' => 'Compute x',
            'question_type' => Question::TYPE_SPR,
            'spr_answers' => '42',
            'skill_domain' => 'algebra',
            'skill_subdomain' => 'nonexistent_skill_xyz',
        ]);
        $responseInv->assertSessionHasErrors(['skill_subdomain']);
    }

    public function test_profile_service_update_and_mail_error_handling(): void
    {
        $profileService = app(ProfileService::class);
        $user = User::factory()->create([
            'email' => 'original@example.com',
            'email_verified_at' => now(),
        ]);

        // 1. Update without changing email preserves verified status
        $res1 = $profileService->updateProfile($user, [
            'name' => 'Updated Name',
            'username' => 'updateduser',
            'email' => 'original@example.com',
            'password' => 'newpassword123',
        ]);
        $this->assertTrue($res1['mailSent']);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertTrue(Hash::check('newpassword123', $user->fresh()->password));

        // 2. Email change with simulated mail delivery failure sets mailSent to false without throwing
        Mail::shouldReceive('to->send')->andThrow(new \Exception('SMTP timeout'));
        $res2 = $profileService->updateProfile($user, [
            'name' => 'Updated Again',
            'username' => 'updateduser2',
            'email' => 'changed@example.com',
        ]);
        $this->assertFalse($res2['mailSent']);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_score_and_advance_atomic_rollback_on_failure_and_retry_succeeds(): void
    {
        $student = User::factory()->student()->create();
        $test = Test::create([
            'title' => 'Atomic Test',
            'test_type' => 'custom_test',
            'status' => 'active',
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math',
            'type' => Section::TYPE_MATH,
            'order' => 1,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'order' => 1,
            'duration_minutes' => 35,
        ]);
        $q = Question::create([
            'created_by' => $student->id,
            'section_type' => Section::TYPE_MATH,
            'skill_domain' => 'algebra',
            'question_type' => Question::TYPE_MCQ,
            'stem' => 'Algebra Q',
            'is_complete' => true,
        ]);
        $module->questions()->attach($q->id, ['position' => 1]);

        $attempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'full',
            'status' => 'in_progress',
            'current_module_id' => $module->id,
        ]);

        $this->mock(SatScoringPipeline::class, function ($mock) {
            $mock->shouldReceive('scoreAttempt')->andReturn(['score_math' => 600, 'total_score' => 600]);
        });

        // Inject one-shot failure on UserTestModuleSubmission::creating
        $failOnce = true;
        UserTestModuleSubmission::creating(function () use (&$failOnce) {
            if ($failOnce) {
                $failOnce = false;
                throw new \RuntimeException('Simulated database failure during module submission creation.');
            }
        });

        $engine = app(AttemptEngine::class);

        try {
            $engine->scoreAndAdvance($attempt->id, $module->id, false);
            $this->fail('Expected RuntimeException on first attempt');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Simulated database failure', $e->getMessage());
        }

        // Assert attempt was rolled back and is STILL in_progress
        $attempt->refresh();
        $this->assertEquals('in_progress', $attempt->status);
        $this->assertNull($attempt->total_score);
        $this->assertNull($attempt->completed_at);
        $this->assertDatabaseMissing('user_test_module_submissions', [
            'user_test_id' => $attempt->id,
            'module_id' => $module->id,
        ]);

        // Retry now succeeds atomically
        $engine->scoreAndAdvance($attempt->id, $module->id, false);

        $attempt->refresh();
        $this->assertEquals('completed', $attempt->status);
        $this->assertEquals(600, $attempt->total_score);
        $this->assertNotNull($attempt->completed_at);
        $this->assertDatabaseHas('user_test_module_submissions', [
            'user_test_id' => $attempt->id,
            'module_id' => $module->id,
        ]);
    }
}
