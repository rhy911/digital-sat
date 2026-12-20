<?php

namespace Tests\Feature;

use App\Models\AnswerChoice;
use App\Models\CommerceOffer;
use App\Models\Module;
use App\Models\Passage;
use App\Models\PracticeDrill;
use App\Models\Question;
use App\Models\QuestionExplanation;
use App\Models\Section;
use App\Models\SprCorrectAnswer;
use App\Models\Test;
use App\Models\TestFamily;
use App\Models\User;
use App\Models\UserTest;
use App\Models\UserTestAnswer;
use App\Services\CommerceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudentPracticeDrillTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_practice_drills(): void
    {
        $guest = User::factory()->create([
            'role' => 'student',
            'is_guest' => true,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($guest)->get(route('student.drills.index'))->assertRedirect();
        $this->actingAs($guest)->post(route('student.drills.store'), [
            'source' => 'all',
            'count' => 5,
        ])->assertRedirect();
    }

    public function test_drill_builder_respects_commerce_entitlements_and_excludes_single_attempt_passes(): void
    {
        config(['commerce.enabled' => true]);

        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $student = User::factory()->student()->create();
        $student->forceFill(['token_balance' => 500])->save();
        $commerce = app(CommerceService::class);

        $freeQuestion = $this->createStandaloneTestWithQuestion($admin, 'Free Catalog Mock', true, 'math', 'algebra', 'easy', 'Free algebra stem');
        CommerceOffer::create(['test_id' => $freeQuestion['test']->id, 'listed' => true, 'is_free' => true]);

        $ownedQuestion = $this->createStandaloneTestWithQuestion($admin, 'Owned Lifetime Mock', false, 'math', 'algebra', 'easy', 'Owned algebra stem');
        $ownedOffer = CommerceOffer::create(['test_id' => $ownedQuestion['test']->id, 'listed' => true, 'is_free' => false]);
        $commerce->purchase($student, ['kind' => 'lifetime', 'method' => 'tokens', 'offer_id' => $ownedOffer->id, 'idempotency_key' => (string) Str::uuid()]);

        $unpaidQuestion = $this->createStandaloneTestWithQuestion($admin, 'Unpaid Paid Mock', true, 'math', 'algebra', 'easy', 'Paid algebra stem');
        CommerceOffer::create(['test_id' => $unpaidQuestion['test']->id, 'listed' => true, 'is_free' => false]);

        $passQuestion = $this->createStandaloneTestWithQuestion($admin, 'Single Pass Mock', false, 'math', 'algebra', 'easy', 'Pass algebra stem');
        $passOffer = CommerceOffer::create(['test_id' => $passQuestion['test']->id, 'listed' => true, 'is_free' => false]);
        $commerce->purchase($student, ['kind' => 'attempt', 'method' => 'tokens', 'offer_id' => $passOffer->id, 'idempotency_key' => (string) Str::uuid()]);

        $privateQuestion = $this->createStandaloneTestWithQuestion($admin, 'Private Mock', false, 'math', 'algebra', 'easy', 'Private algebra stem');

        $family = TestFamily::create(['name' => 'Unpublished Family', 'is_published' => false, 'created_by' => $admin->id]);
        $unpublishedFamilyTest = Test::create([
            'title' => 'Unpublished Family Draft',
            'test_type' => Test::TYPE_FULL,
            'status' => 'active',
            'is_public' => true,
            'test_family_id' => $family->id,
            'version_number' => 1,
            'created_by' => $admin->id,
        ]);
        $unpubSec = Section::create(['test_id' => $unpublishedFamilyTest->id, 'name' => 'Math', 'type' => 'math', 'order' => 1, 'created_by' => $admin->id]);
        $unpubMod = Module::create(['section_id' => $unpubSec->id, 'module_number' => 1, 'difficulty_level' => Module::DIFFICULTY_STANDARD, 'duration_minutes' => 35, 'total_questions' => 1, 'order' => 1, 'created_by' => $admin->id]);
        $unpubMod->sections()->syncWithoutDetaching([$unpubSec->id]);
        $unpubQ = Question::create(['stem' => 'Unpublished family stem', 'question_type' => Question::TYPE_MCQ, 'difficulty' => 'easy', 'section_type' => 'math', 'skill_domain' => 'algebra', 'is_complete' => true, 'created_by' => $admin->id]);
        AnswerChoice::create(['question_id' => $unpubQ->id, 'label' => 'A', 'content' => 'Right', 'is_correct' => true, 'order' => 1]);
        $unpubMod->questions()->attach($unpubQ->id, ['position' => 1]);
        $family->update(['current_published_test_id' => $unpublishedFamilyTest->id]);

        $this->actingAs($student)->get(route('student.drills.index'))
            ->assertOk()
            ->assertSee('Practice Drills');

        $response = $this->actingAs($student)->post(route('student.drills.store'), [
            'source' => 'all',
            'section' => 'math',
            'domain' => 'algebra',
            'difficulty' => 'easy',
            'count' => 10,
        ]);

        $drill = PracticeDrill::where('user_id', $student->id)->firstOrFail();
        $response->assertRedirect(route('student.drills.show', $drill));

        $ids = array_map('intval', $drill->question_ids);
        $this->assertContains($freeQuestion['question']->id, $ids);
        $this->assertContains($ownedQuestion['question']->id, $ids);
        $this->assertNotContains($unpaidQuestion['question']->id, $ids);
        $this->assertNotContains($passQuestion['question']->id, $ids);
        $this->assertNotContains($privateQuestion['question']->id, $ids);
        $this->assertNotContains($unpubQ->id, $ids);
        $this->assertSame(2, $drill->total_questions);

        $this->actingAs($student)
            ->from(route('student.drills.index'))
            ->post(route('student.drills.store'), [
                'source' => 'all',
                'section' => 'reading_writing',
                'difficulty' => 'hard',
                'count' => 5,
            ])
            ->assertRedirect(route('student.drills.index'))
            ->assertSessionHasErrors('count');
    }

    public function test_missed_question_drill_and_error_log_link(): void
    {
        $teacher = User::factory()->teacher()->create();
        $student = User::factory()->student()->create();
        $otherStudent = User::factory()->student()->create();

        $fixture = $this->createStandaloneTestWithQuestion($teacher, 'Completed Review Mock', true, 'reading_writing', 'craft_and_structure', 'medium', 'Missed RW question');
        $correctQ = Question::create([
            'stem' => 'Correct RW question',
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'medium',
            'section_type' => 'reading_writing',
            'skill_domain' => 'craft_and_structure',
            'is_complete' => true,
            'created_by' => $teacher->id,
        ]);
        AnswerChoice::create(['question_id' => $correctQ->id, 'label' => 'A', 'content' => 'Right', 'is_correct' => true, 'order' => 1]);
        $fixture['module']->questions()->attach($correctQ->id, ['position' => 2]);

        $attempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $fixture['test']->id,
            'status' => 'completed',
            'attempt_type' => 'full',
            'completed_at' => now(),
        ]);
        UserTestAnswer::create([
            'user_test_id' => $attempt->id,
            'module_id' => $fixture['module']->id,
            'question_id' => $fixture['question']->id,
            'selected_answer' => 'B',
            'is_correct' => false,
            'time_spent' => 20,
        ]);
        UserTestAnswer::create([
            'user_test_id' => $attempt->id,
            'module_id' => $fixture['module']->id,
            'question_id' => $correctQ->id,
            'selected_answer' => 'A',
            'is_correct' => true,
            'time_spent' => 20,
        ]);

        $otherQ = $this->createStandaloneTestWithQuestion($teacher, 'Other Student Mock', false, 'math', 'algebra', 'hard', 'Other student missed')['question'];
        $otherAttempt = UserTest::create([
            'user_id' => $otherStudent->id,
            'test_id' => $fixture['test']->id,
            'status' => 'completed',
            'attempt_type' => 'full',
            'completed_at' => now(),
        ]);
        UserTestAnswer::create([
            'user_test_id' => $otherAttempt->id,
            'module_id' => $fixture['module']->id,
            'question_id' => $otherQ->id,
            'selected_answer' => 'C',
            'is_correct' => false,
            'time_spent' => 15,
        ]);

        $this->actingAs($student)->get(route('student.error-log'))
            ->assertOk()
            ->assertSee('Practice missed questions')
            ->assertSee(route('student.drills.index', ['source' => 'missed']), false);

        $this->actingAs($student)->post(route('student.drills.store'), [
            'source' => 'missed',
            'count' => 10,
        ])->assertRedirect();

        $drill = PracticeDrill::where('user_id', $student->id)->firstOrFail();
        $this->assertSame([$fixture['question']->id], array_map('intval', $drill->question_ids));
    }

    public function test_drill_session_grades_mcq_and_spr_without_leaking_unanswered_solutions(): void
    {
        $teacher = User::factory()->teacher()->create();
        $student = User::factory()->student()->create();

        $passage = Passage::create(['content' => 'Short science passage for drill.', 'passage_type' => 'single', 'genre' => 'humanities']);
        $mcq = Question::create([
            'passage_id' => $passage->id,
            'stem' => 'Which conclusion follows?',
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'medium',
            'section_type' => 'reading_writing',
            'skill_domain' => 'information_and_ideas',
            'is_complete' => true,
            'created_by' => $teacher->id,
        ]);
        AnswerChoice::create(['question_id' => $mcq->id, 'label' => 'A', 'content' => 'Distractor', 'is_correct' => false, 'order' => 1]);
        AnswerChoice::create(['question_id' => $mcq->id, 'label' => 'B', 'content' => 'Supported choice', 'is_correct' => true, 'order' => 2]);
        QuestionExplanation::create([
            'question_id' => $mcq->id,
            'explanation' => 'Secret drill explanation 7721.',
            'rationale_b' => 'B directly matches the evidence.',
        ]);

        $spr = Question::create([
            'stem' => 'Solve 2x = 1.',
            'question_type' => Question::TYPE_SPR,
            'difficulty' => 'easy',
            'section_type' => 'math',
            'skill_domain' => 'algebra',
            'is_complete' => true,
            'created_by' => $teacher->id,
        ]);
        SprCorrectAnswer::create(['question_id' => $spr->id, 'answer' => '0.5', 'tolerance' => 0.0001]);
        QuestionExplanation::create([
            'question_id' => $spr->id,
            'explanation' => 'Divide both sides by 2.',
        ]);

        $drill = PracticeDrill::create([
            'user_id' => $student->id,
            'source' => 'all',
            'question_ids' => [$mcq->id, $spr->id],
            'answers' => [],
            'correct_count' => 0,
            'total_questions' => 2,
            'status' => 'in_progress',
        ]);

        $this->actingAs($student)->get(route('student.drills.show', $drill))
            ->assertOk()
            ->assertSee('Short science passage for drill.')
            ->assertDontSee('Secret drill explanation 7721.');

        $this->actingAs($student)->postJson(route('student.drills.answer', $drill), [
            'question_id' => $mcq->id,
            'answer' => 'A',
        ])->assertOk()
            ->assertJsonPath('is_correct', false)
            ->assertJsonPath('correct_answer', 'B')
            ->assertJsonPath('correct_count', 0);

        $this->actingAs($student)->postJson(route('student.drills.answer', $drill), [
            'question_id' => $mcq->id,
            'answer' => 'B',
        ])->assertStatus(409);
        $this->assertSame(0, (int) $drill->fresh()->correct_count);

        $this->actingAs($student)->postJson(route('student.drills.answer', $drill), [
            'question_id' => $spr->id,
            'answer' => '1/2',
        ])->assertOk()
            ->assertJsonPath('is_correct', true)
            ->assertJsonPath('correct_answer', '0.5')
            ->assertJsonPath('correct_count', 1);

        $this->actingAs($student)->post(route('student.drills.complete', $drill))
            ->assertRedirect(route('student.drills.show', $drill));

        $this->assertSame('completed', $drill->fresh()->status);
        $this->assertNotNull($drill->fresh()->completed_at);
        $this->assertDatabaseCount('user_tests', 0);

        $this->actingAs($student)->get(route('student.drills.show', $drill))
            ->assertOk()
            ->assertSee('Drill complete: 1 of 2 correct (50%)')
            ->assertSee('Secret drill explanation 7721.');

        $this->actingAs($student)->postJson(route('student.drills.answer', $drill), [
            'question_id' => $mcq->id,
            'answer' => 'B',
        ])->assertStatus(409);
    }

    public function test_drill_endpoints_are_owner_only_and_owner_can_delete(): void
    {
        $owner = User::factory()->student()->create();
        $stranger = User::factory()->student()->create();

        $drill = PracticeDrill::create([
            'user_id' => $owner->id,
            'source' => 'all',
            'question_ids' => [],
            'answers' => [],
            'correct_count' => 0,
            'total_questions' => 0,
            'status' => 'in_progress',
        ]);

        $this->actingAs($stranger)->get(route('student.drills.show', $drill))->assertForbidden();
        $this->actingAs($stranger)->postJson(route('student.drills.answer', $drill), ['question_id' => 1, 'answer' => 'A'])->assertForbidden();
        $this->actingAs($stranger)->post(route('student.drills.complete', $drill))->assertForbidden();
        $this->actingAs($stranger)->delete(route('student.drills.destroy', $drill))->assertForbidden();

        $this->actingAs($owner)->delete(route('student.drills.destroy', $drill))
            ->assertRedirect(route('student.drills.index'));
        $this->assertDatabaseMissing('practice_drills', ['id' => $drill->id]);
    }

    /** @return array{test: Test, section: Section, module: Module, question: Question} */
    private function createStandaloneTestWithQuestion(
        User $creator,
        string $title,
        bool $isPublic,
        string $sectionType,
        string $domain,
        string $difficulty,
        string $stem
    ): array {
        $test = Test::create([
            'title' => $title,
            'test_type' => Test::TYPE_FULL,
            'status' => 'active',
            'is_public' => $isPublic,
            'created_by' => $creator->id,
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => $sectionType === 'math' ? 'Math' : 'Reading and Writing',
            'type' => $sectionType,
            'order' => 1,
            'created_by' => $creator->id,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'module_number' => 1,
            'difficulty_level' => Module::DIFFICULTY_STANDARD,
            'duration_minutes' => 35,
            'total_questions' => 1,
            'order' => 1,
            'created_by' => $creator->id,
        ]);
        $module->sections()->syncWithoutDetaching([$section->id]);

        $question = Question::create([
            'stem' => $stem,
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => $difficulty,
            'section_type' => $sectionType,
            'skill_domain' => $domain,
            'is_complete' => true,
            'created_by' => $creator->id,
        ]);
        AnswerChoice::create(['question_id' => $question->id, 'label' => 'A', 'content' => 'Correct', 'is_correct' => true, 'order' => 1]);
        AnswerChoice::create(['question_id' => $question->id, 'label' => 'B', 'content' => 'Wrong', 'is_correct' => false, 'order' => 2]);
        $module->questions()->attach($question->id, ['position' => 1]);

        return ['test' => $test, 'section' => $section, 'module' => $module, 'question' => $question];
    }
}
