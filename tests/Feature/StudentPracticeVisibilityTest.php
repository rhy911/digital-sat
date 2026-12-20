<?php

namespace Tests\Feature;

use App\Models\AnswerChoice;
use App\Models\Module;
use App\Models\Passage;
use App\Models\Question;
use App\Models\Section;
use App\Models\Test;
use App\Models\User;
use App\Models\UserTest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentPracticeVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_choose_test_only_lists_public_active_tests(): void
    {
        $student = User::factory()->create([
            'role' => 'student',
            'email_verified_at' => now(),
        ]);

        $privateTest = $this->createPracticeTest('Admin Private Active Test', false);
        $publicTest = $this->createPracticeTest('Admin Public Active Test', true);

        $response = $this->actingAs($student)->get(route('home.practice'));

        $response->assertOk();
        $response->assertDontSee($privateTest->title);
        $response->assertSee($publicTest->title);
    }

    public function test_full_length_library_card_shows_standard_duration_instead_of_stale_saved_total(): void
    {
        $student = User::factory()->create([
            'role' => 'student',
            'email_verified_at' => now(),
        ]);

        $test = $this->createPracticeTest('Full Length With Stale Duration', true);
        $test->forceFill(['total_duration_minutes' => 99])->save();
        $test->sections()->first()->modules()->first()->forceFill(['duration_minutes' => 25])->save();

        $response = $this->actingAs($student)->get(route('home.practice'));

        $response->assertOk();
        $response->assertSee('134 min');
        $response->assertDontSee('99 min');
        $this->assertSame(99, $test->fresh()->total_duration_minutes);
    }

    public function test_student_can_take_public_test_module_but_private_module_returns_404(): void
    {
        $student = User::factory()->create([
            'role' => 'student',
            'email_verified_at' => now(),
        ]);

        $privateTest = $this->createPracticeTest('Admin Private Active Test', false);
        $publicTest = $this->createPracticeTest('Admin Public Active Test', true);

        $privateModule = $privateTest->sections()->first()->modules()->first();
        $publicModule = $publicTest->sections()->first()->modules()->first();
        $privateAttempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $privateTest->id,
            'status' => 'in_progress',
            'current_module_id' => $privateModule->id,
        ]);
        $publicAttempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $publicTest->id,
            'status' => 'in_progress',
            'current_module_id' => $publicModule->id,
        ]);

        $this->actingAs($student)
            ->get(route('engine.session', ['ulid' => $privateModule->ulid, 'attempt' => $privateAttempt->ulid]))
            ->assertNotFound();

        $this->actingAs($student)
            ->get(route('engine.session', ['ulid' => $publicModule->ulid, 'attempt' => $publicAttempt->ulid]))
            ->assertOk();
    }

    private function createPracticeTest(string $title, bool $isPublic): Test
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);

        $test = Test::create([
            'title' => $title,
            'test_type' => 'full_length',
            'break_duration_minutes' => 10,
            'status' => 'active',
            'created_by' => $admin->id,
            'is_public' => $isPublic,
        ]);

        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Reading and Writing',
            'type' => Section::TYPE_RW,
            'order' => 1,
            'created_by' => $admin->id,
            'is_public' => false,
        ]);

        $module = Module::create([
            'section_id' => $section->id,
            'key' => 'TEST_' . $test->id . '_RW_M1',
            'module_number' => 1,
            'difficulty_level' => Module::DIFFICULTY_STANDARD,
            'duration_minutes' => 32,
            'total_questions' => 1,
            'order' => 1,
            'created_by' => $admin->id,
            'is_public' => false,
        ]);

        $module->sections()->syncWithoutDetaching([$section->id]);

        $passage = Passage::create([
            'content' => 'A short reading passage.',
            'passage_type' => 'single',
            'genre' => 'humanities',
        ]);

        $question = Question::create([
            'passage_id' => $passage->id,
            'stem' => 'Which choice best supports the claim?',
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'easy',
            'is_pretest' => false,
            'is_complete' => true,
            'section_type' => Section::TYPE_RW,
            'skill_domain' => 'information_and_ideas',
            'created_by' => $admin->id,
        ]);

        foreach (['A', 'B', 'C', 'D'] as $index => $label) {
            AnswerChoice::create([
                'question_id' => $question->id,
                'label' => $label,
                'content' => "Choice {$label}",
                'is_correct' => $index === 0,
                'order' => $index + 1,
            ]);
        }

        $module->questions()->attach($question->id, ['position' => 1]);

        return $test;
    }

    public function test_practice_library_embeds_test_composition_dataset_on_cards(): void
    {
        $student = User::factory()->student()->create();
        $this->createPracticeTest('Composed Library Test', true);

        $this->actingAs($student)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSee('data-composition=', false)
            ->assertSee('Information and Ideas')
            ->assertSee('"easy":1', false);
    }
}
