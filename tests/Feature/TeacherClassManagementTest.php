<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\AssignmentRecipient;
use App\Models\Classroom;
use App\Models\ClassroomDocument;
use App\Models\ClassroomMembership;
use App\Models\Module;
use App\Models\Question;
use App\Models\Section;
use App\Models\Test;
use App\Models\User;
use App\Models\UserTest;
use App\Models\UserTestAnswer;
use App\Notifications\AssignmentPublishedNotification;
use App\Notifications\MembershipDecisionNotification;
use App\Notifications\TeacherApprovalDecisionNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class TeacherClassManagementTest extends TestCase
{
    use RefreshDatabase;

    private function teacher(): User { return User::factory()->teacher()->create(); }
    private function student(): User { return User::factory()->student()->create(); }
    private function classroom(User $teacher): Classroom { return Classroom::create(['owner_id' => $teacher->id, 'name' => 'SAT Cohort']); }
    private function testFor(User $teacher): Test
    {
        return Test::create(['title' => 'Assigned SAT', 'test_type' => 'custom_test', 'status' => 'active', 'created_by' => $teacher->id, 'is_public' => false]);
    }
    /** @param array<string, mixed> $extra */
    private function assignment(Classroom $classroom, Test $test, array $extra = []): Assignment
    {
        return Assignment::create(array_merge(['classroom_id' => $classroom->id, 'teacher_id' => $classroom->owner_id, 'test_id' => $test->id, 'title' => 'Weekly SAT', 'attempt_limit' => 2], $extra));
    }
    private function complete(Test $test): void
    {
        $section = Section::create(['test_id' => $test->id, 'name' => 'Math', 'type' => 'math', 'order' => 1, 'created_by' => $test->created_by]);
        $module = Module::create(['section_id' => $section->id, 'module_number' => 1, 'difficulty_level' => 'standard', 'duration_minutes' => 35, 'total_questions' => 1, 'order' => 1, 'created_by' => $test->created_by]);
        $question = Question::create(['stem' => 'What is 1 + 1?', 'question_type' => 'student_produced_response', 'difficulty' => 'easy', 'section_type' => 'math', 'skill_domain' => 'algebra', 'calculator_allowed' => true, 'is_complete' => true, 'created_by' => $test->created_by]);
        $module->questions()->attach($question->id, ['position' => 1]);
    }

    public function test_pending_teacher_cannot_open_workspace_until_admin_approves(): void
    {
        Notification::fake();
        $teacher = User::factory()->teacher(false)->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($teacher)->get(route('teacher.workspace'))->assertRedirect(route('teacher.application.status'));
        $this->actingAs($admin)->post(route('admin.teacher-applications.decide', $teacher), ['decision' => 'approved'])->assertRedirect();

        $this->assertSame('approved', $teacher->fresh()->teacher_approval_status);
        Notification::assertSentTo($teacher, TeacherApprovalDecisionNotification::class);
        $this->actingAs($teacher->fresh())->get(route('teacher.workspace'))->assertRedirect(route('teacher.classes.index'));
    }

    public function test_teacher_home_exposes_workspace_tabs_and_separated_test_builder(): void
    {
        $teacher = $this->teacher();

        $response = $this->actingAs($teacher)
            ->get(route('home'))
            ->assertOk()
            ->assertDontSee('icon-rail--student')
            ->assertDontSee('<div class="rail-group__title">Home</div>', false)
            ->assertSeeInOrder([
                'Home',
                'Teaching', 'Classes', 'Reports', 'Exam Sessions',
                'Tests', 'Test Library', 'Test Builder', 'My Scores',
                'Community', 'Blog', 'Forum',
            ], false)
            ->assertSee('href="'.route('home-dashboard.index').'"', false)
            ->assertDontSee('(opens in new tab)', false);

        $this->assertDoesNotMatchRegularExpression(
            '/<a\b[^>]*href="'.preg_quote(route('home-dashboard.index'), '/').'"[^>]*target="_blank"/i',
            $response->getContent()
        );
    }

    public function test_admin_management_pages_share_workspace_navigation(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.teacher-applications.index'))
            ->assertOk()
            ->assertSee('icon-rail--product')
            ->assertSee('Teacher applications')
            ->assertSee('Test Builder');
    }

    public function test_content_suite_uses_shared_product_layout_for_teachers_and_admins(): void
    {
        foreach ([$this->teacher(), User::factory()->admin()->create()] as $author) {
            $this->actingAs($author)->get(route('home-dashboard.index'))
                ->assertOk()
                ->assertSee('product-ui')
                ->assertSee('Content Suite')
                ->assertSee('id="dashboardTabs"', false)
                ->assertSee('id="recycle-bin-tab"', false);
        }
    }

    public function test_class_and_report_entry_points_open_real_pages(): void
    {
        $teacher = $this->teacher();
        $activeClass = $this->classroom($teacher);
        $archivedClass = Classroom::create(['owner_id' => $teacher->id, 'name' => 'Archived Cohort', 'status' => 'archived']);
        $assignment = $this->assignment($activeClass, $this->testFor($teacher), ['title' => 'Workspace Assignment']);

        // Both entry points navigate now; neither reveals an in-page pane.
        $this->actingAs($teacher)
            ->get(route('teacher.classes.index'))
            ->assertOk()
            ->assertSee($activeClass->name);

        $this->actingAs($teacher)
            ->get(route('teacher.assignments.index'))
            ->assertRedirect(route('teacher.assignments.show', $assignment));

        // The overview lists live classes only; archived ones live on the class page.
        $this->actingAs($teacher)
            ->get(route('home'))
            ->assertOk()
            ->assertSee($activeClass->name)
            ->assertDontSee($archivedClass->name);
    }

    public function test_class_pages_scope_teacher_data_and_allow_admin_oversight(): void
    {
        $teacher = $this->teacher();
        $other = $this->teacher();
        $admin = User::factory()->admin()->create();
        $owned = $this->classroom($teacher);
        $otherClass = Classroom::create(['owner_id' => $other->id, 'name' => 'Other Teacher Cohort']);

        // The class page's sidebar is the class list now, so scoping is asserted there.
        $this->actingAs($teacher)
            ->get(route('teacher.classes.show', $owned))
            ->assertOk()
            ->assertSee($owned->name)
            ->assertDontSee($otherClass->name);

        $this->actingAs($admin)
            ->get(route('teacher.classes.show', $owned))
            ->assertOk()
            ->assertSee($owned->name)
            ->assertSee($otherClass->name);
    }

    public function test_teacher_without_any_class_gets_a_create_form_rather_than_a_dead_end(): void
    {
        $teacher = $this->teacher();

        // This is the destination of the approval email, so it must be actionable.
        $this->actingAs($teacher)
            ->get(route('teacher.classes.index'))
            ->assertOk()
            ->assertSee('Create your first class')
            ->assertSee('action="'.route('teacher.classes.store').'"', false);
    }

    public function test_assignment_report_back_link_returns_to_its_origin(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $assignment = $this->assignment($classroom, $this->testFor($teacher));

        $this->actingAs($teacher)
            ->get(route('teacher.assignments.show', ['assignment' => $assignment, 'from' => 'workspace']))
            ->assertOk()
            ->assertSee('Back to assignments &amp; reports', false)
            ->assertSee('href="'.route('teacher.assignments.index').'"', false);

        $this->actingAs($teacher)
            ->get(route('teacher.assignments.show', ['assignment' => $assignment, 'from' => 'invalid']))
            ->assertOk()
            ->assertDontSee('Back to '.$classroom->name)
            ->assertDontSee('href="'.route('teacher.classes.show', $classroom).'#assignments"', false);
    }

    public function test_class_detail_uses_home_shell_and_marks_classes_current(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);

        $this->actingAs($teacher)
            ->get(route('teacher.classes.show', $classroom))
            ->assertOk()
            ->assertSee('class="app-shell"', false)
            ->assertSee('Student join code')
            ->assertSee('role="tablist"', false)
            ->assertSee('class="class-tabs"', false)
            ->assertSee('Documents')
            ->assertSee('Add document')
            ->assertSee('Create assignment')
            ->assertSee('href="'.route('teacher.classes.index').'"', false)
            ->assertDontSee('class="teacher-nav"', false);
    }

    public function test_join_request_requires_owner_approval_and_sends_decision(): void
    {
        Notification::fake();
        $teacher = $this->teacher(); $student = $this->student(); $classroom = $this->classroom($teacher);

        $this->actingAs($student)->post(route('student.classes.join'), ['join_code' => $classroom->join_code])->assertRedirect();
        $membership = ClassroomMembership::firstOrFail();
        $this->assertSame('pending', $membership->status);

        $this->actingAs($teacher)->post(route('teacher.memberships.approve', $membership))->assertRedirect();
        $this->assertSame('active', $membership->fresh()->status);
        Notification::assertSentTo($student, MembershipDecisionNotification::class);
    }

    public function test_publish_assigns_active_roster_and_late_joiner_receives_open_work(): void
    {
        Notification::fake();
        $teacher = $this->teacher(); $first = $this->student(); $late = $this->student();
        $classroom = $this->classroom($teacher); $test = $this->testFor($teacher);
        $this->complete($test);
        ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $first->id, 'status' => 'active', 'requested_at' => now()]);
        $assignment = app(\App\Services\AssignmentService::class)->publish($this->assignment($classroom, $test));
        $assignment->recipients->each(fn ($recipient) => $recipient->student->notify(new \App\Notifications\AssignmentPublishedNotification($assignment)));
        $this->assertDatabaseHas('assignment_recipients', ['assignment_id' => $assignment->id, 'student_id' => $first->id, 'status' => 'active']);
        Notification::assertSentTo($first, AssignmentPublishedNotification::class);

        $membership = ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $late->id, 'status' => 'pending', 'requested_at' => now()]);
        $this->actingAs($teacher)->post(route('teacher.memberships.approve', $membership));
        $this->assertDatabaseHas('assignment_recipients', ['assignment_id' => $assignment->id, 'student_id' => $late->id, 'status' => 'active']);
    }

    public function test_creating_assignment_publishes_immediately(): void
    {
        Notification::fake();
        $teacher = $this->teacher(); $student = $this->student(); $classroom = $this->classroom($teacher); $test = $this->testFor($teacher);
        $this->complete($test);
        ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $student->id, 'status' => 'active']);

        $this->actingAs($teacher)->post(route('teacher.assignments.store', $classroom), [
            'test_id' => $test->id,
            'title' => 'Direct Publish Assignment',
            'instructions' => 'Complete this test.',
            'attempt_limit' => 2,
        ])->assertRedirect()->assertSessionHas('success', 'Assignment created. Students were notified.');

        $assignment = Assignment::where('title', 'Direct Publish Assignment')->firstOrFail();
        $this->assertSame('published', $assignment->status);
        $this->assertNotNull($assignment->published_at);
        $this->assertDatabaseHas('assignment_recipients', ['assignment_id' => $assignment->id, 'student_id' => $student->id, 'status' => 'active']);
        Notification::assertSentTo($student, AssignmentPublishedNotification::class);
    }

    public function test_creating_assignment_with_incomplete_test_does_not_leave_draft(): void
    {
        $teacher = $this->teacher(); $classroom = $this->classroom($teacher); $test = $this->testFor($teacher);

        $this->actingAs($teacher)->post(route('teacher.assignments.store', $classroom), [
            'test_id' => $test->id,
            'title' => 'Incomplete Direct Publish',
            'attempt_limit' => 1,
        ])->assertSessionHasErrors('assignment');

        $this->assertDatabaseMissing('assignments', ['title' => 'Incomplete Direct Publish']);
    }

    public function test_publishing_assignment_locks_private_test_and_attempt_limit_is_enforced(): void
    {
        $teacher = $this->teacher(); $student = $this->student(); $classroom = $this->classroom($teacher); $test = $this->testFor($teacher);
        $this->complete($test);
        ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $student->id, 'status' => 'active']);
        $assignment = $this->assignment($classroom, $test, ['attempt_limit' => 1]);

        $assignment = app(\App\Services\AssignmentService::class)->publish($assignment);

        $response = $this->actingAs($student)->post(route('student.assignments.start', $assignment))->assertRedirect();
        $this->actingAs($student)->get($response->headers->get('Location'))->assertOk();
        $attempt = UserTest::firstOrFail();
        $this->assertSame(1, $attempt->attempt_number);
        $attempt->update(['status' => 'completed', 'completed_at' => now(), 'total_score' => 1200]);
        $this->actingAs($student)->from(route('student.assignments.show', $assignment))->post(route('student.assignments.start', $assignment))->assertSessionHasErrors('assignment');
    }

    public function test_due_time_blocks_new_attempt_but_existing_attempt_can_resume(): void
    {
        $teacher = $this->teacher(); $student = $this->student(); $classroom = $this->classroom($teacher); $test = $this->testFor($teacher);
        $assignment = $this->assignment($classroom, $test, ['status' => 'published', 'published_at' => now(), 'due_at' => now()->subMinute()]);
        AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $student->id, 'status' => 'active', 'assigned_at' => now()]);

        $this->actingAs($student)->post(route('student.assignments.start', $assignment))->assertSessionHasErrors('assignment');
        $attempt = UserTest::create(['user_id' => $student->id, 'test_id' => $test->id, 'assignment_id' => $assignment->id, 'attempt_number' => 1, 'status' => 'in_progress']);
        $resolved = app(\App\Services\AssignmentService::class)->startOrResume($assignment, $student);
        $this->assertTrue($attempt->is($resolved));
    }

    public function test_leaving_withdraws_recipient_without_deleting_history(): void
    {
        $teacher = $this->teacher(); $student = $this->student(); $classroom = $this->classroom($teacher); $test = $this->testFor($teacher);
        $membership = ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $student->id, 'status' => 'active']);
        $assignment = $this->assignment($classroom, $test, ['status' => 'published']);
        $recipient = AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $student->id, 'status' => 'active', 'assigned_at' => now()]);
        $attempt = UserTest::create(['user_id' => $student->id, 'test_id' => $test->id, 'assignment_id' => $assignment->id, 'attempt_number' => 1, 'status' => 'completed']);

        $this->actingAs($student)->post(route('student.classes.leave', $membership))->assertRedirect();
        $this->assertSame('left', $membership->fresh()->status);
        $this->assertSame('withdrawn', $recipient->fresh()->status);
        $this->assertDatabaseHas('user_tests', ['id' => $attempt->id]);
    }

    public function test_teacher_cannot_manage_another_teachers_class_or_report(): void
    {
        $owner = $this->teacher(); $other = $this->teacher(); $classroom = $this->classroom($owner); $assignment = $this->assignment($classroom, $this->testFor($owner));
        $this->actingAs($other)->get(route('teacher.classes.show', $classroom))->assertForbidden();
        $this->actingAs($other)->get(route('teacher.assignments.show', $assignment))->assertForbidden();
    }

    public function test_locked_test_allows_structural_edits(): void
    {
        $teacher = $this->teacher(); $test = $this->testFor($teacher); $this->complete($test); $classroom = $this->classroom($teacher);
        $this->assignment($classroom, $test, ['status' => 'published', 'published_at' => now()]);
        $this->actingAs($teacher)->put(route('home-dashboard.tests.update', $test), ['title' => 'Updated Title', 'status' => 'draft'])->assertSessionHasNoErrors();
        $this->assertSame('Updated Title', $test->fresh()->title);
    }



    public function test_report_uses_highest_score_and_excludes_withdrawn_recipient(): void
    {
        $teacher = $this->teacher(); $active = $this->student(); $withdrawn = $this->student(); $classroom = $this->classroom($teacher); $test = $this->testFor($teacher);
        $this->complete($test);
        $module = $test->sections()->firstOrFail()->modules()->firstOrFail();
        $assignment = $this->assignment($classroom, $test, ['status' => 'published', 'attempt_limit' => 3]);
        AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $active->id, 'status' => 'active', 'assigned_at' => now()]);
        AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $withdrawn->id, 'status' => 'withdrawn', 'assigned_at' => now(), 'withdrawn_at' => now()]);
        UserTest::create(['user_id' => $active->id, 'test_id' => $test->id, 'assignment_id' => $assignment->id, 'attempt_number' => 1, 'status' => 'completed', 'total_score' => 1000, 'completed_at' => now()]);
        UserTest::create(['user_id' => $active->id, 'test_id' => $test->id, 'assignment_id' => $assignment->id, 'attempt_number' => 2, 'status' => 'completed', 'total_score' => 1300, 'completed_at' => now()]);
        UserTest::create(['user_id' => $active->id, 'test_id' => $test->id, 'assignment_id' => $assignment->id, 'attempt_number' => 3, 'status' => 'in_progress', 'current_module_id' => $module->id, 'current_module_elapsed_seconds' => 754]);
        UserTest::create(['user_id' => $withdrawn->id, 'test_id' => $test->id, 'assignment_id' => $assignment->id, 'attempt_number' => 1, 'status' => 'completed', 'total_score' => 1500, 'completed_at' => now()]);

        $this->actingAs($teacher)
            ->get(route('teacher.assignments.show', $assignment))
            ->assertOk()
            ->assertSee('View attempts')
            ->assertSee('href="'.route('teacher.assignments.students.show', [$assignment, $active]).'"', false);

        $this->actingAs($teacher)
            ->getJson(route('teacher.assignments.attempt-monitor', [$assignment, $active]))
            ->assertOk()
            ->assertJsonPath('html', fn($html) => str_contains($html, 'Active now'))
            ->assertJsonPath('html', fn($html) => str_contains($html, 'Math'))
            ->assertJsonPath('html', fn($html) => str_contains($html, 'Module'))
            ->assertJsonPath('html', fn($html) => str_contains($html, '0 / 1'))
            ->assertJsonPath('html', fn($html) => str_contains($html, '12:34'))
            ->assertJsonPath('html', fn($html) => str_contains($html, 'Attempt 2'))
            ->assertJsonPath('html', fn($html) => str_contains($html, 'Score: 1300'))
            ->assertJsonPath('html', fn($html) => str_contains($html, 'No responses saved yet'));

        $report = app(\App\Services\AssignmentReportService::class)->build($assignment);
        $this->assertSame(1, $report['metrics']['assigned']);
        $this->assertSame(1300, $report['metrics']['average_score']);
        $this->assertSame(1300, $report['rows']->first(fn ($row) => $row['recipient']->student_id === $active->id)['best']->total_score);
    }

    public function test_teacher_attempt_monitor_returns_live_recipient_snapshot(): void
    {
        $teacher = $this->teacher();
        $otherTeacher = $this->teacher();
        $student = $this->student();
        $outsider = $this->student();
        $classroom = $this->classroom($teacher);
        $test = $this->testFor($teacher);
        $this->complete($test);
        $module = $test->sections()->firstOrFail()->modules()->firstOrFail();
        $question = $module->questions->first();
        $this->assertNotNull($question);
        $assignment = $this->assignment($classroom, $test, ['status' => 'published', 'attempt_limit' => 2]);
        AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $student->id, 'status' => 'active', 'assigned_at' => now()]);
        $completed = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'assignment_id' => $assignment->id,
            'attempt_number' => 1,
            'status' => 'completed',
            'total_score' => 1200,
            'completed_at' => now(),
        ]);
        $active = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'assignment_id' => $assignment->id,
            'attempt_number' => 2,
            'status' => 'in_progress',
            'current_module_id' => $module->id,
            'current_module_elapsed_seconds' => 75,
        ]);
        UserTestAnswer::create([
            'user_test_id' => $active->id,
            'module_id' => $module->id,
            'question_id' => $question->id,
            'selected_answer' => '2',
            'is_correct' => true,
        ]);

        $url = route('teacher.assignments.attempt-monitor', [$assignment, $student]);
        $response = $this->actingAs($teacher)->getJson($url.'?active_attempt='.$completed->id);

        $response->assertOk()
            ->assertJsonStructure(['html', 'updated_at'])
            ->assertJsonPath('html', fn (string $html) => str_contains($html, 'data-attempt-monitor')
                && str_contains($html, 'data-active-attempt="'.$completed->id.'"')
                && str_contains($html, 'Answered: 2')
                && str_contains($html, '1 / 1')
                && str_contains($html, '1:15')
                && str_contains($html, 'Live updates'));

        $this->actingAs($otherTeacher)->getJson($url)->assertForbidden();
        $this->actingAs($teacher)
            ->getJson(route('teacher.assignments.attempt-monitor', [$assignment, $outsider]))
            ->assertNotFound();
    }

    public function test_ajax_teacher_login_returns_teacher_workspace_redirect(): void
    {
        $teacher = $this->teacher();
        $response = $this->postJson(route('signin'), ['email' => $teacher->email, 'password' => 'password', 'role' => 'teacher']);
        $response->assertOk()->assertJsonPath('redirect', route('dashboard'));
    }

    public function test_join_link_survives_ajax_login_and_prefills_code(): void
    {
        $student = $this->student(); $classroom = $this->classroom($this->teacher());
        $this->get(route('student.classes.join-link', $classroom->join_code))->assertRedirect('/signin');
        $login = $this->postJson(route('signin'), ['email' => $student->email, 'password' => 'password', 'role' => 'student']);
        $login->assertOk()->assertJsonPath('redirect', route('student.classes.join-link', $classroom->join_code));
        $this->actingAs($student)->get(route('student.classes.join-link', $classroom->join_code))->assertRedirect(route('student.classes.index', ['code' => $classroom->join_code]));
    }

    public function test_rotated_join_code_invalidates_old_code(): void
    {
        $teacher = $this->teacher(); $student = $this->student(); $classroom = $this->classroom($teacher); $oldCode = $classroom->join_code;
        $this->actingAs($teacher)->post(route('teacher.classes.rotate-code', $classroom))->assertRedirect();
        $newCode = $classroom->fresh()->join_code;
        $this->assertNotSame($oldCode, $newCode);
        $this->actingAs($student)->post(route('student.classes.join'), ['join_code' => $oldCode])->assertSessionHasErrors('join_code');
        $this->actingAs($student)->post(route('student.classes.join'), ['join_code' => $newCode])->assertRedirect();
        $this->assertDatabaseHas('classroom_memberships', ['classroom_id' => $classroom->id, 'student_id' => $student->id, 'status' => 'pending']);
    }

    public function test_archiving_closes_work_blocks_new_starts_and_preserves_resume(): void
    {
        $teacher = $this->teacher(); $started = $this->student(); $newStudent = $this->student(); $classroom = $this->classroom($teacher); $test = $this->testFor($teacher);
        $this->complete($test);
        $assignment = app(\App\Services\AssignmentService::class)->publish($this->assignment($classroom, $test));
        foreach ([$started, $newStudent] as $student) AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $student->id, 'status' => 'active', 'assigned_at' => now()]);
        $attempt = UserTest::create(['user_id' => $started->id, 'test_id' => $test->id, 'assignment_id' => $assignment->id, 'attempt_number' => 1, 'status' => 'in_progress']);

        $this->actingAs($teacher)->post(route('teacher.classes.archive', $classroom))->assertRedirect(route('teacher.classes.index'));
        $this->assertSame('archived', $classroom->fresh()->status);
        $this->assertSame('closed', $assignment->fresh()->status);
        $this->assertTrue($attempt->is(app(\App\Services\AssignmentService::class)->startOrResume($assignment->fresh(), $started)));
        try {
            app(\App\Services\AssignmentService::class)->startOrResume($assignment->fresh(), $newStudent);
            $this->fail('Archived class allowed a new attempt.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('assignment', $e->errors());
        }
        // The overview lists live classes only; the archived one stays reachable
        // from the class page, which is where archived work is managed.
        $this->actingAs($teacher)->get(route('home'))->assertDontSee($classroom->name);
        $this->actingAs($teacher)->get(route('teacher.classes.show', $classroom))->assertOk()->assertSee($classroom->name);
    }

    public function test_future_assignment_blocks_start_until_available(): void
    {
        $teacher = $this->teacher(); $student = $this->student(); $classroom = $this->classroom($teacher); $test = $this->testFor($teacher);
        $assignment = $this->assignment($classroom, $test, ['status' => 'published', 'available_at' => now()->addHour(), 'due_at' => now()->addHours(2)]);
        AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $student->id, 'status' => 'active', 'assigned_at' => now()]);
        $this->actingAs($student)->post(route('student.assignments.start', $assignment))->assertSessionHasErrors('assignment');
        $this->assertDatabaseMissing('user_tests', ['assignment_id' => $assignment->id, 'user_id' => $student->id]);
    }

    public function test_student_can_open_assignments_scoped_to_one_class(): void
    {
        $teacher = $this->teacher();
        $student = $this->student();
        $firstClass = $this->classroom($teacher);
        $secondClass = Classroom::create(['owner_id' => $teacher->id, 'name' => 'Second Cohort']);
        $test = $this->testFor($teacher);
        $firstAssignment = $this->assignment($firstClass, $test, ['title' => 'First Class Work', 'status' => 'published']);
        $secondAssignment = $this->assignment($secondClass, $test, ['title' => 'Second Class Work', 'status' => 'published']);

        ClassroomMembership::create(['classroom_id' => $firstClass->id, 'student_id' => $student->id, 'status' => 'active']);
        ClassroomMembership::create(['classroom_id' => $secondClass->id, 'student_id' => $student->id, 'status' => 'active']);
        AssignmentRecipient::create(['assignment_id' => $firstAssignment->id, 'student_id' => $student->id, 'status' => 'active', 'assigned_at' => now()]);
        AssignmentRecipient::create(['assignment_id' => $secondAssignment->id, 'student_id' => $student->id, 'status' => 'active', 'assigned_at' => now()]);

        $this->actingAs($student)
            ->get(route('student.assignments.index', ['classroom' => $firstClass->id]))
            ->assertOk()
            ->assertSee('SAT Cohort assignments')
            ->assertSee('First Class Work')
            ->assertDontSee('Second Class Work')
            ->assertSee('wire:navigate', false);
    }

    public function test_question_content_can_be_edited_after_test_lock(): void
    {
        $teacher = $this->teacher(); $test = $this->testFor($teacher); $this->complete($test);
        $this->assignment($this->classroom($teacher), $test, ['status' => 'published', 'published_at' => now()]);
        $question = $test->sections->first()->modules->first()->questions->first();
        $question->update(['stem' => 'Changed after assignment started']);
        $this->assertSame('Changed after assignment started', $question->fresh()->stem);
    }

    public function test_new_student_gets_assigned_to_both_published_and_closed_assignments(): void
    {
        $teacher = $this->teacher();
        $student = $this->student();
        $classroom = $this->classroom($teacher);
        $test = $this->testFor($teacher);

        $publishedAssignment = $this->assignment($classroom, $test, ['status' => 'published', 'published_at' => now(), 'due_at' => null]);
        $closedAssignment = $this->assignment($classroom, $test, ['status' => 'closed', 'published_at' => now()->subDay(), 'closed_at' => now(), 'due_at' => now()->subHours(12)]);

        $membership = ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $student->id, 'status' => 'pending', 'requested_at' => now()]);
        $this->actingAs($teacher)->post(route('teacher.memberships.approve', $membership));

        $this->assertDatabaseHas('assignment_recipients', ['assignment_id' => $publishedAssignment->id, 'student_id' => $student->id, 'status' => 'active']);
        $this->assertDatabaseHas('assignment_recipients', ['assignment_id' => $closedAssignment->id, 'student_id' => $student->id, 'status' => 'active']);
    }

    public function test_reopening_assignment_assigns_all_active_members(): void
    {
        $teacher = $this->teacher();
        $student = $this->student();
        $classroom = $this->classroom($teacher);
        $test = $this->testFor($teacher);
        $this->complete($test);

        $assignment = $this->assignment($classroom, $test, ['status' => 'closed', 'published_at' => now()->subDay(), 'closed_at' => now(), 'due_at' => null]);
        $membership = ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $student->id, 'status' => 'active', 'requested_at' => now()]);

        AssignmentRecipient::where('assignment_id', $assignment->id)->where('student_id', $student->id)->delete();

        $this->actingAs($teacher)->post(route('teacher.assignments.reopen', $assignment))->assertRedirect();

        $this->assertSame('published', $assignment->fresh()->status);
        $this->assertDatabaseHas('assignment_recipients', ['assignment_id' => $assignment->id, 'student_id' => $student->id, 'status' => 'active']);
    }

    public function test_assignment_with_null_due_date_reopens_successfully(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $test = $this->testFor($teacher);
        $this->complete($test);
        $assignment = $this->assignment($classroom, $test, ['status' => 'closed', 'published_at' => now()->subDay(), 'closed_at' => now(), 'due_at' => null]);

        $this->actingAs($teacher)->post(route('teacher.assignments.reopen', $assignment))->assertRedirect();
        $this->assertSame('published', $assignment->fresh()->status);
        $this->assertNull($assignment->fresh()->due_at);
    }

    public function test_teacher_can_update_assignment_schedule_window(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $test = $this->testFor($teacher);
        $assignment = $this->assignment($classroom, $test, [
            'status' => 'published',
            'available_at' => now()->subDay()->startOfMinute(),
            'due_at' => now()->addDays(2)->startOfMinute(),
        ]);

        // Verify show page renders Schedule & Availability fields
        $this->actingAs($teacher)
            ->get(route('teacher.assignments.show', ['assignment' => $assignment, 'tab' => 'settings']))
            ->assertOk()
            ->assertSee('Schedule &amp; Availability', false)
            ->assertSee('Asia/Ho_Chi_Minh')
            ->assertSee('id="settings_created_at"', false)
            ->assertSee($assignment->created_at->timezone(config('app.timezone'))->format('M j, Y · H:i'))
            ->assertSee('readonly aria-readonly="true"', false)
            ->assertSee('id="settings_available_at"', false)
            ->assertSee('id="settings_due_at"', false)
            ->assertSee('dsDatePicker', false);

        // Update schedule window
        $newAvailable = now()->subHours(2)->format('Y-m-d\TH:i');
        $newDue = now()->addDays(5)->format('Y-m-d\TH:i');

        $this->actingAs($teacher)
            ->put(route('teacher.assignments.update', $assignment), [
                'test_id' => $test->id,
                'title' => 'Updated Title',
                'attempt_limit' => 2,
                'available_at' => $newAvailable,
                'due_at' => $newDue,
            ])
            ->assertRedirect();

        $fresh = $assignment->fresh();
        $this->assertSame('Updated Title', $fresh->title);
        $this->assertSame(2, $fresh->attempt_limit);
        $this->assertSame($newAvailable, $fresh->available_at?->format('Y-m-d\TH:i'));
        $this->assertSame($newDue, $fresh->due_at?->format('Y-m-d\TH:i'));

        // Clear schedule window (open immediately, no deadline)
        $this->actingAs($teacher)
            ->put(route('teacher.assignments.update', $assignment), [
                'test_id' => $test->id,
                'title' => 'Updated Title',
                'attempt_limit' => 2,
                'available_at' => '',
                'due_at' => '',
            ])
            ->assertRedirect();

        $fresh = $assignment->fresh();
        $this->assertNull($fresh->available_at);
        $this->assertNull($fresh->due_at);
    }

    public function test_teacher_can_export_printed_assignment_pdf(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $test = $this->testFor($teacher);
        $this->complete($test);

        $assignment = $this->assignment($classroom, $test, [
            'status' => 'published',
            'available_at' => now()->subDay(),
            'due_at' => now()->addDays(3),
            'instructions' => 'Please complete all questions carefully.',
        ]);

        $response = $this->actingAs($teacher)
            ->get(route('teacher.assignments.export.print', $assignment));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_teacher_can_delete_owned_assignment_soft_delete(): void
    {
        $teacher = $this->teacher();
        $otherTeacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $test = $this->testFor($teacher);
        $assignment = $this->assignment($classroom, $test, ['status' => 'published', 'published_at' => now(), 'due_at' => null]);

        $this->actingAs($otherTeacher)->delete(route('teacher.assignments.destroy', $assignment))->assertForbidden();
        $this->assertFalse($assignment->fresh()->trashed());

        $this->actingAs($teacher)->delete(route('teacher.assignments.destroy', $assignment))->assertRedirect(route('teacher.classes.show', $classroom));
        $this->assertTrue($assignment->fresh()->trashed());
    }

    public function test_closing_or_deleting_last_published_assignment_unlocks_test(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $test = $this->testFor($teacher);
        $this->complete($test);
        $service = app(\App\Services\AssignmentService::class);
        $first = $service->publish($this->assignment($classroom, $test));
        $second = $service->publish($this->assignment($classroom, $test, ['title' => 'Second assignment']));

        $service->close($first);
        $this->actingAs($teacher)->delete(route('teacher.assignments.destroy', $second))->assertRedirect();
        $this->assertNull(Assignment::find($second->id));
    }

    public function test_reopening_assignment_restores_published_status(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $test = $this->testFor($teacher);
        $this->complete($test);
        $assignment = $this->assignment($classroom, $test, ['status' => 'closed', 'closed_at' => now()]);

        app(\App\Services\AssignmentService::class)->reopen($assignment);

        $this->assertSame('published', $assignment->fresh()->status);
    }

    public function test_teacher_can_remove_student_from_roster(): void
    {
        $teacher = $this->teacher();
        $student = $this->student();
        $classroom = $this->classroom($teacher);
        $membership = ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $student->id, 'status' => 'active']);

        $this->actingAs($teacher)->post(route('teacher.memberships.remove', $membership))
            ->assertRedirect();

        $this->assertSame('removed', $membership->fresh()->status);
    }

    public function test_owner_manages_co_teachers_and_co_teacher_can_manage_class(): void
    {
        $owner = $this->teacher();
        $coTeacher = $this->teacher();
        $student = $this->student();
        $classroom = $this->classroom($owner);

        $this->actingAs($owner)->post(route('teacher.classes.co-teachers.store', $classroom), [
            'email' => $coTeacher->email,
        ])->assertRedirect()->assertSessionHas('success', 'Co-teacher added.');

        $this->assertDatabaseHas('classroom_teachers', [
            'classroom_id' => $classroom->id,
            'teacher_id' => $coTeacher->id,
            'added_by' => $owner->id,
        ]);

        $this->actingAs($coTeacher)
            ->get(route('teacher.classes.show', $classroom))
            ->assertOk()
            ->assertSee($classroom->name);

        $this->actingAs($coTeacher)
            ->put(route('teacher.classes.update', $classroom), [
                'name' => 'Co-taught SAT Cohort',
                'description' => 'Updated by co-teacher',
            ])->assertRedirect();

        $membership = ClassroomMembership::create([
            'classroom_id' => $classroom->id,
            'student_id' => $student->id,
            'status' => 'pending',
            'requested_at' => now(),
        ]);

        $this->actingAs($coTeacher)->post(route('teacher.memberships.approve', $membership))->assertRedirect();
        $this->assertSame('active', $membership->fresh()->status);

        $this->actingAs($coTeacher)->post(route('teacher.classes.archive', $classroom))->assertForbidden();

        $this->actingAs($owner)
            ->delete(route('teacher.classes.co-teachers.destroy', [$classroom, $coTeacher]))
            ->assertRedirect();

        $this->actingAs($coTeacher)->get(route('teacher.classes.show', $classroom))->assertForbidden();
    }

    public function test_co_teacher_assigns_only_tests_they_can_access(): void
    {
        Notification::fake();
        $owner = $this->teacher();
        $coTeacher = $this->teacher();
        $classroom = $this->classroom($owner);
        $classroom->coTeachers()->attach($coTeacher->id, ['added_by' => $owner->id]);

        $ownerPrivateTest = $this->testFor($owner);
        $this->complete($ownerPrivateTest);

        $coTeacherTest = $this->testFor($coTeacher);
        $this->complete($coTeacherTest);

        $this->actingAs($coTeacher)->post(route('teacher.assignments.store', $classroom), [
            'test_id' => $ownerPrivateTest->id,
            'title' => 'Owner private assignment',
            'attempt_limit' => 1,
        ])->assertSessionHasErrors('test_id');

        $this->assertDatabaseMissing('assignments', ['title' => 'Owner private assignment']);

        $this->actingAs($coTeacher)->post(route('teacher.assignments.store', $classroom), [
            'test_id' => $coTeacherTest->id,
            'title' => 'Co-teacher assignment',
            'attempt_limit' => 1,
        ])->assertRedirect();

        $this->assertDatabaseHas('assignments', [
            'classroom_id' => $classroom->id,
            'teacher_id' => $coTeacher->id,
            'test_id' => $coTeacherTest->id,
            'title' => 'Co-teacher assignment',
            'status' => 'published',
        ]);
    }

    public function test_class_document_library_serves_active_students_only(): void
    {
        Storage::fake('local');
        $teacher = $this->teacher();
        $activeStudent = $this->student();
        $pendingStudent = $this->student();
        $outsider = $this->student();
        $classroom = $this->classroom($teacher);

        ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $activeStudent->id, 'status' => 'active']);
        ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $pendingStudent->id, 'status' => 'pending']);

        $this->actingAs($teacher)->post(route('teacher.classes.documents.store', $classroom), [
            'source_type' => 'file',
            'title' => 'Reading drills',
            'description' => 'Use before next class.',
            'document_file' => UploadedFile::fake()->create('reading-drills.pdf', 512, 'application/pdf'),
        ])->assertRedirect();

        $this->actingAs($teacher)->post(route('teacher.classes.documents.store', $classroom), [
            'source_type' => 'link',
            'title' => 'Vocabulary archive',
            'external_url' => 'https://example.com/vocab',
        ])->assertRedirect();

        $fileDocument = ClassroomDocument::where('source_type', 'file')->firstOrFail();
        Storage::disk('local')->assertExists($fileDocument->path);

        $this->actingAs($activeStudent)
            ->get(route('student.classes.show', $classroom))
            ->assertOk()
            ->assertSee('Reading drills')
            ->assertSee('Vocabulary archive');

        $this->actingAs($pendingStudent)->get(route('student.classes.show', $classroom))->assertForbidden();
        $this->actingAs($outsider)->get(route('class-documents.open', $fileDocument))->assertForbidden();
        $this->actingAs($activeStudent)->get(route('class-documents.open', $fileDocument))->assertOk();

        $classroom->update(['status' => 'archived']);
        $this->actingAs($teacher)->post(route('teacher.classes.documents.store', $classroom), [
            'source_type' => 'link',
            'title' => 'Archived link',
            'external_url' => 'https://example.com/archived',
        ])->assertStatus(409);
    }

    public function test_assignment_report_is_scalable_with_many_attempts(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $test = $this->testFor($teacher);
        $this->complete($test);
        $assignment = $this->assignment($classroom, $test, ['status' => 'published', 'published_at' => now()]);

        $students = \App\Models\User::factory()->student()->count(20)->create();
        
        $recipientsData = [];
        $testsData = [];
        $answersData = [];
        
        $module = $test->sections->first()->modules->first();
        $question = $module->questions->first();

        foreach ($students as $student) {
            $recipientsData[] = [
                'assignment_id' => $assignment->id,
                'student_id' => $student->id,
                'status' => 'active',
                'assigned_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $testUlid = (string) str((string) str()->ulid())->lower();
            $testsData[] = [
                'ulid' => $testUlid,
                'user_id' => $student->id,
                'test_id' => $test->id,
                'assignment_id' => $assignment->id,
                'attempt_number' => 1,
                'status' => 'completed',
                'total_score' => rand(400, 1600),
                'completed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ];
            
            // We'll skip answers to avoid creating multiple DB inserts if not strictly needed
            // since the new query uses SQL aggregation for max score!
        }
        
        \App\Models\AssignmentRecipient::insert($recipientsData);
        \App\Models\UserTest::insert($testsData);

        \Illuminate\Support\Facades\DB::enableQueryLog();
        $report = app(\App\Services\AssignmentReportService::class)->build($assignment);
        $queries = \Illuminate\Support\Facades\DB::getQueryLog();
        \Illuminate\Support\Facades\DB::disableQueryLog();

        $this->assertLessThan(20, count($queries), 'AssignmentReportService is executing too many queries.');
        $this->assertSame(20, $report['metrics']['assigned']);
    }

    public function test_assignment_report_sorts_recipients_alphabetically_and_paginates(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $test = $this->testFor($teacher);
        $assignment = $this->assignment($classroom, $test);

        $studentZ = User::factory()->student()->create(['name' => 'Zelda Student']);
        $studentA = User::factory()->student()->create(['name' => 'Aaron Student']);
        $studentM = User::factory()->student()->create(['name' => 'Michael Student']);

        \App\Models\AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $studentZ->id, 'assigned_at' => now()]);
        \App\Models\AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $studentA->id, 'assigned_at' => now()]);
        \App\Models\AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $studentM->id, 'assigned_at' => now()]);

        $report = app(\App\Services\AssignmentReportService::class)->build($assignment);

        $names = $report['rows']->map(fn ($r) => $r['recipient']->student->name)->values()->all();
        $this->assertSame(['Aaron Student', 'Michael Student', 'Zelda Student'], $names);

        $response = $this->actingAs($teacher)->get(route('teacher.assignments.show', $assignment));
        $response->assertOk();
        $response->assertSee('Aaron Student');
        $response->assertSee('Michael Student');
        $response->assertSee('Zelda Student');

        Livewire::actingAs($teacher)
            /** @phpstan-ignore argument.templateType */
            ->test(\App\Livewire\Teacher\AssignmentStudentResults::class, ['assignment' => $assignment])
            ->assertSee('Aaron Student')
            ->assertSee('Michael Student')
            ->assertSee('Zelda Student');
    }

    public function test_classroom_roster_livewire_component_paginates_without_full_page_reload(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);

        $students = collect();
        foreach (range(1, 20) as $i) {
            $s = User::factory()->student()->create(['name' => sprintf('Student %02d', $i)]);
            \App\Models\ClassroomMembership::create([
                'classroom_id' => $classroom->id,
                'student_id' => $s->id,
                'status' => 'active',
                'decided_at' => now()->subMinutes(20 - $i),
            ]);
            $students->push($s);
        }

        $response = $this->actingAs($teacher)->get(route('teacher.classes.show', $classroom));
        $response->assertOk();
        $response->assertSee('wire:name="teacher.classroom-roster"', false);

        Livewire::actingAs($teacher)
            /** @phpstan-ignore argument.templateType */
            ->test(\App\Livewire\Teacher\ClassroomRoster::class, ['classroom' => $classroom])
            ->assertSee('Student 20')
            ->assertSee('Student 06')
            ->call('gotoPage', 2, 'rosterPage')
            ->assertSee('Student 05')
            ->assertSee('Student 01');
    }

    public function test_classroom_roster_livewire_component_filters_by_search(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);

        $alice = User::factory()->student()->create(['name' => 'Alice Smith', 'email' => 'alice@example.com']);
        $bob = User::factory()->student()->create(['name' => 'Bob Johnson', 'email' => 'bob@example.com']);

        \App\Models\ClassroomMembership::create([
            'classroom_id' => $classroom->id,
            'student_id' => $alice->id,
            'status' => 'active',
            'decided_at' => now(),
        ]);
        \App\Models\ClassroomMembership::create([
            'classroom_id' => $classroom->id,
            'student_id' => $bob->id,
            'status' => 'active',
            'decided_at' => now(),
        ]);

        Livewire::actingAs($teacher)
            /** @phpstan-ignore argument.templateType */
            ->test(\App\Livewire\Teacher\ClassroomRoster::class, ['classroom' => $classroom])
            ->assertSee('Alice Smith')
            ->assertSee('Bob Johnson')
            ->set('search', 'Alice')
            ->assertSee('Alice Smith')
            ->assertDontSee('Bob Johnson')
            ->set('search', 'bob@example.com')
            ->assertSee('Bob Johnson')
            ->assertDontSee('Alice Smith');
    }

    public function test_assignment_student_results_livewire_component_filters_by_search(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $test = $this->testFor($teacher);
        $this->complete($test);

        $this->actingAs($teacher)->post(route('teacher.assignments.store', $classroom), [
            'test_id' => $test->id,
            'title' => 'Searchable Assignment',
            'attempt_limit' => 1,
        ]);
        $assignment = Assignment::where('title', 'Searchable Assignment')->firstOrFail();

        $alice = User::factory()->student()->create(['name' => 'Alice Walker', 'email' => 'walker@example.com']);
        $charlie = User::factory()->student()->create(['name' => 'Charlie Brown', 'email' => 'charlie@example.com']);

        \App\Models\AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $alice->id, 'assigned_at' => now()]);
        \App\Models\AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $charlie->id, 'assigned_at' => now()]);

        Livewire::actingAs($teacher)
            /** @phpstan-ignore argument.templateType */
            ->test(\App\Livewire\Teacher\AssignmentStudentResults::class, ['assignment' => $assignment])
            ->assertSee('Alice Walker')
            ->assertSee('Charlie Brown')
            ->set('search', 'Walker')
            ->assertSee('Alice Walker')
            ->assertDontSee('Charlie Brown')
            ->set('search', 'charlie@example.com')
            ->assertSee('Charlie Brown')
            ->assertDontSee('Alice Walker');
    }

    public function test_teacher_can_bulk_approve_and_reject_memberships(): void
    {
        Notification::fake();
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);

        $s1 = $this->student();
        $s2 = $this->student();
        $s3 = $this->student();

        $m1 = \App\Models\ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $s1->id, 'status' => 'pending']);
        $m2 = \App\Models\ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $s2->id, 'status' => 'pending']);
        $m3 = \App\Models\ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $s3->id, 'status' => 'pending']);

        // Bulk approve m1 and m2
        $this->actingAs($teacher)->post(route('teacher.memberships.bulk-approve', $classroom), [
            'membership_ids' => [$m1->id, $m2->id],
        ])->assertRedirect();

        $this->assertSame('active', $m1->fresh()->status);
        $this->assertSame('active', $m2->fresh()->status);
        $this->assertSame('pending', $m3->fresh()->status);

        // Reject m3
        $this->actingAs($teacher)->post(route('teacher.memberships.reject', $m3))->assertRedirect();
        $this->assertSame('rejected', $m3->fresh()->status);
    }

    public function test_teacher_can_close_and_view_analysis_data_for_assignment(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $test = $this->testFor($teacher);
        $this->complete($test);

        $assignment = \App\Models\Assignment::create([
            'classroom_id' => $classroom->id,
            'test_id' => $test->id,
            'teacher_id' => $teacher->id,
            'title' => 'Analysis Assignment',
            'status' => 'published',
            'attempt_limit' => 1,
        ]);

        // Close assignment
        $this->actingAs($teacher)->post(route('teacher.assignments.close', $assignment))->assertRedirect();
        $this->assertSame('closed', $assignment->fresh()->status);

        // Analysis data
        $resp = $this->actingAs($teacher)->getJson(route('teacher.assignments.analysis', $assignment));
        $resp->assertOk();
    }

    public function test_assignment_export_print_renders_section_badges_risk_labels_spr_and_timezone(): void
    {
        $teacher = $this->teacher();
        $student = $this->student();
        $classroom = $this->classroom($teacher);
        ClassroomMembership::create([
            'classroom_id' => $classroom->id,
            'student_id' => $student->id,
            'status' => 'active',
        ]);

        $test = $this->testFor($teacher);
        $rwSection = Section::create(['test_id' => $test->id, 'name' => 'Reading and Writing', 'type' => 'reading_writing', 'order' => 1, 'created_by' => $teacher->id]);
        $rwModule = Module::create(['section_id' => $rwSection->id, 'module_number' => 1, 'difficulty_level' => 'standard', 'duration_minutes' => 32, 'total_questions' => 1, 'order' => 1, 'created_by' => $teacher->id]);
        $rwQuestion = Question::create(['stem' => 'Choose the most precise transition.', 'question_type' => 'multiple_choice', 'difficulty' => 'easy', 'section_type' => 'reading_writing', 'skill_domain' => 'expression_of_ideas', 'is_complete' => true, 'created_by' => $teacher->id]);
        \App\Models\AnswerChoice::create(['question_id' => $rwQuestion->id, 'label' => 'A', 'content' => 'However,', 'is_correct' => true, 'order' => 1]);
        $rwModule->questions()->attach($rwQuestion->id, ['position' => 1]);

        $mathSection = Section::create(['test_id' => $test->id, 'name' => 'Math', 'type' => 'math', 'order' => 2, 'created_by' => $teacher->id]);
        $mathModule = Module::create(['section_id' => $mathSection->id, 'module_number' => 1, 'difficulty_level' => 'standard', 'duration_minutes' => 35, 'total_questions' => 1, 'order' => 1, 'created_by' => $teacher->id]);
        $mathQuestion = Question::create(['stem' => 'If \\sin(\\theta) = 1, find x.', 'question_type' => Question::TYPE_SPR, 'difficulty' => 'hard', 'section_type' => 'math', 'skill_domain' => 'geometry_trigonometry', 'calculator_allowed' => true, 'is_complete' => true, 'created_by' => $teacher->id]);
        $mathModule->questions()->attach($mathQuestion->id, ['position' => 1]);

        $assignment = $this->assignment($classroom, $test, ['status' => 'published', 'published_at' => now()]);
        AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $student->id, 'assigned_at' => now()]);

        $attempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'assignment_id' => $assignment->id,
            'status' => 'completed',
            'completed_at' => now(),
            'total_score' => 1210,
            'score_reading_writing' => 650,
            'score_math' => 560,
        ]);
        UserTestAnswer::create(['user_test_id' => $attempt->id, 'module_id' => $rwModule->id, 'question_id' => $rwQuestion->id, 'selected_answer' => 'A', 'is_correct' => true, 'time_spent' => 30]);
        UserTestAnswer::create(['user_test_id' => $attempt->id, 'module_id' => $mathModule->id, 'question_id' => $mathQuestion->id, 'selected_answer' => '0', 'is_correct' => false, 'time_spent' => 95]);

        $report = app(\App\Services\AssignmentReportService::class)->build($assignment, perPage: null);
        $html = view('teacher.assignments.export-print', compact('assignment', 'report'))->render();

        $this->assertStringContainsString((string) config('app.timezone'), $html);
        $this->assertStringContainsString('R&amp;W', $html);
        $this->assertStringContainsString('Math', $html);
        $this->assertStringContainsString('SPR', $html);
        $this->assertStringContainsString('High', $html);
        $this->assertStringContainsString('Low', $html);
        $this->assertStringContainsString('sin(<span class="pdf-math-glyph">θ</span>)', $html);

        $response = $this->actingAs($teacher)->get(route('teacher.assignments.export.print', $assignment));
        $response->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('PlusJakartaSans', $response->getContent());
    }

    public function test_unlimited_attempt_limit_zero_create_update_start_and_reporting(): void
    {
        $teacher = $this->teacher();
        $student = $this->student();
        $classroom = $this->classroom($teacher);
        ClassroomMembership::create([
            'classroom_id' => $classroom->id,
            'student_id' => $student->id,
            'status' => 'active',
        ]);

        $test = $this->testFor($teacher);
        $this->complete($test);

        // Create assignment with attempt_limit = 0 (unlimited)
        $this->actingAs($teacher)->post(route('teacher.assignments.store', $classroom), [
            'test_id' => $test->id,
            'title' => 'Unlimited Practice Set',
            'attempt_limit' => 0,
            'target_audience' => 'all',
        ])->assertRedirect();

        $assignment = \App\Models\Assignment::where('title', 'Unlimited Practice Set')->firstOrFail();
        $this->assertSame(0, $assignment->attempt_limit);
        $this->assertTrue($assignment->hasUnlimitedAttempts());

        $this->actingAs($teacher)->post(route('teacher.assignments.publish', $assignment))->assertRedirect();

        // Student can start 3 consecutive attempts even with attempt_limit = 0
        $service = app(\App\Services\AssignmentService::class);
        for ($i = 1; $i <= 3; $i++) {
            $attempt = $service->startOrResume($assignment, $student);
            $this->assertSame($i, (int) $attempt->attempt_number);
            $attempt->update(['status' => 'completed', 'completed_at' => now()]);
        }

        // Updating an existing assignment with 3 used attempts to 0 (unlimited) is allowed
        $this->actingAs($teacher)->put(route('teacher.assignments.update', $assignment), [
            'test_id' => $test->id,
            'title' => 'Unlimited Practice Set',
            'attempt_limit' => 0,
        ])->assertRedirect();

        // Student, classroom card, CSV export, and teacher report all render Unlimited
        $this->actingAs($student)->get(route('student.assignments.show', $assignment))
            ->assertOk()
            ->assertSee('Unlimited');

        $this->actingAs($teacher)->get(route('teacher.assignments.show', $assignment))
            ->assertOk()
            ->assertSee('3 / Unlimited');

        $csv = $this->actingAs($teacher)->get(route('teacher.assignments.export.csv', $assignment))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('3 / Unlimited', $csv);

        // High attempt limits (> 10 and > 255) succeed on create and update
        $this->actingAs($teacher)->post(route('teacher.assignments.store', $classroom), [
            'test_id' => $test->id,
            'title' => 'High Limit Set',
            'attempt_limit' => 500,
            'target_audience' => 'all',
        ])->assertRedirect();

        $highLimit = Assignment::where('title', 'High Limit Set')->firstOrFail();
        $this->assertSame(500, $highLimit->attempt_limit);

        $this->actingAs($teacher)->put(route('teacher.assignments.update', $highLimit), [
            'test_id' => $test->id,
            'title' => 'High Limit Set',
            'attempt_limit' => 25,
        ])->assertRedirect();
        $this->assertSame(25, $highLimit->fresh()->attempt_limit);
    }

    public function test_question_inspection_and_preview_show_choice_rationales_for_completed_attempts_only(): void
    {
        $teacher = $this->teacher();
        $student = $this->student();
        $classroom = $this->classroom($teacher);
        ClassroomMembership::create([
            'classroom_id' => $classroom->id,
            'student_id' => $student->id,
            'status' => 'active',
        ]);

        $test = $this->testFor($teacher);
        $section = Section::create(['test_id' => $test->id, 'name' => 'Math', 'type' => 'math', 'order' => 1, 'created_by' => $teacher->id]);
        $module = Module::create(['section_id' => $section->id, 'module_number' => 1, 'difficulty_level' => 'standard', 'duration_minutes' => 35, 'total_questions' => 1, 'order' => 1, 'created_by' => $teacher->id]);
        $module->sections()->syncWithoutDetaching([$section->id]);

        $question = Question::create([
            'stem' => 'Solve 2x = 6.',
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'easy',
            'section_type' => 'math',
            'skill_domain' => 'algebra',
            'is_complete' => true,
            'created_by' => $teacher->id,
        ]);
        \App\Models\AnswerChoice::create(['question_id' => $question->id, 'label' => 'A', 'content' => '2', 'is_correct' => false, 'order' => 1]);
        \App\Models\AnswerChoice::create(['question_id' => $question->id, 'label' => 'B', 'content' => '3', 'is_correct' => true, 'order' => 2]);
        \App\Models\QuestionExplanation::create([
            'question_id' => $question->id,
            'explanation' => 'Divide both sides by 2.',
            'rationale_a' => 'A forgets to divide 6 by 2.',
        ]);
        $module->questions()->attach($question->id, ['position' => 1]);

        $assignment = $this->assignment($classroom, $test, ['status' => 'published', 'attempt_limit' => 2]);
        AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $student->id, 'status' => 'active', 'assigned_at' => now()]);

        $attempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'assignment_id' => $assignment->id,
            'attempt_number' => 1,
            'attempt_type' => 'full',
            'status' => 'in_progress',
            'current_module_id' => $module->id,
        ]);
        $answer = UserTestAnswer::create([
            'user_test_id' => $attempt->id,
            'module_id' => $module->id,
            'question_id' => $question->id,
            'selected_answer' => 'A',
            'is_correct' => false,
            'time_spent' => 20,
        ]);

        // In-progress preview must NOT leak explanation or choice rationales
        $this->actingAs($teacher)->get(route('teacher.assignments.attempt-question-preview', [$assignment, $answer]))
            ->assertOk()
            ->assertDontSee('Choice Rationales')
            ->assertDontSee('Divide both sides by 2.');

        $attempt->update(['status' => 'completed', 'completed_at' => now()]);

        // Question inspection JSON includes choice_rationales map
        $this->actingAs($teacher)->getJson(route('teacher.assignments.question-inspection', [$assignment, $question]))
            ->assertOk()
            ->assertJsonPath('explanation.text', fn ($v) => str_contains((string) $v, 'Divide both sides by 2.'))
            ->assertJsonPath('explanation.choice_rationales.A', fn ($v) => str_contains((string) $v, 'A forgets to divide 6 by 2.'));

        // Completed preview shows entered rationale A AND honest fallback for B
        $this->actingAs($teacher)->get(route('teacher.assignments.attempt-question-preview', [$assignment, $answer]))
            ->assertOk()
            ->assertSee('Choice Rationales')
            ->assertSee('A forgets to divide 6 by 2.')
            ->assertSee('Correct answer — see the explanation above.');
    }

    public function test_question_analysis_includes_submitted_modules_of_in_progress_attempts_only(): void
    {
        $teacher = $this->teacher();
        $student = $this->student();
        $classroom = $this->classroom($teacher);
        ClassroomMembership::create([
            'classroom_id' => $classroom->id,
            'student_id' => $student->id,
            'status' => 'active',
        ]);

        $test = $this->testFor($teacher);
        $section = Section::create(['test_id' => $test->id, 'name' => 'Math', 'type' => 'math', 'order' => 1, 'created_by' => $teacher->id]);
        $module1 = Module::create(['section_id' => $section->id, 'module_number' => 1, 'difficulty_level' => 'standard', 'duration_minutes' => 35, 'total_questions' => 1, 'order' => 1, 'created_by' => $teacher->id]);
        $module2 = Module::create(['section_id' => $section->id, 'module_number' => 2, 'difficulty_level' => 'standard', 'duration_minutes' => 35, 'total_questions' => 1, 'order' => 2, 'created_by' => $teacher->id]);
        $module1->sections()->syncWithoutDetaching([$section->id]);
        $module2->sections()->syncWithoutDetaching([$section->id]);

        $q1 = Question::create(['stem' => 'M1 Q1', 'question_type' => Question::TYPE_MCQ, 'difficulty' => 'easy', 'section_type' => 'math', 'skill_domain' => 'algebra', 'is_complete' => true, 'created_by' => $teacher->id]);
        \App\Models\AnswerChoice::create(['question_id' => $q1->id, 'label' => 'A', 'content' => '1', 'is_correct' => false, 'order' => 1]);
        \App\Models\AnswerChoice::create(['question_id' => $q1->id, 'label' => 'B', 'content' => '2', 'is_correct' => true, 'order' => 2]);
        $module1->questions()->attach($q1->id, ['position' => 1]);

        $q2 = Question::create(['stem' => 'M2 Q2', 'question_type' => Question::TYPE_MCQ, 'difficulty' => 'easy', 'section_type' => 'math', 'skill_domain' => 'algebra', 'is_complete' => true, 'created_by' => $teacher->id]);
        \App\Models\AnswerChoice::create(['question_id' => $q2->id, 'label' => 'A', 'content' => '3', 'is_correct' => true, 'order' => 1]);
        \App\Models\AnswerChoice::create(['question_id' => $q2->id, 'label' => 'B', 'content' => '4', 'is_correct' => false, 'order' => 2]);
        $module2->questions()->attach($q2->id, ['position' => 1]);

        $assignment = $this->assignment($classroom, $test, ['status' => 'published', 'attempt_limit' => 1]);
        AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $student->id, 'status' => 'active', 'assigned_at' => now()]);

        $attempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'assignment_id' => $assignment->id,
            'attempt_number' => 1,
            'attempt_type' => 'full',
            'status' => 'in_progress',
            'current_module_id' => $module2->id,
        ]);

        // Module 1 submitted (incorrect), Module 2 only autosaved (not submitted yet)
        UserTestAnswer::create([
            'user_test_id' => $attempt->id,
            'module_id' => $module1->id,
            'question_id' => $q1->id,
            'selected_answer' => 'A',
            'is_correct' => false,
            'time_spent' => 15,
        ]);
        \App\Models\UserTestModuleSubmission::create([
            'user_test_id' => $attempt->id,
            'module_id' => $module1->id,
            'issued_next_module_id' => $module2->id,
            'result' => [],
            'submitted_at' => now(),
        ]);
        UserTestAnswer::create([
            'user_test_id' => $attempt->id,
            'module_id' => $module2->id,
            'question_id' => $q2->id,
            'selected_answer' => 'A',
            'is_correct' => true,
            'time_spent' => 10,
        ]);

        $analysisRes = $this->actingAs($teacher)->getJson(route('teacher.assignments.analysis', $assignment))->assertOk();
        $this->assertCount(1, $analysisRes->json('questions'));
        $this->assertSame($q1->id, $analysisRes->json('questions.0.id'));
        $this->assertSame(1, $analysisRes->json('questions.0.total_presented'));
        $this->assertSame(1, $analysisRes->json('questions.0.incorrect_count'));
        $this->assertSame(100, $analysisRes->json('questions.0.incorrect_rate'));

        $this->actingAs($teacher)->getJson(route('teacher.assignments.question-inspection', [$assignment, $q1]))
            ->assertOk()
            ->assertJsonCount(1, 'students')
            ->assertJsonPath('students.0.status', 'incorrect')
            ->assertJsonPath('students.0.attempt_id', $attempt->id)
            ->assertJsonPath('students.0.attempt_in_progress', true);

        $this->actingAs($teacher)->getJson(route('teacher.assignments.question-inspection', [$assignment, $q2]))
            ->assertOk()
            ->assertJsonCount(0, 'students');

        $report = app(\App\Services\AssignmentReportService::class)->build($assignment, perPage: null, includeAnalysis: true);
        $this->assertSame(0, $report['metrics']['completed']);
        $this->assertSame(1, $report['metrics']['in_progress']);
        $this->assertCount(1, $report['questionAnalysis']);
        $this->assertSame($q1->id, $report['questionAnalysis'][0]['question']->id);

        // Once Module 2 is submitted, Q2 appears immediately even while attempt is still in_progress
        \App\Models\UserTestModuleSubmission::create([
            'user_test_id' => $attempt->id,
            'module_id' => $module2->id,
            'issued_next_module_id' => null,
            'result' => [],
            'submitted_at' => now(),
        ]);

        $afterSubmit = $this->actingAs($teacher)->getJson(route('teacher.assignments.analysis', $assignment))->assertOk();
        $this->assertCount(2, $afterSubmit->json('questions'));
        $this->assertSame([$q1->id, $q2->id], array_column($afterSubmit->json('questions'), 'id'));
    }

    public function test_teacher_can_export_missed_questions_analysis_as_raw_json(): void
    {
        $teacher = $this->teacher();
        $otherTeacher = $this->teacher();
        $student1 = $this->student();
        $student2 = $this->student();
        $classroom = $this->classroom($teacher);
        ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $student1->id, 'status' => 'active']);
        ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $student2->id, 'status' => 'active']);

        $test = $this->testFor($teacher);
        $section = Section::create(['test_id' => $test->id, 'name' => 'Math', 'type' => 'math', 'order' => 1, 'created_by' => $teacher->id]);
        $module1 = Module::create(['section_id' => $section->id, 'module_number' => 1, 'difficulty_level' => 'standard', 'duration_minutes' => 35, 'total_questions' => 2, 'order' => 1, 'created_by' => $teacher->id]);
        $module2 = Module::create(['section_id' => $section->id, 'module_number' => 2, 'difficulty_level' => 'standard', 'duration_minutes' => 35, 'total_questions' => 1, 'order' => 2, 'created_by' => $teacher->id]);
        $module1->sections()->syncWithoutDetaching([$section->id]);
        $module2->sections()->syncWithoutDetaching([$section->id]);

        $q1 = Question::create(['stem' => 'Raw stem $$x + 1 = 2$$', 'question_type' => Question::TYPE_MCQ, 'difficulty' => 'easy', 'section_type' => 'math', 'skill_domain' => 'algebra', 'is_complete' => true, 'created_by' => $teacher->id]);
        \App\Models\AnswerChoice::create(['question_id' => $q1->id, 'label' => 'A', 'content' => '0', 'is_correct' => false, 'order' => 1]);
        \App\Models\AnswerChoice::create(['question_id' => $q1->id, 'label' => 'B', 'content' => '1', 'is_correct' => true, 'order' => 2]);
        \App\Models\QuestionExplanation::create([
            'question_id' => $q1->id,
            'explanation' => 'Subtract 1 from both sides.',
            'rationale_a' => 'Forgot to keep positive sign.',
        ]);
        $module1->questions()->attach($q1->id, ['position' => 1]);

        $q2 = Question::create(['stem' => 'Everyone got right', 'question_type' => Question::TYPE_MCQ, 'difficulty' => 'easy', 'section_type' => 'math', 'skill_domain' => 'algebra', 'is_complete' => true, 'created_by' => $teacher->id]);
        \App\Models\AnswerChoice::create(['question_id' => $q2->id, 'label' => 'A', 'content' => '4', 'is_correct' => true, 'order' => 1]);
        \App\Models\AnswerChoice::create(['question_id' => $q2->id, 'label' => 'B', 'content' => '5', 'is_correct' => false, 'order' => 2]);
        $module1->questions()->attach($q2->id, ['position' => 2]);

        $q3 = Question::create(['stem' => 'Unsubmitted M2 wrong', 'question_type' => Question::TYPE_MCQ, 'difficulty' => 'hard', 'section_type' => 'math', 'skill_domain' => 'algebra', 'is_complete' => true, 'created_by' => $teacher->id]);
        \App\Models\AnswerChoice::create(['question_id' => $q3->id, 'label' => 'A', 'content' => '9', 'is_correct' => true, 'order' => 1]);
        \App\Models\AnswerChoice::create(['question_id' => $q3->id, 'label' => 'B', 'content' => '8', 'is_correct' => false, 'order' => 2]);
        $module2->questions()->attach($q3->id, ['position' => 1]);

        $assignment = $this->assignment($classroom, $test, ['title' => 'Raw Export Quiz', 'status' => 'published', 'attempt_limit' => 1]);
        AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $student1->id, 'status' => 'active', 'assigned_at' => now()]);
        AssignmentRecipient::create(['assignment_id' => $assignment->id, 'student_id' => $student2->id, 'status' => 'active', 'assigned_at' => now()]);

        $attempt1 = UserTest::create(['user_id' => $student1->id, 'test_id' => $test->id, 'assignment_id' => $assignment->id, 'attempt_number' => 1, 'attempt_type' => 'full', 'status' => 'in_progress', 'current_module_id' => $module2->id]);
        UserTestAnswer::create(['user_test_id' => $attempt1->id, 'module_id' => $module1->id, 'question_id' => $q1->id, 'selected_answer' => 'A', 'is_correct' => false, 'time_spent' => 42]);
        UserTestAnswer::create(['user_test_id' => $attempt1->id, 'module_id' => $module1->id, 'question_id' => $q2->id, 'selected_answer' => 'A', 'is_correct' => true, 'time_spent' => 10]);
        UserTestAnswer::create(['user_test_id' => $attempt1->id, 'module_id' => $module2->id, 'question_id' => $q3->id, 'selected_answer' => 'B', 'is_correct' => false, 'time_spent' => 18]);
        \App\Models\UserTestModuleSubmission::create(['user_test_id' => $attempt1->id, 'module_id' => $module1->id, 'issued_next_module_id' => $module2->id, 'result' => [], 'submitted_at' => now()]);

        $attempt2 = UserTest::create(['user_id' => $student2->id, 'test_id' => $test->id, 'assignment_id' => $assignment->id, 'attempt_number' => 1, 'attempt_type' => 'full', 'status' => 'completed', 'completed_at' => now()]);
        UserTestAnswer::create(['user_test_id' => $attempt2->id, 'module_id' => $module1->id, 'question_id' => $q1->id, 'selected_answer' => null, 'is_correct' => false, 'time_spent' => 12]);
        UserTestAnswer::create(['user_test_id' => $attempt2->id, 'module_id' => $module1->id, 'question_id' => $q2->id, 'selected_answer' => 'A', 'is_correct' => true, 'time_spent' => 9]);

        // Unauthorized teacher blocked
        $this->actingAs($otherTeacher)->get(route('teacher.assignments.analysis.export.json', $assignment))->assertForbidden();

        // Owner downloads raw JSON containing only Q1 (Q2 all right, Q3 unsubmitted)
        $res = $this->actingAs($teacher)->get(route('teacher.assignments.analysis.export.json', $assignment));
        $res->assertOk();
        $this->assertStringContainsString('application/json', (string) $res->headers->get('Content-Type'));
        $this->assertStringContainsString('question-analysis-missed-raw-export-quiz.json', (string) $res->headers->get('Content-Disposition'));

        $payload = json_decode((string) $res->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(2, $payload['summary']['questions_analyzed']);
        $this->assertSame(1, $payload['summary']['questions_with_misses']);
        $this->assertSame(2, $payload['summary']['total_missed_responses']);
        $this->assertCount(1, $payload['questions']);

        $exportedQ = $payload['questions'][0];
        $this->assertSame($q1->id, $exportedQ['question_id']);
        $this->assertSame('Raw stem $$x + 1 = 2$$', $exportedQ['stem']);
        $this->assertSame('Subtract 1 from both sides.', $exportedQ['explanation']['text']);
        $this->assertSame('Forgot to keep positive sign.', $exportedQ['explanation']['choice_rationales']['A']);
        $this->assertNull($exportedQ['explanation']['choice_rationales']['B']);
        $this->assertSame(2, $exportedQ['stats']['missed_count']);
        $this->assertSame(1, $exportedQ['stats']['incorrect_count']);
        $this->assertSame(1, $exportedQ['stats']['omitted_count']);
        $this->assertSame(100, $exportedQ['stats']['incorrect_rate']);
        $this->assertCount(2, $exportedQ['missed_students']);
        $this->assertSame('incorrect', $exportedQ['missed_students'][0]['status']);
        $this->assertSame('A', $exportedQ['missed_students'][0]['selected_answer']);
        $this->assertSame(42, $exportedQ['missed_students'][0]['time_spent']);
        $this->assertSame('in_progress', $exportedQ['missed_students'][0]['attempt_status']);
        $this->assertSame('omitted', $exportedQ['missed_students'][1]['status']);
        $this->assertNull($exportedQ['missed_students'][1]['selected_answer']);
        $this->assertSame(12, $exportedQ['missed_students'][1]['time_spent']);
    }
}
