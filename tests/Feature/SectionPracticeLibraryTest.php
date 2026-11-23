<?php

namespace Tests\Feature;

use App\Models\AnswerChoice;
use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\Module;
use App\Models\Passage;
use App\Models\Question;
use App\Models\Section;
use App\Models\Test;
use App\Models\User;
use App\Models\UserTest;
use App\Models\UserTestMergeAlias;
use App\Services\AttemptEngine;
use App\Services\SatScoringPipeline;
use App\Services\TestManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SectionPracticeLibraryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{test: Test, draft: Test, admin: User, rw_m1: Module, rw_m2: Module, math_m1: Module, math_m2: Module}
     */
    private function createMultiSectionTest(string $title = 'SAT Practice Test 1'): array
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $manager = app(TestManagementService::class);
        $draft = $manager->generateFullSatStructure($title, Test::TYPE_FULL, $admin->id);
        $draft->update(['is_public' => true]);

        foreach ($draft->sections as $section) {
            foreach ($section->modules as $module) {
                $passage = $section->type === Section::TYPE_RW
                    ? Passage::create(['content' => "Passage {$section->type} M{$module->module_number}"])
                    : null;

                $q = Question::create([
                    'stem' => "Question {$section->type} M{$module->module_number}",
                    'passage_id' => $passage?->id,
                    'section_type' => $section->type,
                    'question_type' => Question::TYPE_MCQ,
                    'difficulty' => 'medium',
                    'skill_domain' => $section->type === Section::TYPE_RW ? 'standard_english_conventions' : 'algebra',
                    'skill_subdomain' => $section->type === Section::TYPE_RW ? 'boundaries' : 'linear_equations_in_one_variable',
                    'created_by' => $admin->id,
                    'is_complete' => true,
                ]);

                foreach (['A', 'B', 'C', 'D'] as $idx => $label) {
                    AnswerChoice::create([
                        'question_id' => $q->id,
                        'label' => $label,
                        'content' => "Choice {$label}",
                        'is_correct' => $label === 'A',
                        'order' => $idx + 1,
                    ]);
                }

                $module->questions()->attach($q->id, ['position' => 1]);
                $module->update(['total_questions' => 1]);
            }
        }

        // Convert to custom_test with both sections so TestManagementService::publishTest succeeds with 1 question/module
        $draft->update(['test_type' => Test::TYPE_CUSTOM]);
        $published = $manager->publishTest($draft->fresh('sections.modules.questions'), $admin);
        $published->load('sections.modules.questions');

        return [
            'test' => $published,
            'draft' => $draft,
            'admin' => $admin,
            'rw_m1' => $published->sections->firstWhere('type', Section::TYPE_RW)->modules->firstWhere('module_number', 1),
            'rw_m2' => $published->sections->firstWhere('type', Section::TYPE_RW)->modules->firstWhere('module_number', 2),
            'math_m1' => $published->sections->firstWhere('type', Section::TYPE_MATH)->modules->firstWhere('module_number', 1),
            'math_m2' => $published->sections->firstWhere('type', Section::TYPE_MATH)->modules->firstWhere('module_number', 2),
        ];
    }

    private function completeSectionAttempt(
        User $student,
        Test $test,
        Module $firstModule,
        Module $secondModule,
        string $sectionType,
        int $score,
    ): UserTest {
        $attempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'section',
            'section_type' => $sectionType,
            'status' => 'in_progress',
            'current_module_id' => $firstModule->id,
        ]);

        $this->mock(SatScoringPipeline::class, function ($mock) use ($sectionType, $score) {
            $payload = $sectionType === Section::TYPE_RW
                ? ['score_reading_writing' => $score]
                : ['score_math' => $score];
            $mock->shouldReceive('scoreAttempt')->andReturn($payload);
        });

        $engine = app(AttemptEngine::class);
        $engine->scoreAndAdvance($attempt->id, $firstModule->id, false);
        $engine->scoreAndAdvance($attempt->id, $secondModule->id, false);

        return $attempt->fresh();
    }

    public function test_student_can_start_section_practice_and_see_mode_options(): void
    {
        $student = User::factory()->student()->create();
        $setup = $this->createMultiSectionTest('Section Options Test');
        /** @var Test $test */
        $test = $setup['test'];

        $this->actingAs($student)
            ->getJson(route('engine.test.attempt-options', $test->id))
            ->assertOk()
            ->assertJsonPath('supports_section_practice', true)
            ->assertJsonPath('recommended_scope', 'full')
            ->assertJsonPath('merge_state.requires_merge', false)
            ->assertJsonPath('scopes.reading_writing.first_module_ulid', $setup['rw_m1']->ulid)
            ->assertJsonPath('scopes.math.first_module_ulid', $setup['math_m1']->ulid);

        $response = $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'fresh',
                'confirm_fresh' => true,
                'section_type' => 'reading_writing',
            ])
            ->assertOk()
            ->assertJsonPath('attempt_type', 'section')
            ->assertJsonPath('section_type', 'reading_writing')
            ->assertJsonPath('first_module_ulid', $setup['rw_m1']->ulid);

        $this->assertDatabaseHas('user_tests', [
            'ulid' => $response->json('user_test_ulid'),
            'user_id' => $student->id,
            'attempt_type' => 'section',
            'section_type' => 'reading_writing',
            'current_module_id' => $setup['rw_m1']->id,
        ]);
    }

    public function test_concurrent_in_progress_section_slots_and_conflict_replacement(): void
    {
        $student = User::factory()->student()->create();
        $setup = $this->createMultiSectionTest('Concurrent Sections Test');
        /** @var Test $test */
        $test = $setup['test'];

        $rwStart = $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'fresh',
                'section_type' => 'reading_writing',
            ])
            ->assertOk();
        $rwId = $rwStart->json('user_test_id');

        // Starting Math while RW is in_progress does NOT conflict and leaves RW in_progress
        $mathStart = $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'fresh',
                'section_type' => 'math',
            ])
            ->assertOk()
            ->assertJsonPath('first_module_ulid', $setup['math_m1']->ulid);
        $mathId = $mathStart->json('user_test_id');

        $this->assertSame('in_progress', UserTest::findOrFail($rwId)->status);
        $this->assertSame('in_progress', UserTest::findOrFail($mathId)->status);

        // Library renders both concurrent resume cards clearly labeled
        $this->actingAs($student)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSee('R&amp;W Section', false)
            ->assertSee('Math Section');

        // Starting fresh RW while RW is already in_progress requires confirm_fresh
        $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'fresh',
                'section_type' => 'reading_writing',
            ])
            ->assertStatus(409);

        // Confirming fresh RW abandons only the old RW attempt; Math stays in_progress
        $rwStart2 = $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'fresh',
                'confirm_fresh' => true,
                'section_type' => 'reading_writing',
            ])
            ->assertOk();

        $this->assertSame('abandoned', UserTest::findOrFail($rwId)->status);
        $this->assertSame('in_progress', UserTest::findOrFail($mathId)->status);
        $this->assertSame('in_progress', UserTest::findOrFail($rwStart2->json('user_test_id'))->status);

        // Starting fresh Full Test conflicts with both section attempts until confirmed
        $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'fresh',
            ])
            ->assertStatus(409);

        $fullStart = $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'fresh',
                'confirm_fresh' => true,
            ])
            ->assertOk()
            ->assertJsonPath('attempt_type', 'full');

        $this->assertSame('abandoned', UserTest::findOrFail($mathId)->status);
        $this->assertSame('abandoned', UserTest::findOrFail($rwStart2->json('user_test_id'))->status);
        $this->assertSame('in_progress', UserTest::findOrFail($fullStart->json('user_test_id'))->status);
    }

    public function test_single_rw_and_math_auto_merge_on_second_completion_and_premerge_ui_links_remaining(): void
    {
        $student = User::factory()->student()->create();
        $setup = $this->createMultiSectionTest('Auto Merge Pair Test');
        /** @var Test $test */
        $test = $setup['test'];

        $rwAttempt = $this->completeSectionAttempt(
            $student,
            $test,
            $setup['rw_m1'],
            $setup['rw_m2'],
            Section::TYPE_RW,
            620,
        );

        $this->actingAs($student)
            ->getJson(route('engine.test.attempt-options', $test->id))
            ->assertOk()
            ->assertJsonPath('recommended_scope', 'math')
            ->assertJsonPath('scopes.math.completes_full_test', true)
            ->assertJsonPath('merge_state.requires_merge', false);

        // Test library card shows partial state and CTA to continue Math
        $this->actingAs($student)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSee('1/2 Sections')
            ->assertSee('Continue Math');

        // Score report shows button to practice remaining Math section
        $this->actingAs($student)
            ->get(route('student.scores.show', $rwAttempt))
            ->assertOk()
            ->assertSee('Practice Math section')
            ->assertSee('test_id='.$test->id.'&amp;section=math', false);

        // Completing Math auto-merges into a single 1300 Full attempt
        $mathAttempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'section',
            'section_type' => Section::TYPE_MATH,
            'status' => 'in_progress',
            'current_module_id' => $setup['math_m1']->id,
        ]);

        $this->mock(SatScoringPipeline::class, function ($mock) {
            $mock->shouldReceive('scoreAttempt')->andReturn(['score_math' => 680]);
        });
        $engine = app(AttemptEngine::class);
        $engine->scoreAndAdvance($mathAttempt->id, $setup['math_m1']->id, false);
        $finalResult = $engine->scoreAndAdvance($mathAttempt->id, $setup['math_m2']->id, false);

        $this->assertArrayNotHasKey('requires_merge', $finalResult);
        $merged = UserTest::findOrFail($rwAttempt->id);
        $this->assertSame('full', $merged->attempt_type);
        $this->assertSame(1300, $merged->total_score);
        $this->assertDatabaseMissing('user_tests', ['id' => $mathAttempt->id]);
    }

    public function test_retaken_section_prompts_user_merge_gates_retake_and_keeps_old_attempt_separate(): void
    {
        $student = User::factory()->student()->create();
        $setup = $this->createMultiSectionTest('Multi Candidate Merge Test');
        /** @var Test $test */
        $test = $setup['test'];

        $rw1 = $this->completeSectionAttempt($student, $test, $setup['rw_m1'], $setup['rw_m2'], Section::TYPE_RW, 600);
        $rw1->forceFill(['completed_at' => now()->subHours(2)])->saveQuietly();

        $rw2 = $this->completeSectionAttempt($student, $test, $setup['rw_m1'], $setup['rw_m2'], Section::TYPE_RW, 680);
        $rw2->forceFill(['completed_at' => now()->subHour()])->saveQuietly();

        // Start & finish Math #1 -> must NOT silently auto-merge because 2 unmerged R&W attempts exist
        $math1 = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'section',
            'section_type' => Section::TYPE_MATH,
            'status' => 'in_progress',
            'current_module_id' => $setup['math_m1']->id,
        ]);
        $this->mock(SatScoringPipeline::class, function ($mock) {
            $mock->shouldReceive('scoreAttempt')->andReturn(['score_math' => 700]);
        });
        $engine = app(AttemptEngine::class);
        $engine->scoreAndAdvance($math1->id, $setup['math_m1']->id, false);
        $result = $engine->scoreAndAdvance($math1->id, $setup['math_m2']->id, false);

        $math1->refresh();
        $this->assertSame('completed', $math1->status);
        $this->assertSame('section', $math1->attempt_type);
        $this->assertTrue($result['requires_merge'] ?? false);
        $this->assertSame(route('student.scores.show', $math1, false), $result['redirect_url']);

        // attemptOptions exposes newest attempts selected by default and requires_merge = true
        $this->actingAs($student)
            ->getJson(route('engine.test.attempt-options', $test->id))
            ->assertOk()
            ->assertJsonPath('merge_state.requires_merge', true)
            ->assertJsonPath('merge_state.default_rw_ulid', $rw2->ulid)
            ->assertJsonPath('merge_state.default_math_ulid', $math1->ulid)
            ->assertJsonCount(2, 'merge_state.rw_candidates')
            ->assertJsonCount(1, 'merge_state.math_candidates');

        // Score report shows the merge picker prompt
        $this->actingAs($student)
            ->get(route('student.scores.show', $math1))
            ->assertOk()
            ->assertSee('You have completed a full test, choose sections to merge score')
            ->assertSee('680 / 800')
            ->assertSee('600 / 800');

        // Fresh retake is blocked with 409 until the student chooses sections to merge
        $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'fresh',
                'confirm_fresh' => true,
                'section_type' => 'math',
            ])
            ->assertStatus(409);

        // Student merges RW #2 (newest) + Math #1
        $mergeRes = $this->actingAs($student)
            ->postJson(route('engine.test.merge-sections', $test->id), [
                'rw_attempt_ulid' => $rw2->ulid,
                'math_attempt_ulid' => $math1->ulid,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'merged')
            ->assertJsonPath('total_score', 1380);

        $merged = UserTest::where('ulid', $mergeRes->json('merged_attempt_ulid'))->firstOrFail();
        $this->assertSame('full', $merged->attempt_type);
        $this->assertSame(1380, $merged->total_score);

        // Old RW #1 remains a separate standalone section attempt in My Scores
        $rw1Fresh = $rw1->fresh();
        $this->assertSame('section', $rw1Fresh->attempt_type);
        $this->assertSame(600, $rw1Fresh->score_reading_writing);
        $visibleIds = UserTest::where('user_id', $student->id)
            ->where('status', 'completed')
            ->excludingAbsorbedSections()
            ->pluck('id');
        $this->assertTrue($visibleIds->contains($rw1->id));
        $this->assertTrue($visibleIds->contains($merged->id));

        // Now student can freely start a fresh retake (Math #2)
        $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'fresh',
                'confirm_fresh' => true,
                'section_type' => 'math',
            ])
            ->assertOk();
    }

    public function test_leftover_old_attempt_after_merge_neither_auto_merges_nor_blocks_new_retake(): void
    {
        $student = User::factory()->student()->create();
        $setup = $this->createMultiSectionTest('Leftover Candidate Test');
        /** @var Test $test */
        $test = $setup['test'];

        // Cycle 1: RW #1 (old, unselected) + RW #2 + Math #1 -> merge RW #2 + Math #1
        $rw1 = $this->completeSectionAttempt($student, $test, $setup['rw_m1'], $setup['rw_m2'], Section::TYPE_RW, 600);
        $rw1->forceFill(['completed_at' => now()->subHours(3)])->saveQuietly();

        $rw2 = $this->completeSectionAttempt($student, $test, $setup['rw_m1'], $setup['rw_m2'], Section::TYPE_RW, 680);
        $rw2->forceFill(['completed_at' => now()->subHours(2)])->saveQuietly();

        $math1 = $this->completeSectionAttempt($student, $test, $setup['math_m1'], $setup['math_m2'], Section::TYPE_MATH, 700);
        $math1->forceFill(['completed_at' => now()->subHour()])->saveQuietly();

        app(AttemptEngine::class)->mergeSelectedSectionAttempts($student, $rw2, $math1);

        $latestAlias = UserTestMergeAlias::where('user_id', $student->id)->latest('id')->firstOrFail();
        $latestAlias->forceFill(['created_at' => now()->subMinutes(10)])->saveQuietly();

        // Cycle 2: Student completes Math #2 (750)
        $math2 = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'section',
            'section_type' => Section::TYPE_MATH,
            'status' => 'in_progress',
            'current_module_id' => $setup['math_m1']->id,
        ]);
        $this->mock(SatScoringPipeline::class, function ($mock) {
            $mock->shouldReceive('scoreAttempt')->andReturn(['score_math' => 750]);
        });
        $engine = app(AttemptEngine::class);
        $engine->scoreAndAdvance($math2->id, $setup['math_m1']->id, false);
        $result = $engine->scoreAndAdvance($math2->id, $setup['math_m2']->id, false);

        // 10B: Must NOT silently auto-merge with old RW #1
        $math2->refresh();
        $this->assertSame('section', $math2->attempt_type);
        $this->assertSame(750, $math2->score_math);
        $this->assertArrayNotHasKey('requires_merge', $result);

        // 10B: Old RW #1 acts only as optional candidate, does NOT block starting fresh RW #3
        $this->actingAs($student)
            ->getJson(route('engine.test.attempt-options', $test->id))
            ->assertOk()
            ->assertJsonPath('merge_state.requires_merge', false)
            ->assertJsonPath('merge_state.can_optional_merge', true)
            ->assertJsonPath('merge_state.rw_candidates.0.ulid', $rw1->ulid)
            ->assertJsonPath('merge_state.rw_candidates.0.is_fresh', false)
            ->assertJsonPath('merge_state.math_candidates.0.ulid', $math2->ulid)
            ->assertJsonPath('merge_state.math_candidates.0.is_fresh', true);

        // Score report offers optional merge banner + Practice R&W CTA without forcing modal
        $this->actingAs($student)
            ->get(route('student.scores.show', $math2))
            ->assertOk()
            ->assertSee('Merge with completed section')
            ->assertSee('Practice Reading &amp; Writing section', false);

        // Student can freely start a new retake (RW #3) without being forced to merge with old RW #1
        $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'fresh',
                'section_type' => 'reading_writing',
            ])
            ->assertOk()
            ->assertJsonPath('section_type', 'reading_writing');
    }

    public function test_versioned_family_carries_merge_state_in_constant_queries(): void
    {
        $student = User::factory()->student()->create();
        $manager = app(TestManagementService::class);

        $setup1 = $this->createMultiSectionTest('Versioned Family Test');
        $v1 = $setup1['test'];
        $this->completeSectionAttempt($student, $v1, $setup1['rw_m1'], $setup1['rw_m2'], Section::TYPE_RW, 630);

        $v2 = $manager->publishTest($setup1['draft']->fresh('sections.modules.questions'), $setup1['admin']);
        $v2->load('sections.modules');

        // Additional published tests to verify batched merge state does not scale 3*N queries
        $extraTests = collect([$v2]);
        for ($i = 2; $i <= 5; $i++) {
            $extra = $this->createMultiSectionTest("Library Test {$i}");
            $this->completeSectionAttempt($student, $extra['test'], $extra['rw_m1'], $extra['rw_m2'], Section::TYPE_RW, 600 + $i);
            $extra['test']->load('sections.modules');
            $extraTests->push($extra['test']);
        }

        // Batch helper runs in <= 3 queries regardless of test count
        DB::flushQueryLog();
        DB::enableQueryLog();
        $batched = app(AttemptEngine::class)->serializeMergeStatesForTests($student->id, $extraTests);
        $batchQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(3, count($batchQueries));
        $this->assertArrayHasKey($v2->id, $batched);
        $this->assertTrue($batched[$v2->id]['has_fresh_rw']);

        // Library renders v2 card with 1/2 Sections partial progress carried over from v1
        $this->actingAs($student)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSee('1/2 Sections')
            ->assertSee('Continue Math');

        // Completing second R&W + Math on v2 puts v2 into Ready to Merge on library card
        $v2RwM1 = $v2->sections->firstWhere('type', Section::TYPE_RW)->modules->firstWhere('module_number', 1);
        $v2RwM2 = $v2->sections->firstWhere('type', Section::TYPE_RW)->modules->firstWhere('module_number', 2);
        $v2MathM1 = $v2->sections->firstWhere('type', Section::TYPE_MATH)->modules->firstWhere('module_number', 1);
        $v2MathM2 = $v2->sections->firstWhere('type', Section::TYPE_MATH)->modules->firstWhere('module_number', 2);
        $this->completeSectionAttempt($student, $v2, $v2RwM1, $v2RwM2, Section::TYPE_RW, 670);
        $this->completeSectionAttempt($student, $v2, $v2MathM1, $v2MathM2, Section::TYPE_MATH, 710);

        $this->actingAs($student)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSee('Ready to Merge')
            ->assertSee('Merge sections');
    }

    public function test_guest_public_trial_rejects_section_type(): void
    {
        $setup = $this->createMultiSectionTest('Guest Trial Gate Test');
        /** @var Test $test */
        $test = $setup['test'];
        config(['public_trial.tests.full' => $test->ulid]);

        $guest = User::factory()->create([
            'role' => 'student',
            'is_guest' => true,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($guest)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'fresh',
                'section_type' => 'reading_writing',
            ])
            ->assertStatus(403);
    }

    public function test_cross_slot_continue_does_not_resume_other_slot(): void
    {
        $student = User::factory()->student()->create();
        $setup = $this->createMultiSectionTest('Cross Slot Continue Test');
        /** @var Test $test */
        $test = $setup['test'];

        // 1. Active full attempt: continue with section_type=math must NOT resume full attempt
        $fullAttempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'full',
            'section_type' => null,
            'status' => 'in_progress',
            'current_module_id' => $setup['rw_m1']->id,
        ]);

        $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'continue',
                'section_type' => 'math',
            ])
            ->assertStatus(409);

        $this->assertSame('in_progress', $fullAttempt->fresh()->status);

        // Switch to active RW section attempt on visible test: continue with section_type=null (full) must NOT resume RW
        $fullAttempt->update(['status' => 'abandoned']);
        $rwAttempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'attempt_type' => 'section',
            'section_type' => Section::TYPE_RW,
            'status' => 'in_progress',
            'current_module_id' => $setup['rw_m1']->id,
        ]);

        $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'continue',
            ])
            ->assertStatus(409);

        // Hidden test with active RW attempt: continue with mismatched slot 404s; matching slot resumes cleanly
        $test->update(['is_public' => false]);

        $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'continue',
                'section_type' => 'math',
            ])
            ->assertStatus(404);

        $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'continue',
            ])
            ->assertStatus(404);

        $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'continue',
                'section_type' => 'reading_writing',
            ])
            ->assertOk()
            ->assertJsonPath('user_test_id', $rwAttempt->id);
    }

    public function test_merge_sections_succeeds_for_soft_deleted_test_version(): void
    {
        $student = User::factory()->student()->create();
        $setup = $this->createMultiSectionTest('Soft Deleted Merge Target');
        /** @var Test $test */
        $test = $setup['test'];

        $rw1 = $this->completeSectionAttempt($student, $test, $setup['rw_m1'], $setup['rw_m2'], Section::TYPE_RW, 610);
        $rw2 = $this->completeSectionAttempt($student, $test, $setup['rw_m1'], $setup['rw_m2'], Section::TYPE_RW, 690);
        $math1 = $this->completeSectionAttempt($student, $test, $setup['math_m1'], $setup['math_m2'], Section::TYPE_MATH, 720);

        $test->delete();

        $this->actingAs($student)
            ->postJson(route('engine.test.merge-sections', $test->id), [
                'rw_attempt_ulid' => $rw2->ulid,
                'math_attempt_ulid' => $math1->ulid,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'merged')
            ->assertJsonPath('total_score', 1410);
    }

    public function test_full_and_absorbed_section_score_reports_do_not_show_merge_banner_or_modal(): void
    {
        $student = User::factory()->student()->create();
        $setup = $this->createMultiSectionTest('Score Report Merge Visibility');
        /** @var Test $test */
        $test = $setup['test'];

        // Leave an unmerged RW #1 + complete an assigned Math #1 & self-study RW #2, then merge RW #2 + Math #1
        $teacher = $setup['admin'];
        $classroom = Classroom::create([
            'owner_id' => $teacher->id,
            'name' => 'Section Merge Classroom',
            'code' => 'SMRG101',
            'status' => 'active',
        ]);
        $assignment = Assignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher->id,
            'test_id' => $test->id,
            'assign_type' => 'section',
            'section_type' => Section::TYPE_MATH,
            'title' => 'Assigned Math Section',
            'attempt_limit' => 1,
            'status' => 'published',
            'published_at' => now(),
        ]);

        $rw1 = $this->completeSectionAttempt($student, $test, $setup['rw_m1'], $setup['rw_m2'], Section::TYPE_RW, 590);
        $rw1->forceFill(['completed_at' => now()->subHours(3)])->saveQuietly();

        $rw2 = $this->completeSectionAttempt($student, $test, $setup['rw_m1'], $setup['rw_m2'], Section::TYPE_RW, 660);
        $rw2->forceFill(['completed_at' => now()->subHours(2)])->saveQuietly();

        $math1 = $this->completeSectionAttempt($student, $test, $setup['math_m1'], $setup['math_m2'], Section::TYPE_MATH, 700);
        $math1->forceFill(['assignment_id' => $assignment->id, 'completed_at' => now()->subHour()])->saveQuietly();

        $merged = app(AttemptEngine::class)->mergeSelectedSectionAttempts($student, $rw2, $math1);

        $alias = UserTestMergeAlias::where('destination_user_test_id', $merged->id)->firstOrFail();
        $alias->forceFill(['created_at' => now()->subMinutes(10)])->saveQuietly();

        // Also create fresh math #2 so unmerged rw1 + math2 CAN optional-merge on unmerged section reports
        $this->completeSectionAttempt($student, $test, $setup['math_m1'], $setup['math_m2'], Section::TYPE_MATH, 730);

        // Full score report must never render the section merge banner/modal or remaining section CTA
        $this->actingAs($student)
            ->get(route('student.scores.show', $merged))
            ->assertOk()
            ->assertDontSee('id="sectionMergeModal"', false)
            ->assertDontSee('btn-banner-section-merge')
            ->assertDontSee('btn-open-section-merge');

        // Absorbed section report kept visible (assignment-backed) must also suppress merge UI
        $this->actingAs($student)
            ->get(route('student.scores.show', $math1->fresh()))
            ->assertOk()
            ->assertDontSee('id="sectionMergeModal"', false)
            ->assertDontSee('btn-banner-section-merge')
            ->assertDontSee('btn-open-section-merge')
            ->assertDontSee('btn-practice-remaining-section');
    }

    public function test_single_section_module_only_keeps_home_redirect_and_completed_card_state(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $student = User::factory()->student()->create();
        $manager = app(TestManagementService::class);
        $draft = $manager->generateFullSatStructure('Single Module Test', Test::TYPE_MODULE_ONLY, $admin->id);
        $draft->update(['is_public' => true]);
        $section = $draft->sections()->firstOrFail();
        $module = $section->modules()->firstOrFail();
        $passage = $section->type === Section::TYPE_RW ? Passage::create(['content' => 'Passage text']) : null;
        $q = Question::create([
            'stem' => 'Question stem',
            'passage_id' => $passage?->id,
            'section_type' => $section->type,
            'question_type' => Question::TYPE_MCQ,
            'difficulty' => 'medium',
            'skill_domain' => $section->type === Section::TYPE_RW ? 'standard_english_conventions' : 'algebra',
            'skill_subdomain' => $section->type === Section::TYPE_RW ? 'boundaries' : 'linear_equations_in_one_variable',
            'created_by' => $admin->id,
            'is_complete' => true,
        ]);
        foreach (['A', 'B', 'C', 'D'] as $idx => $label) {
            AnswerChoice::create([
                'question_id' => $q->id,
                'label' => $label,
                'content' => "Choice {$label}",
                'is_correct' => $label === 'A',
                'order' => $idx + 1,
            ]);
        }
        $module->questions()->attach($q->id, ['position' => 1]);
        $module->update(['total_questions' => 1]);

        $test = $manager->publishTest($draft->fresh('sections.modules.questions'), $admin);
        $publishedModule = $test->sections()->firstOrFail()->modules()->firstOrFail();

        $start = $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), ['mode' => 'fresh'])
            ->assertOk();

        $attempt = UserTest::findOrFail($start->json('user_test_id'));
        $this->mock(SatScoringPipeline::class, function ($mock) {
            $mock->shouldReceive('scoreAttempt')->andReturn(['score_reading_writing' => 640]);
        });
        $result = app(AttemptEngine::class)->scoreAndAdvance($attempt->id, $publishedModule->id, false);

        $this->assertSame(route('home', [], false), $result['redirect_url']);
        $this->assertArrayNotHasKey('requires_merge', $result);

        $this->actingAs($student)
            ->getJson(route('engine.test.attempt-options', $test->id))
            ->assertOk()
            ->assertJsonPath('supports_section_practice', false)
            ->assertJsonPath('merge_state.has_fresh_rw', false)
            ->assertJsonPath('merge_state.requires_merge', false);

        $this->actingAs($student)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSee('Completed')
            ->assertSee('Retake test')
            ->assertDontSee('1/2 Sections')
            ->assertDontSee('Continue Math');
    }

    public function test_requires_merge_coexisting_with_in_progress_slot_keeps_merge_state_accessible(): void
    {
        $student = User::factory()->student()->create();
        $setup = $this->createMultiSectionTest('Coexisting Active & Merge State');
        /** @var Test $test */
        $test = $setup['test'];

        $this->completeSectionAttempt($student, $test, $setup['rw_m1'], $setup['rw_m2'], Section::TYPE_RW, 600);
        $this->completeSectionAttempt($student, $test, $setup['rw_m1'], $setup['rw_m2'], Section::TYPE_RW, 670);

        $rw3Start = $this->actingAs($student)
            ->postJson(route('engine.test.start', $test->id), [
                'mode' => 'fresh',
                'section_type' => 'reading_writing',
            ])
            ->assertOk();

        $this->completeSectionAttempt($student, $test, $setup['math_m1'], $setup['math_m2'], Section::TYPE_MATH, 710);

        $this->actingAs($student)
            ->getJson(route('engine.test.attempt-options', $test->id))
            ->assertOk()
            ->assertJsonPath('merge_state.requires_merge', true)
            ->assertJsonPath('scopes.reading_writing.in_progress.ulid', $rw3Start->json('user_test_ulid'));
    }
}
