<?php

namespace Tests\Feature;

use App\Models\AnswerChoice;
use App\Models\Classroom;
use App\Models\ClassroomMembership;
use App\Models\Module;
use App\Models\PracticeDrill;
use App\Models\Question;
use App\Models\Section;
use App\Models\Test;
use App\Models\User;
use App\Models\UserTest;
use App\Models\UserTestAnswer;
use App\Support\SatExamSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentMasteryAndExamDateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{test: Test, module: Module, q1: Question, q2: Question, q3: Question}
     */
    private function createTestFixture(User $author): array
    {
        $test = Test::create([
            'title' => 'Mastery Loop Mock',
            'test_type' => Test::TYPE_FULL,
            'status' => 'active',
            'is_public' => true,
            'created_by' => $author->id,
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Math',
            'type' => 'math',
            'order' => 1,
            'created_by' => $author->id,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'difficulty_level' => Module::DIFFICULTY_STANDARD,
            'duration_minutes' => 35,
            'total_questions' => 3,
            'order' => 1,
            'created_by' => $author->id,
        ]);
        $module->sections()->syncWithoutDetaching([$section->id]);

        $questions = [];
        foreach (['Q1 algebra', 'Q2 geometry', 'Q3 drill only'] as $idx => $stem) {
            $q = Question::create([
                'stem' => $stem,
                'question_type' => Question::TYPE_MCQ,
                'difficulty' => 'medium',
                'section_type' => 'math',
                'skill_domain' => $idx === 1 ? 'geometry_and_trigonometry' : 'algebra',
                'is_complete' => true,
                'created_by' => $author->id,
            ]);
            AnswerChoice::create(['question_id' => $q->id, 'label' => 'A', 'content' => 'Right', 'is_correct' => true, 'order' => 1]);
            AnswerChoice::create(['question_id' => $q->id, 'label' => 'B', 'content' => 'Wrong', 'is_correct' => false, 'order' => 2]);
            $module->questions()->attach($q->id, ['position' => $idx + 1]);
            $questions[] = $q;
        }

        return [
            'test' => $test,
            'module' => $module,
            'q1' => $questions[0],
            'q2' => $questions[1],
            'q3' => $questions[2],
        ];
    }

    public function test_error_log_and_missed_drills_automatically_clear_and_reopen_questions(): void
    {
        $teacher = User::factory()->teacher()->create();
        $student = User::factory()->student()->create();
        $fixture = $this->createTestFixture($teacher);
        $q1 = $fixture['q1'];
        $q2 = $fixture['q2'];
        $q3 = $fixture['q3'];

        $attempt1 = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $fixture['test']->id,
            'status' => 'completed',
            'attempt_type' => 'full',
            'completed_at' => now()->subHours(5),
        ]);
        UserTestAnswer::create([
            'user_test_id' => $attempt1->id,
            'module_id' => $fixture['module']->id,
            'question_id' => $q1->id,
            'selected_answer' => 'B',
            'is_correct' => false,
        ]);
        UserTestAnswer::create([
            'user_test_id' => $attempt1->id,
            'module_id' => $fixture['module']->id,
            'question_id' => $q2->id,
            'selected_answer' => 'B',
            'is_correct' => false,
        ]);

        // Repeat miss of Q1 in a later test attempt (both rows must move together when Q1 clears)
        $attempt2 = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $fixture['test']->id,
            'status' => 'completed',
            'attempt_type' => 'full',
            'completed_at' => now()->subHours(4),
        ]);
        UserTestAnswer::create([
            'user_test_id' => $attempt2->id,
            'module_id' => $fixture['module']->id,
            'question_id' => $q1->id,
            'selected_answer' => 'B',
            'is_correct' => false,
        ]);

        // In-progress drill answering Q1 correctly must NOT clear Q1 yet
        PracticeDrill::create([
            'user_id' => $student->id,
            'source' => 'missed',
            'section_type' => 'math',
            'question_ids' => [$q1->id],
            'answers' => [
                (string) $q1->id => ['answer' => 'A', 'is_correct' => true, 'checked_at' => now()->subHours(3)->toIso8601String()],
            ],
            'correct_count' => 1,
            'total_questions' => 1,
            'status' => 'in_progress',
        ]);

        $this->actingAs($student)->get(route('student.error-log'))
            ->assertOk()
            ->assertSee('Question 1')
            ->assertSee('Question 2');

        // Completed drill clears Q1 & Q2, and misses Q3 (drill-only miss must NOT synthesize an Error Log row)
        PracticeDrill::create([
            'user_id' => $student->id,
            'source' => 'missed',
            'section_type' => 'math',
            'question_ids' => [$q1->id, $q2->id, $q3->id],
            'answers' => [
                (string) $q1->id => ['answer' => 'A', 'is_correct' => true, 'checked_at' => now()->subHours(2)->toIso8601String()],
                (string) $q2->id => ['answer' => 'A', 'is_correct' => true, 'checked_at' => now()->subHours(2)->toIso8601String()],
                (string) $q3->id => ['answer' => 'B', 'is_correct' => false, 'checked_at' => now()->subHours(2)->toIso8601String()],
            ],
            'correct_count' => 2,
            'total_questions' => 3,
            'status' => 'completed',
            'completed_at' => now()->subHours(2),
        ]);

        // Default Unresolved view hits Inbox Zero; Cleared view shows Q1 & Q2; Q3 is absent everywhere
        $unresolvedView = $this->actingAs($student)->get(route('student.error-log'))
            ->assertOk()
            ->assertSee('All caught up — zero unresolved mistakes')
            ->assertDontSee('Question 1')
            ->assertDontSee('Question 2')
            ->assertDontSee('Question 3');
        $this->assertSame(['total' => 3, 'unresolved' => 0, 'cleared' => 3, 'classified' => 0], $unresolvedView->viewData('summary'));

        // Out-of-range page on Cleared view must not claim "No cleared mistakes yet"
        $this->actingAs($student)->get(route('student.error-log', ['status' => 'cleared', 'page' => 9]))
            ->assertOk()
            ->assertSee('No mistakes on this page')
            ->assertDontSee('No cleared mistakes yet');

        // Filtered drill builder link still exposes Inbox Zero hint when all mistakes are cleared
        $this->actingAs($student)->get(route('student.drills.index', ['source' => 'missed', 'section' => 'math']))
            ->assertOk()
            ->assertSee('All logged mistakes are cleared.');

        $this->actingAs($student)->get(route('student.error-log', ['status' => 'cleared']))
            ->assertOk()
            ->assertSee('Question 1')
            ->assertSee('Question 2')
            ->assertDontSee('Question 3');

        $this->actingAs($student)->get(route('student.error-log', ['status' => 'all']))
            ->assertOk()
            ->assertSee('Question 1')
            ->assertSee('Question 2')
            ->assertDontSee('Question 3');

        // Missed-question drill rejects creation when all logged mistakes are cleared
        $this->actingAs($student)
            ->from(route('student.drills.index'))
            ->post(route('student.drills.store'), ['source' => 'missed', 'count' => 5])
            ->assertRedirect(route('student.drills.index'))
            ->assertSessionHasErrors('count');

        // Completed drill with Q1 unanswered leaves Q1 Cleared; then missing Q1 in a drill without checked_at
        // falls back to completed_at and re-opens Q1 as Unresolved while Q2 stays Cleared
        PracticeDrill::create([
            'user_id' => $student->id,
            'source' => 'all',
            'section_type' => 'math',
            'question_ids' => [$q1->id],
            'answers' => [],
            'correct_count' => 0,
            'total_questions' => 1,
            'status' => 'completed',
            'completed_at' => now()->subMinutes(90),
        ]);
        $this->actingAs($student)->get(route('student.error-log'))
            ->assertOk()
            ->assertDontSee('Question 1');

        PracticeDrill::create([
            'user_id' => $student->id,
            'source' => 'all',
            'section_type' => 'math',
            'question_ids' => [$q1->id],
            'answers' => [
                (string) $q1->id => ['answer' => 'B', 'is_correct' => false],
            ],
            'correct_count' => 0,
            'total_questions' => 1,
            'status' => 'completed',
            'completed_at' => now()->subHour(),
        ]);

        $this->actingAs($student)->get(route('student.error-log'))
            ->assertOk()
            ->assertSee('Question 1')
            ->assertDontSee('Question 2');

        $this->actingAs($student)->get(route('student.error-log', ['status' => 'cleared']))
            ->assertOk()
            ->assertSee('Question 2')
            ->assertDontSee('Question 1');

        $this->actingAs($student)
            ->post(route('student.drills.store'), ['source' => 'missed', 'count' => 10])
            ->assertRedirect();

        $reopenedDrill = PracticeDrill::where('user_id', $student->id)->latest('id')->firstOrFail();
        $this->assertSame([$q1->id], array_map('intval', $reopenedDrill->question_ids));

        // Answering Q1 correctly in a later completed UserTest retake clears Q1 again
        $retake = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $fixture['test']->id,
            'status' => 'completed',
            'attempt_type' => 'full',
            'completed_at' => now()->subMinutes(30),
        ]);
        UserTestAnswer::create([
            'user_test_id' => $retake->id,
            'module_id' => $fixture['module']->id,
            'question_id' => $q1->id,
            'selected_answer' => 'A',
            'is_correct' => true,
        ]);

        $this->actingAs($student)->get(route('student.error-log'))
            ->assertOk()
            ->assertSee('All caught up — zero unresolved mistakes')
            ->assertDontSee('Question 1');

        // Missing Q1 in an even later completed UserTest re-opens it once more
        $laterMiss = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $fixture['test']->id,
            'status' => 'completed',
            'attempt_type' => 'full',
            'completed_at' => now()->subMinutes(10),
        ]);
        UserTestAnswer::create([
            'user_test_id' => $laterMiss->id,
            'module_id' => $fixture['module']->id,
            'question_id' => $q1->id,
            'selected_answer' => 'B',
            'is_correct' => false,
        ]);

        $this->actingAs($student)->get(route('student.error-log'))
            ->assertOk()
            ->assertSee('Question 1');
    }

    public function test_target_exam_date_partial_updates_validation_and_countdown_rendering(): void
    {
        $teacher = User::factory()->teacher()->create();
        $student = User::factory()->student()->create([
            'target_score' => null,
            'target_exam_date' => null,
        ]);
        $test = Test::create([
            'title' => 'Pacing Practice Test',
            'test_type' => Test::TYPE_FULL,
            'status' => 'active',
        ]);
        UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'status' => 'completed',
            'attempt_type' => 'full',
            'total_score' => 1380,
            'score_reading_writing' => 680,
            'score_math' => 700,
            'completed_at' => now()->subDay(),
        ]);

        // Unset exam date shows subtle link on /home
        $this->actingAs($student)->get('/home')
            ->assertOk()
            ->assertSee('Set SAT exam date');

        // Rejects past date, ISO timestamp offset bypass, and dates > +2 years
        $this->actingAs($student)->postJson(route('student.progress.goal'), [
            'target_exam_date' => now('Asia/Ho_Chi_Minh')->subDay()->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('target_exam_date');

        $this->actingAs($student)->postJson(route('student.progress.goal'), [
            'target_exam_date' => now('Asia/Ho_Chi_Minh')->subDay()->toDateString().'T18:00:00Z',
        ])->assertStatus(422)->assertJsonValidationErrors('target_exam_date');

        $this->actingAs($student)->postJson(route('student.progress.goal'), [
            'target_exam_date' => now('Asia/Ho_Chi_Minh')->addYears(2)->addDay()->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('target_exam_date');

        // Accepts exact today (test day = 0 days) and +2 years boundaries, and renders test-day chip
        $todayStr = now('Asia/Ho_Chi_Minh')->toDateString();
        $todayMonth = now('Asia/Ho_Chi_Minh')->format('M');
        $this->actingAs($student)->postJson(route('student.progress.goal'), [
            'target_exam_date' => $todayStr,
        ])->assertOk()
            ->assertJsonPath('countdown.state', 'today')
            ->assertJsonPath('countdown.days', 0)
            ->assertJsonPath('countdown.text', "SAT test day · {$todayMonth} SAT");

        $this->actingAs($student)->get('/home')
            ->assertOk()
            ->assertSee("SAT test day · {$todayMonth} SAT");

        $maxDateStr = now('Asia/Ho_Chi_Minh')->addYears(2)->toDateString();
        $this->actingAs($student)->postJson(route('student.progress.goal'), [
            'target_exam_date' => $maxDateStr,
        ])->assertOk()->assertJsonPath('target_exam_date', $maxDateStr);

        // Empty string clears target_exam_date cleanly via ConvertEmptyStringsToNull
        $this->actingAs($student)->postJson(route('student.progress.goal'), [
            'target_exam_date' => '',
        ])->assertOk()->assertJsonPath('target_exam_date', null)->assertJsonPath('countdown', null);

        // Save target_score alone, then save target_exam_date alone — partial updates preserve each other
        $examDate = now('Asia/Ho_Chi_Minh')->addDays(42);
        $examMonth = $examDate->format('M');

        $this->actingAs($student)->postJson(route('student.progress.goal'), [
            'target_score' => 1496,
        ])->assertOk()
            ->assertJson([
                'success' => true,
                'target_score' => 1500,
                'target_exam_date' => null,
                'countdown' => null,
            ]);

        $this->actingAs($student)->postJson(route('student.progress.goal'), [
            'target_exam_date' => $examDate->toDateString(),
        ])->assertOk()
            ->assertJson([
                'success' => true,
                'target_score' => 1500,
                'target_exam_date' => $examDate->toDateString(),
                'countdown' => [
                    'state' => 'upcoming',
                    'days' => 42,
                    'text' => "42 days to {$examMonth} SAT · +120 pts to 1500",
                ],
            ]);

        // Updating target_score again preserves target_exam_date
        $this->actingAs($student)->postJson(route('student.progress.goal'), [
            'target_score' => 1520,
        ])->assertOk()
            ->assertJsonPath('target_exam_date', $examDate->toDateString())
            ->assertJsonPath('countdown.text', "42 days to {$examMonth} SAT · +140 pts to 1520");

        // Renders countdown chip on /home, /progress-analytics, and read-only teacher student progress view
        $expectedChip = "42 days to {$examMonth} SAT · +140 pts to 1520";
        $this->actingAs($student)->get('/home')
            ->assertOk()
            ->assertSee($expectedChip);

        $this->actingAs($student)->get(route('student.progress'))
            ->assertOk()
            ->assertSee($expectedChip)
            ->assertSee('Target SAT exam date');

        $classroom = Classroom::create(['owner_id' => $teacher->id, 'name' => 'SAT Spring Cohort']);
        ClassroomMembership::create([
            'classroom_id' => $classroom->id,
            'student_id' => $student->id,
            'status' => 'active',
            'decided_at' => now(),
        ]);

        // Independent practice is private by default, so teacher sees goal-only countdown until shared
        $this->actingAs($teacher)->get(route('teacher.classes.students.progress', [$classroom, $student]))
            ->assertOk()
            ->assertSee("42 days to {$examMonth} SAT · Goal 1520")
            ->assertSee($examDate->format('M j, Y'));

        // Past exam date renders calm update prompt without negative days
        $pastDate = now()->subDays(10);
        $student->forceFill(['target_exam_date' => $pastDate->toDateString()])->save();

        $this->actingAs($student)->get('/home')
            ->assertOk()
            ->assertSee($pastDate->format('M Y').' SAT passed · Update exam date')
            ->assertDontSee('-10 days');

        // Clearing target_exam_date sets it to null while preserving target_score
        $this->actingAs($student)->postJson(route('student.progress.goal'), [
            'target_exam_date' => null,
        ])->assertOk()
            ->assertJson([
                'success' => true,
                'target_score' => 1520,
                'target_exam_date' => null,
                'countdown' => null,
            ]);
    }

    public function test_teacher_keeps_consistent_side_rail_and_progress_renders_custom_date_picker(): void
    {
        config(['commerce.enabled' => true]);
        $teacher = User::factory()->teacher()->create(['teacher_approval_status' => 'approved']);
        $student = User::factory()->student()->create();

        foreach ([
            route('commerce.store'),
            route('student.progress'),
            route('student.scores.index'),
            route('test.preview'),
        ] as $url) {
            $this->actingAs($teacher)->get($url)
                ->assertOk()
                ->assertSee('Exam Sessions')
                ->assertSee('Test Builder')
                ->assertDontSee('Practice Drills')
                ->assertDontSee('Error Log');
        }

        $expectedChip = SatExamSchedule::upcomingDates()[0]['short'];
        $this->actingAs($student)->get(route('student.progress'))
            ->assertOk()
            ->assertSee('dsDatePicker', false)
            ->assertSee('id="input-target-exam-date"', false)
            ->assertSee('aria-haspopup="dialog"', false)
            ->assertSee($expectedChip);
    }

    public function test_cleared_question_ids_normalizes_across_canonical_snapshots(): void
    {
        $student = User::factory()->student()->create();
        $test = Test::create([
            'title' => 'Snapshot Mastery Test',
            'test_type' => Test::TYPE_FULL,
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
            'key' => 'SNAP_M1',
            'module_number' => 1,
            'difficulty_level' => Module::DIFFICULTY_STANDARD,
            'duration_minutes' => 35,
            'total_questions' => 22,
            'order' => 1,
        ]);

        $canonical = Question::create([
            'section_type' => Section::TYPE_MATH,
            'stem' => 'Canonical Base Question',
            'question_type' => Question::TYPE_MCQ,
            'skill_domain' => 'algebra',
            'is_snapshot' => false,
        ]);
        $v1 = Question::create([
            'section_type' => Section::TYPE_MATH,
            'stem' => 'Snapshot V1',
            'question_type' => Question::TYPE_MCQ,
            'skill_domain' => 'algebra',
            'is_snapshot' => true,
            'canonical_question_id' => $canonical->id,
        ]);
        $v2 = Question::create([
            'section_type' => Section::TYPE_MATH,
            'stem' => 'Snapshot V2',
            'question_type' => Question::TYPE_MCQ,
            'skill_domain' => 'algebra',
            'is_snapshot' => true,
            'canonical_question_id' => $canonical->id,
        ]);

        $missAttempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'status' => 'completed',
            'attempt_type' => 'full',
            'completed_at' => now()->subMinutes(30),
        ]);
        UserTestAnswer::create([
            'user_test_id' => $missAttempt->id,
            'module_id' => $module->id,
            'question_id' => $v1->id,
            'selected_answer' => 'B',
            'is_correct' => false,
        ]);

        $passAttempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'status' => 'completed',
            'attempt_type' => 'full',
            'completed_at' => now()->subMinutes(10),
        ]);
        UserTestAnswer::create([
            'user_test_id' => $passAttempt->id,
            'module_id' => $module->id,
            'question_id' => $v2->id,
            'selected_answer' => 'A',
            'is_correct' => true,
        ]);

        $this->assertSame([$v1->id], UserTestAnswer::clearedQuestionIds($student, [$v1->id]));

        // Missing canonical base question later re-opens v1
        PracticeDrill::create([
            'user_id' => $student->id,
            'source' => 'all',
            'section_type' => 'math',
            'question_ids' => [$canonical->id],
            'answers' => [
                (string) $canonical->id => [
                    'answer' => 'C',
                    'is_correct' => false,
                    'checked_at' => now()->subMinutes(5)->toIso8601String(),
                ],
            ],
            'correct_count' => 0,
            'total_questions' => 1,
            'status' => 'completed',
            'completed_at' => now()->subMinutes(5),
        ]);

        $this->assertSame([], UserTestAnswer::clearedQuestionIds($student, [$v1->id]));
    }
}
