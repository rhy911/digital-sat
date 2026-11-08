<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\AssignmentRecipient;
use App\Models\Classroom;
use App\Models\ClassroomMembership;
use App\Models\Test;
use App\Models\User;
use App\Models\UserTest;
use App\Support\ClassroomCohortAnalytics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassroomLmsOverhaulTest extends TestCase
{
    use RefreshDatabase;

    private function teacher(): User
    {
        return User::factory()->teacher()->create();
    }

    private function student(): User
    {
        return User::factory()->student()->create();
    }

    private function classroom(User $teacher): Classroom
    {
        return Classroom::create(['owner_id' => $teacher->id, 'name' => 'SAT Prep']);
    }

    private function activeTest(User $teacher): Test
    {
        return Test::create([
            'title' => 'Math & Verbal Practice',
            'test_type' => 'custom_test',
            'status' => 'active',
            'created_by' => $teacher->id,
            'is_public' => false,
        ]);
    }

    public function test_legacy_paused_assignment_is_converted_to_the_continuous_clock(): void
    {
        $teacher = $this->teacher();
        $student = $this->student();
        $classroom = $this->classroom($teacher);
        $test = $this->activeTest($teacher);

        $chainedAssignment = Assignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher->id,
            'test_id' => $test->id,
            'title' => 'Timed Full SAT',
            'clock_mode' => 'chained',
            'attempt_limit' => 1,
            'status' => 'published',
        ]);

        $pausedAssignment = Assignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher->id,
            'test_id' => $test->id,
            'title' => 'Homework Practice',
            'clock_mode' => 'paused',
            'attempt_limit' => 1,
            'status' => 'published',
        ]);

        $this->artisan('assignments:convert-paused-clocks')->assertSuccessful();

        $chainedAttempt = new UserTest(['assignment_id' => $chainedAssignment->id]);
        $chainedAttempt->setRelation('assignment', $chainedAssignment);
        $convertedAttempt = new UserTest(['assignment_id' => $pausedAssignment->id]);
        $convertedAttempt->setRelation('assignment', $pausedAssignment->fresh());

        $this->assertTrue($chainedAttempt->runsOnChainedClock());
        $this->assertTrue($convertedAttempt->runsOnChainedClock());
    }

    public function test_teacher_cannot_create_a_new_paused_clock_assignment(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $test = $this->activeTest($teacher);

        $this->actingAs($teacher)
            ->post(route('teacher.assignments.store', $classroom), [
                'test_id' => $test->id,
                'title' => 'Paused assignment',
                'attempt_limit' => 1,
                'target_audience' => 'all',
                'clock_mode' => 'paused',
            ])
            ->assertSessionHasErrors('clock_mode');

        $this->assertDatabaseMissing('assignments', [
            'classroom_id' => $classroom->id,
            'title' => 'Paused assignment',
        ]);
    }

    public function test_assignment_recipient_factors_in_extra_attempts(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $test = $this->activeTest($teacher);

        $assignment = Assignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher->id,
            'test_id' => $test->id,
            'title' => 'Diagnostic Test',
            'attempt_limit' => 2,
            'status' => 'published',
        ]);

        $recipient = new AssignmentRecipient([
            'assignment_id' => $assignment->id,
            'extra_attempts' => 1,
        ]);
        $recipient->setRelation('assignment', $assignment);

        $this->assertEquals(3, $recipient->maxAllowedAttempts());
    }

    public function test_teacher_can_link_and_unlink_exclusive_tests_to_classroom_units(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $test = $this->activeTest($teacher);

        $this->actingAs($teacher)
            ->post(route('teacher.classes.exclusive-tests.store', $classroom), [
                'test_id' => $test->id,
                'unit_name' => 'Unit 1: Advanced Math & Desmos',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('classroom_tests', [
            'classroom_id' => $classroom->id,
            'test_id' => $test->id,
            'unit_name' => 'Unit 1: Advanced Math & Desmos',
        ]);

        $this->actingAs($teacher)
            ->delete(route('teacher.classes.exclusive-tests.destroy', [$classroom, $test]))
            ->assertRedirect();

        $this->assertDatabaseMissing('classroom_tests', [
            'classroom_id' => $classroom->id,
            'test_id' => $test->id,
        ]);
    }

    public function test_teacher_can_grant_extra_attempt_to_student(): void
    {
        $teacher = $this->teacher();
        $student = $this->student();
        $classroom = $this->classroom($teacher);
        $test = $this->activeTest($teacher);

        $assignment = Assignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher->id,
            'test_id' => $test->id,
            'title' => 'Mock Exam',
            'attempt_limit' => 1,
            'status' => 'published',
        ]);

        $recipient = AssignmentRecipient::create([
            'assignment_id' => $assignment->id,
            'student_id' => $student->id,
            'status' => 'active',
            'assigned_at' => now(),
            'extra_attempts' => 0,
        ]);

        $this->actingAs($teacher)
            ->post(route('teacher.classes.recipients.grant-retry', [$classroom, $recipient]))
            ->assertRedirect();

        $this->assertEquals(1, $recipient->fresh()->extra_attempts);
    }

    public function test_teacher_can_submit_private_feedback_on_student_attempt(): void
    {
        $teacher = $this->teacher();
        $student = $this->student();
        $classroom = $this->classroom($teacher);
        ClassroomMembership::create([
            'classroom_id' => $classroom->id,
            'student_id' => $student->id,
            'status' => 'active',
        ]);
        $test = $this->activeTest($teacher);

        $attempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'status' => 'completed',
            'total_score' => 1280,
            'attempt_number' => 1,
        ]);

        $this->actingAs($teacher)
            ->post(route('teacher.classes.attempts.feedback', [$classroom, $attempt]), [
                'teacher_feedback' => 'Great improvement on Algebra! Focus on Craft & Structure next.',
            ])
            ->assertRedirect();

        $this->assertEquals(
            'Great improvement on Algebra! Focus on Craft & Structure next.',
            $attempt->fresh()->teacher_feedback
        );
        $this->assertEquals($teacher->id, $attempt->fresh()->feedback_by);
    }

    public function test_teacher_cannot_submit_feedback_on_student_outside_classroom(): void
    {
        $teacher = $this->teacher();
        $otherStudent = $this->student();
        $classroom = $this->classroom($teacher);
        $test = $this->activeTest($teacher);

        $attempt = UserTest::create([
            'user_id' => $otherStudent->id,
            'test_id' => $test->id,
            'status' => 'completed',
            'total_score' => 1100,
            'attempt_number' => 1,
        ]);

        $this->actingAs($teacher)
            ->post(route('teacher.classes.attempts.feedback', [$classroom, $attempt]), [
                'teacher_feedback' => 'Unauthorized feedback attempt.',
            ])
            ->assertNotFound();

        $this->assertNull($attempt->fresh()->teacher_feedback);
    }

    public function test_cohort_analytics_computes_empty_stats_gracefully(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);

        $stats = ClassroomCohortAnalytics::forClassroom($classroom);

        $this->assertNull($stats['composite_avg']);
        $this->assertNull($stats['math_avg']);
        $this->assertNull($stats['rw_avg']);
        $this->assertEquals(0, $stats['completed_tests_count']);
        $this->assertEmpty($stats['domain_proficiencies']);
        $this->assertArrayNotHasKey('average_score', $stats);
        $this->assertArrayNotHasKey('highest_score', $stats);
        $this->assertArrayNotHasKey('domain_accuracies', $stats);
    }

    public function test_cohort_analytics_computes_metrics_and_domain_proficiencies_for_completed_attempts(): void
    {
        $teacher = $this->teacher();
        $classroom = $this->classroom($teacher);
        $s1 = $this->student();
        $s2 = $this->student();

        \App\Models\ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $s1->id, 'status' => 'active']);
        \App\Models\ClassroomMembership::create(['classroom_id' => $classroom->id, 'student_id' => $s2->id, 'status' => 'active']);

        $test = \App\Models\Test::create(['title' => 'Cohort Test', 'test_type' => 'full_length', 'created_by' => $teacher->id]);
        $section = \App\Models\Section::create(['test_id' => $test->id, 'name' => 'Math', 'type' => 'math', 'order' => 1, 'created_by' => $teacher->id]);
        $module = \App\Models\Module::create(['section_id' => $section->id, 'module_number' => 1, 'difficulty_level' => 'standard', 'duration_minutes' => 35, 'total_questions' => 2, 'order' => 1, 'created_by' => $teacher->id]);

        $qAlgebra = \App\Models\Question::create(['stem' => 'Algebra 1', 'question_type' => 'multiple_choice', 'difficulty' => 'easy', 'section_type' => 'math', 'skill_domain' => 'algebra', 'is_complete' => true, 'created_by' => $teacher->id]);
        $qInfo = \App\Models\Question::create(['stem' => 'Info 1', 'question_type' => 'multiple_choice', 'difficulty' => 'easy', 'section_type' => 'reading_writing', 'skill_domain' => 'information_and_ideas', 'is_complete' => true, 'created_by' => $teacher->id]);

        $module->questions()->attach([$qAlgebra->id => ['position' => 1], $qInfo->id => ['position' => 2]]);

        $assignment = \App\Models\Assignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher->id,
            'test_id' => $test->id,
            'title' => 'Cohort Assignment',
            'status' => 'published',
        ]);

        $att1 = \App\Models\UserTest::create([
            'user_id' => $s1->id,
            'test_id' => $test->id,
            'assignment_id' => $assignment->id,
            'status' => 'completed',
            'total_score' => 1200,
            'score_reading_writing' => 600,
            'score_math' => 600,
            'completed_at' => now(),
        ]);
        \App\Models\UserTestAnswer::create(['user_test_id' => $att1->id, 'module_id' => $module->id, 'question_id' => $qAlgebra->id, 'is_correct' => true]);
        \App\Models\UserTestAnswer::create(['user_test_id' => $att1->id, 'module_id' => $module->id, 'question_id' => $qInfo->id, 'is_correct' => true]);

        $att2 = \App\Models\UserTest::create([
            'user_id' => $s2->id,
            'test_id' => $test->id,
            'assignment_id' => $assignment->id,
            'status' => 'completed',
            'total_score' => 1400,
            'score_reading_writing' => 700,
            'score_math' => 700,
            'completed_at' => now(),
        ]);
        \App\Models\UserTestAnswer::create(['user_test_id' => $att2->id, 'module_id' => $module->id, 'question_id' => $qAlgebra->id, 'is_correct' => false]);
        \App\Models\UserTestAnswer::create(['user_test_id' => $att2->id, 'module_id' => $module->id, 'question_id' => $qInfo->id, 'is_correct' => true]);

        $stats = ClassroomCohortAnalytics::forClassroom($classroom);

        $this->assertSame(1300, $stats['composite_avg']);
        $this->assertSame(650, $stats['rw_avg']);
        $this->assertSame(650, $stats['math_avg']);
        $this->assertSame(2, $stats['completed_tests_count']);
        $this->assertArrayHasKey('algebra', $stats['domain_proficiencies']);
        $this->assertSame(50, $stats['domain_proficiencies']['algebra']['accuracy_pct']);
        $this->assertSame(1, $stats['domain_proficiencies']['algebra']['correct']);
        $this->assertSame(2, $stats['domain_proficiencies']['algebra']['total']);
        $this->assertArrayHasKey('information_and_ideas', $stats['domain_proficiencies']);
        $this->assertSame(100, $stats['domain_proficiencies']['information_and_ideas']['accuracy_pct']);
        $this->assertSame(2, $stats['domain_proficiencies']['information_and_ideas']['correct']);
    }
}
