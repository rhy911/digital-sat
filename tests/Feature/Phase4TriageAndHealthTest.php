<?php

namespace Tests\Feature;

use App\Console\Commands\QueueHealthCommand;
use App\Models\AnswerChoice;
use App\Models\CommerceOffer;
use App\Models\Module;
use App\Models\PracticeDrill;
use App\Models\Question;
use App\Models\QuestionExplanation;
use App\Models\QuestionReport;
use App\Models\Section;
use App\Models\Test;
use App\Models\User;
use App\Models\UserTest;
use App\Models\UserTestAnswer;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Phase4TriageAndHealthTest extends TestCase
{
    use RefreshDatabase;

    private function makeQuestion(User $author, string $type = Question::TYPE_MCQ, string $stem = 'Sample stem?'): Question
    {
        $q = Question::create([
            'stem' => $stem,
            'question_type' => $type,
            'difficulty' => 'medium',
            'section_type' => 'math',
            'skill_domain' => 'algebra',
            'is_complete' => true,
            'created_by' => $author->id,
        ]);

        if ($type === Question::TYPE_MCQ) {
            foreach (['A', 'B', 'C', 'D'] as $i => $label) {
                AnswerChoice::create([
                    'question_id' => $q->id,
                    'label' => $label,
                    'content' => "Choice {$label}",
                    'is_correct' => $i === 0,
                    'order' => $i + 1,
                ]);
            }
        }

        return $q;
    }

    public function test_report_submission_auth_canonicalization_upsert_and_reopen_after_resolution(): void
    {
        $author = User::factory()->teacher()->create();
        $student = User::factory()->student()->create();
        $otherStudent = User::factory()->student()->create();
        $guest = User::factory()->create(['is_guest' => true, 'role' => 'student', 'email_verified_at' => now()]);

        $canonical = $this->makeQuestion($author, Question::TYPE_MCQ, 'Canonical algebra stem');
        $snapshot = $canonical->replicate();
        $snapshot->is_snapshot = true;
        $snapshot->canonical_question_id = $canonical->id;
        $snapshot->save();
        $unseen = $this->makeQuestion($author, Question::TYPE_MCQ, 'Unseen question');

        $test = Test::create([
            'title' => 'Triage Test',
            'test_type' => Test::TYPE_FULL,
            'status' => 'active',
            'created_by' => $author->id,
        ]);
        $section = Section::create(['test_id' => $test->id, 'name' => 'Math', 'type' => 'math', 'order' => 1, 'created_by' => $author->id]);
        $module = Module::create(['section_id' => $section->id, 'module_number' => 1, 'difficulty_level' => Module::DIFFICULTY_STANDARD, 'duration_minutes' => 35, 'total_questions' => 1, 'order' => 1, 'created_by' => $author->id]);
        $module->sections()->syncWithoutDetaching([$section->id]);
        $module->questions()->attach($snapshot->id, ['position' => 1]);

        $attempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'status' => 'completed',
            'attempt_type' => 'full',
            'completed_at' => now(),
        ]);
        UserTestAnswer::create([
            'user_test_id' => $attempt->id,
            'module_id' => $module->id,
            'question_id' => $snapshot->id,
            'selected_answer' => 'A',
            'is_correct' => true,
        ]);

        $drill = PracticeDrill::create([
            'user_id' => $student->id,
            'source' => 'all',
            'section_type' => 'math',
            'question_ids' => [$canonical->id],
            'answers' => [],
            'correct_count' => 0,
            'total_questions' => 1,
            'status' => 'in_progress',
        ]);

        // Guest, wrong owner, and unseen question are blocked
        $this->actingAs($guest)->postJson(route('student.question-reports.store'), [
            'question_id' => $snapshot->id,
            'user_test_id' => $attempt->id,
            'category' => 'typo',
        ])->assertRedirect();

        $this->actingAs($otherStudent)->postJson(route('student.question-reports.store'), [
            'question_id' => $snapshot->id,
            'user_test_id' => $attempt->id,
            'category' => 'typo',
        ])->assertForbidden();

        $this->actingAs($student)->postJson(route('student.question-reports.store'), [
            'question_id' => $unseen->id,
            'user_test_id' => $attempt->id,
            'category' => 'typo',
        ])->assertForbidden();

        // Validation guards: note > 300 chars and missing/both contexts
        $this->actingAs($student)->postJson(route('student.question-reports.store'), [
            'question_id' => $snapshot->id,
            'user_test_id' => $attempt->id,
            'practice_drill_id' => $drill->id,
            'category' => 'typo',
        ])->assertStatus(422);

        $this->actingAs($student)->postJson(route('student.question-reports.store'), [
            'question_id' => $canonical->id,
            'practice_drill_id' => $drill->id,
            'category' => 'typo',
            'note' => str_repeat('a', 301),
        ])->assertStatus(422)->assertJsonValidationErrors('note');

        // Submitting via snapshot normalizes to canonical_question_id
        $this->actingAs($student)->postJson(route('student.question-reports.store'), [
            'question_id' => $snapshot->id,
            'user_test_id' => $attempt->id,
            'category' => 'typo',
            'note' => 'Missing comma.',
        ])->assertCreated()
            ->assertJson(['ok' => true, 'updated' => false]);

        $this->assertDatabaseHas('question_reports', [
            'user_id' => $student->id,
            'question_id' => $canonical->id,
            'category' => 'typo',
            'note' => 'Missing comma.',
            'status' => 'open',
        ]);

        // Second submission from Practice Drill upserts the existing open report instead of duplicating
        // and replaces user_test_id with practice_drill_id (clearing stale source FK).
        $this->actingAs($student)->postJson(route('student.question-reports.store'), [
            'question_id' => $canonical->id,
            'practice_drill_id' => $drill->id,
            'category' => 'media_math',
            'note' => 'Fraction rendered poorly.',
        ])->assertOk()
            ->assertJson(['ok' => true, 'updated' => true]);

        $this->assertSame(1, QuestionReport::where('user_id', $student->id)->where('question_id', $canonical->id)->count());
        $report = QuestionReport::firstOrFail();
        $this->assertNull($report->user_test_id);
        $this->assertSame($drill->id, $report->practice_drill_id);

        // Third submission from Score Report replaces practice_drill_id with user_test_id cleanly.
        $this->actingAs($student)->postJson(route('student.question-reports.store'), [
            'question_id' => $snapshot->id,
            'user_test_id' => $attempt->id,
            'category' => 'typo',
            'note' => 'Comma still missing.',
        ])->assertOk()
            ->assertJson(['ok' => true, 'updated' => true]);

        $report->refresh();
        $this->assertSame($attempt->id, $report->user_test_id);
        $this->assertNull($report->practice_drill_id);

        $this->actingAs($author)->getJson(route('home-dashboard.question-reports.index'))
            ->assertOk()
            ->assertJsonPath('reports.0.source', 'Score Report');

        // Database unique index prevents duplicate open reports for the same (user_id, question_id).
        $duplicateRejected = false;
        try {
            QuestionReport::create([
                'user_id' => $student->id,
                'question_id' => $canonical->id,
                'user_test_id' => $attempt->id,
                'category' => 'typo',
                'status' => 'open',
            ]);
        } catch (QueryException) {
            $duplicateRejected = true;
        }
        $this->assertTrue($duplicateRejected, 'Expected DB unique constraint to reject a duplicate open report.');

        $report->update(['status' => 'resolved', 'resolved_by' => $author->id, 'resolved_at' => now()]);

        // After resolution, a fresh open report is allowed
        $this->actingAs($student)->postJson(route('student.question-reports.store'), [
            'question_id' => $canonical->id,
            'practice_drill_id' => $drill->id,
            'category' => 'answer_explanation',
            'note' => 'Explanation still unclear.',
        ])->assertCreated()
            ->assertJson(['ok' => true, 'updated' => false]);

        $this->assertSame(2, QuestionReport::where('user_id', $student->id)->where('question_id', $canonical->id)->count());
    }

    public function test_content_suite_triage_scopes_teachers_to_owned_questions_and_admin_sees_all(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $owner = User::factory()->teacher()->create(['teacher_approval_status' => 'approved']);
        $otherTeacher = User::factory()->teacher()->create(['teacher_approval_status' => 'approved']);
        $student = User::factory()->student()->create();

        $ownerQ = $this->makeQuestion($owner, Question::TYPE_MCQ, 'Owner math question');
        $otherQ = $this->makeQuestion($otherTeacher, Question::TYPE_MCQ, 'Other teacher question');

        $ownerReport = QuestionReport::create([
            'user_id' => $student->id,
            'question_id' => $ownerQ->id,
            'category' => 'typo',
            'note' => 'Typo in stem',
            'status' => 'open',
        ]);
        $otherReport = QuestionReport::create([
            'user_id' => $student->id,
            'question_id' => $otherQ->id,
            'category' => 'answer_explanation',
            'note' => 'Wrong rationale',
            'status' => 'open',
        ]);

        // Owner sees only their own report and cannot decide another teacher's report
        $this->actingAs($owner)->getJson(route('home-dashboard.question-reports.index'))
            ->assertOk()
            ->assertJsonPath('counts.open', 1)
            ->assertJsonCount(1, 'reports')
            ->assertJsonPath('reports.0.id', $ownerReport->id);

        $this->actingAs($owner)->patchJson(route('home-dashboard.question-reports.decide', $otherReport), [
            'status' => 'dismissed',
        ])->assertForbidden();

        // Owner resolves their own report
        $this->actingAs($owner)->patchJson(route('home-dashboard.question-reports.decide', $ownerReport), [
            'status' => 'resolved',
        ])->assertOk()
            ->assertJsonPath('status', 'resolved')
            ->assertJsonPath('counts.open', 0)
            ->assertJsonPath('counts.resolved', 1);

        $ownerReport->refresh();
        $this->assertSame($owner->id, $ownerReport->resolved_by);
        $this->assertNotNull($ownerReport->resolved_at);

        // Admin sees all reports across statuses and can dismiss otherTeacher's report
        $this->actingAs($admin)->getJson(route('home-dashboard.question-reports.index', ['status' => 'open']))
            ->assertOk()
            ->assertJsonPath('counts.open', 1)
            ->assertJsonPath('counts.resolved', 1)
            ->assertJsonPath('reports.0.id', $otherReport->id);

        $this->actingAs($admin)->patchJson(route('home-dashboard.question-reports.decide', $otherReport), [
            'status' => 'dismissed',
        ])->assertOk()
            ->assertJsonPath('status', 'dismissed')
            ->assertJsonPath('counts.dismissed', 1);

        // Content Suite renders the Question Reports tab
        $this->actingAs($admin)->get(route('home-dashboard.index'))
            ->assertOk()
            ->assertSee('Question Reports')
            ->assertSee('question-reports-tab', false);
    }

    public function test_commerce_admin_offer_readiness_badges_count_explanations_and_mcq_rationales(): void
    {
        config(['commerce.enabled' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);

        $test = Test::create(['title' => 'Readiness Mock', 'test_type' => Test::TYPE_CUSTOM, 'status' => 'active', 'created_by' => $admin->id]);
        $section = Section::create(['test_id' => $test->id, 'name' => 'Math', 'type' => 'math', 'order' => 1, 'created_by' => $admin->id]);
        $module = Module::create(['section_id' => $section->id, 'module_number' => 1, 'difficulty_level' => Module::DIFFICULTY_STANDARD, 'duration_minutes' => 35, 'total_questions' => 3, 'order' => 1, 'created_by' => $admin->id]);
        $module->sections()->syncWithoutDetaching([$section->id]);

        $mcqFull = $this->makeQuestion($admin, Question::TYPE_MCQ, 'MCQ with full rationales');
        QuestionExplanation::create([
            'question_id' => $mcqFull->id,
            'explanation' => 'Full explanation',
            'rationale_a' => 'A is right',
            'rationale_b' => 'B is wrong',
            'rationale_c' => 'C is wrong',
            'rationale_d' => 'D is wrong',
        ]);
        $mcqPartial = $this->makeQuestion($admin, Question::TYPE_MCQ, 'MCQ with partial rationales');
        QuestionExplanation::create([
            'question_id' => $mcqPartial->id,
            'explanation' => 'Has explanation only',
            'rationale_a' => 'A only',
        ]);
        $spr = $this->makeQuestion($admin, Question::TYPE_SPR, 'SPR question');
        QuestionExplanation::create([
            'question_id' => $spr->id,
            'explanation' => 'SPR explanation',
        ]);

        $module->questions()->attach($mcqFull->id, ['position' => 1]);
        $module->questions()->attach($mcqPartial->id, ['position' => 2]);
        $module->questions()->attach($spr->id, ['position' => 3]);

        CommerceOffer::create(['test_id' => $test->id, 'listed' => false, 'is_free' => false]);

        $this->actingAs($admin)->get(route('commerce.admin', ['section' => 'offers']))
            ->assertOk()
            ->assertSee('3/3 explanations · 1/2 rationales')
            ->assertSee('data-status="warning"', false);

        // Completing the missing rationales flips the badge to paid/complete
        $mcqPartial->explanation()->update([
            'rationale_b' => 'B wrong',
            'rationale_c' => 'C wrong',
            'rationale_d' => 'D wrong',
        ]);

        $this->actingAs($admin)->get(route('commerce.admin', ['section' => 'offers']))
            ->assertOk()
            ->assertSee('3/3 explanations · 2/2 rationales')
            ->assertSee('data-status="complete"', false)
            ->assertDontSee('data-status="warning"', false);
    }

    public function test_queue_health_caches_heartbeat_and_health_strip_renders_states_on_admin_pages(): void
    {
        config(['commerce.enabled' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $student = User::factory()->student()->create();
        $q = $this->makeQuestion($admin);

        // Missing heartbeat shows danger state with non-color screen-reader label
        Cache::forget(QueueHealthCommand::HEARTBEAT_CACHE_KEY);
        $this->actingAs($admin)->get(route('admin.teacher-applications.index'))
            ->assertOk()
            ->assertSee('No heartbeat')
            ->assertSee('Critical:')
            ->assertSee('data-level="danger"', false);

        // Running sat:queue-health populates cache with failed_last_24h
        $this->artisan('sat:queue-health')->assertExitCode(0);
        $cached = Cache::get(QueueHealthCommand::HEARTBEAT_CACHE_KEY);
        $this->assertIsArray($cached);
        $this->assertArrayHasKey('failed_last_24h', $cached);

        // Open report triggers warning pill linking directly to #question-reports
        QuestionReport::create([
            'user_id' => $student->id,
            'question_id' => $q->id,
            'category' => 'typo',
            'status' => 'open',
        ]);

        $this->actingAs($admin)->get(route('commerce.admin'))
            ->assertOk()
            ->assertSee('Just now')
            ->assertSee('Healthy:')
            ->assertSee('Warning:')
            ->assertSee('Open reports')
            ->assertSee('#question-reports', false)
            ->assertSee('data-level="warning"', false);

        // Exact second-level Q4 boundaries for Cron, Queue, and 24h failed
        foreach ([
            ['age' => 300, 'queue' => 60, 'failed' => 0, 'cron' => 'ok', 'q' => 'ok', 'f' => 'ok'],
            ['age' => 301, 'queue' => 120, 'failed' => 2, 'cron' => 'warning', 'q' => 'warning', 'f' => 'warning'],
            ['age' => 900, 'queue' => 240, 'failed' => 4, 'cron' => 'warning', 'q' => 'warning', 'f' => 'warning'],
            ['age' => 901, 'queue' => 241, 'failed' => 5, 'cron' => 'danger', 'q' => 'danger', 'f' => 'danger'],
        ] as $case) {
            Cache::put(QueueHealthCommand::HEARTBEAT_CACHE_KEY, [
                'pending' => 2,
                'oldest_pending_age_s' => $case['queue'],
                'failed_last_24h' => $case['failed'],
                'at' => now()->subSeconds($case['age'])->toIso8601String(),
            ], now()->addHour());

            $strip = collect(QueueHealthCommand::healthStrip())->keyBy('label');
            $this->assertSame($case['cron'], $strip['Cron']['level'], "Cron age {$case['age']}s");
            $this->assertSame($case['q'], $strip['Queue']['level'], "Queue age {$case['queue']}s");
            $this->assertSame($case['f'], $strip['24h failed']['level'], "Failed {$case['failed']}");
            $this->assertSame('warning', $strip['Open reports']['level']);
        }
    }

    public function test_practice_drills_prune_deletes_only_old_in_progress_drills(): void
    {
        $student = User::factory()->student()->create();
        $q = $this->makeQuestion($student);

        $oldAbandoned = PracticeDrill::create([
            'user_id' => $student->id,
            'source' => 'all',
            'question_ids' => [$q->id],
            'answers' => [],
            'correct_count' => 0,
            'total_questions' => 1,
            'status' => 'in_progress',
        ]);
        DB::table('practice_drills')->where('id', $oldAbandoned->id)->update([
            'created_at' => now()->subDays(40),
            'updated_at' => now()->subDays(31),
        ]);

        $recentActive = PracticeDrill::create([
            'user_id' => $student->id,
            'source' => 'all',
            'question_ids' => [$q->id],
            'answers' => [],
            'correct_count' => 0,
            'total_questions' => 1,
            'status' => 'in_progress',
        ]);
        DB::table('practice_drills')->where('id', $recentActive->id)->update([
            'created_at' => now()->subDays(45),
            'updated_at' => now()->subDays(5),
        ]);

        $oldCompleted = PracticeDrill::create([
            'user_id' => $student->id,
            'source' => 'all',
            'question_ids' => [$q->id],
            'answers' => [(string) $q->id => ['answer' => 'A', 'is_correct' => true]],
            'correct_count' => 1,
            'total_questions' => 1,
            'status' => 'completed',
            'completed_at' => now()->subDays(60),
        ]);
        DB::table('practice_drills')->where('id', $oldCompleted->id)->update([
            'created_at' => now()->subDays(60),
            'updated_at' => now()->subDays(60),
        ]);

        $this->artisan('model:prune', ['--model' => [PracticeDrill::class], '--pretend' => true])
            ->expectsOutputToContain('1')
            ->assertExitCode(0);
        $this->assertDatabaseHas('practice_drills', ['id' => $oldAbandoned->id]);

        $this->artisan('model:prune', ['--model' => [PracticeDrill::class]])
            ->assertExitCode(0);

        $this->assertDatabaseMissing('practice_drills', ['id' => $oldAbandoned->id]);
        $this->assertDatabaseHas('practice_drills', ['id' => $recentActive->id]);
        $this->assertDatabaseHas('practice_drills', ['id' => $oldCompleted->id]);
    }
}
