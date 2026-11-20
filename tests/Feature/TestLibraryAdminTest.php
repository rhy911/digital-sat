<?php

namespace Tests\Feature;

use App\Models\AnswerChoice;
use App\Models\Assignment;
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
use App\Services\TestManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TestLibraryAdminTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $teacher;

    protected User $student;

    protected TestManagementService $testManagement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testManagement = app(TestManagementService::class);
        $this->admin = User::factory()->create([
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);
        $this->teacher = User::factory()->create([
            'role' => 'teacher',
            'email_verified_at' => now(),
        ]);
        $this->student = User::factory()->create([
            'role' => 'student',
            'email_verified_at' => now(),
        ]);
    }

    protected function createPublishedModuleTest(string $title, bool $isPublic = true, ?User $owner = null): Test
    {
        $owner ??= $this->admin;
        $draft = $this->testManagement->generateFullSatStructure($title, Test::TYPE_MODULE_ONLY, $owner->id);
        $draft->update(['is_public' => $isPublic]);

        foreach ($draft->sections as $section) {
            foreach ($section->modules as $module) {
                $passage = $section->type === Section::TYPE_RW
                    ? Passage::create(['content' => "Passage for {$title}"])
                    : null;

                $q = Question::create([
                    'stem' => "Question for {$title}",
                    'passage_id' => $passage?->id,
                    'section_type' => $section->type,
                    'question_type' => Question::TYPE_MCQ,
                    'difficulty' => 'medium',
                    'skill_domain' => $section->type === Section::TYPE_RW ? 'standard_english_conventions' : 'algebra',
                    'skill_subdomain' => $section->type === Section::TYPE_RW ? 'boundaries' : 'linear_equations_in_one_variable',
                    'created_by' => $owner->id,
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
            }
        }

        return $this->testManagement->publishTest($draft->fresh('sections.modules.questions'), $owner);
    }

    public function test_non_admins_cannot_access_library_admin_endpoints_or_controls(): void
    {
        $test = $this->createPublishedModuleTest('Public Test Alpha', true);
        $teacherPrivate = $this->createPublishedModuleTest('Teacher Private Test', false, $this->teacher);

        $this->actingAs($this->student)
            ->postJson(route('admin.test-library.reorder'), ['test_ids' => [$test->id]])
            ->assertForbidden();

        $this->actingAs($this->student)
            ->patchJson(route('admin.test-library.update', $test), ['is_public' => false])
            ->assertForbidden();

        $this->actingAs($this->teacher)
            ->postJson(route('admin.test-library.reorder'), ['test_ids' => [$test->id]])
            ->assertForbidden();

        $this->actingAs($this->teacher)
            ->patchJson(route('admin.test-library.update', $test), ['is_public' => false])
            ->assertForbidden();

        $this->actingAs($this->student)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertDontSee('manageLibraryToggle')
            ->assertDontSee('libraryQuickEditModal');

        $this->actingAs($this->teacher)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertDontSee('manageLibraryToggle')
            ->assertSee($teacherPrivate->title)
            ->assertSee('Hidden');
    }

    public function test_admin_reorders_tests_and_republishing_preserves_order_and_badges(): void
    {
        $t1 = $this->createPublishedModuleTest('Library Order First', true);
        $t2 = $this->createPublishedModuleTest('Library Order Second', true);
        $t3 = $this->createPublishedModuleTest('Library Order Third', true);

        $this->actingAs($this->admin)
            ->postJson(route('admin.test-library.reorder'), [
                'test_ids' => [$t3->id, $t1->id, $t2->id],
            ])
            ->assertOk();

        $this->actingAs($this->admin)
            ->patchJson(route('admin.test-library.update', $t3), [
                'is_featured' => true,
                'library_category' => 'Official Practice',
            ])
            ->assertOk();

        $this->actingAs($this->student)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSeeInOrder([
                'Featured tests',
                'Library Order Third',
                'Official Practice',
                'Library Order Third',
                'Other practice tests',
                'Library Order First',
                'Library Order Second',
            ])
            ->assertSee('Featured')
            ->assertSee('Official Practice');

        // Featuring t2 shows it in both Featured tests AND its group section below
        $this->actingAs($this->admin)
            ->patchJson(route('admin.test-library.update', $t2), [
                'is_featured' => true,
            ])
            ->assertOk();

        // Reordering Featured tests uses featured_order independently without changing group order below
        $this->actingAs($this->admin)
            ->postJson(route('admin.test-library.reorder'), [
                'scope' => 'featured',
                'test_ids' => [$t2->id, $t3->id],
            ])
            ->assertOk();

        $this->actingAs($this->student)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSeeInOrder([
                'Featured tests',
                'Library Order Second',
                'Library Order Third',
                'Official Practice',
                'Library Order Third',
                'Other practice tests',
                'Library Order First',
                'Library Order Second',
            ]);

        // Republish t3 as v2 and confirm library curation survives on the family
        $draft = $t3->family->draftTest;
        $this->testManagement->unpublishTest($draft, $this->admin);
        $v2 = $this->testManagement->publishTest($draft->fresh(), $this->admin);

        $this->assertSame(1, $v2->libraryOrder());
        $this->assertSame(2, $v2->featuredOrder());
        $this->assertTrue($v2->isLibraryFeatured());
        $this->assertSame('Official Practice', $v2->libraryCategory());

        $this->actingAs($this->student)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSeeInOrder([
                'Featured tests',
                'Library Order Second',
                'Library Order Third',
                'Official Practice',
                'Library Order Third',
                'Other practice tests',
                'Library Order First',
                'Library Order Second',
            ]);
    }

    public function test_admin_can_toggle_visibility_live_without_unpublishing_while_keeping_classroom_and_in_progress_access(): void
    {
        $test = $this->createPublishedModuleTest('Live Visibility Test', true);

        // Classroom student enrollment + test attachment
        $classStudent = User::factory()->create(['role' => 'student', 'email_verified_at' => now()]);
        $classroom = Classroom::create(['owner_id' => $this->teacher->id, 'name' => 'SAT Cohort', 'status' => 'active']);
        ClassroomMembership::create([
            'classroom_id' => $classroom->id,
            'student_id' => $classStudent->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $classroom->exclusiveTests()->attach($test->id);

        // General student starts an attempt before the test is hidden
        $startResponse = $this->actingAs($this->student)
            ->postJson(route('engine.test.start', $test->id), ['mode' => 'fresh', 'confirm_fresh' => true])
            ->assertOk();

        $attemptUlid = $startResponse->json('user_test_ulid');
        $moduleUlid = $startResponse->json('first_module_ulid');

        // Student enters the engine once so the attempt has started
        $this->actingAs($this->student)
            ->get(route('engine.session', ['ulid' => $moduleUlid, 'attempt' => $attemptUlid]))
            ->assertOk();

        // Admin hides the test live without unpublishing
        $this->actingAs($this->admin)
            ->patchJson(route('admin.test-library.update', $test), ['is_public' => false])
            ->assertOk()
            ->assertJsonPath('data.is_public', false);

        $this->assertTrue((bool) $test->family->fresh()->is_published);
        $this->assertFalse((bool) $test->family->draftTest->fresh()->is_public);

        // Classroom student still sees it in Available tests
        $this->actingAs($classStudent)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSee('Live Visibility Test');

        // General student still sees it under "Continue where you left off" but cannot start fresh
        $practiceHtml = $this->actingAs($this->student)
            ->get(route('home.practice'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Continue where you left off', $practiceHtml);
        $this->assertStringContainsString('Live Visibility Test', $practiceHtml);

        $this->actingAs($this->student)
            ->getJson(route('engine.test.attempt-options', $test->id))
            ->assertOk()
            ->assertJson([
                'has_in_progress' => true,
                'can_continue' => true,
                'can_start_fresh' => false,
            ]);

        $this->actingAs($this->student)
            ->postJson(route('engine.test.start', $test->id), ['mode' => 'fresh', 'confirm_fresh' => true])
            ->assertNotFound();

        $this->actingAs($this->student)
            ->postJson(route('engine.test.start', $test->id), ['mode' => 'continue'])
            ->assertOk()
            ->assertJsonPath('user_test_ulid', $attemptUlid);

        $this->actingAs($this->student)
            ->get(route('engine.session', ['ulid' => $moduleUlid, 'attempt' => $attemptUlid]))
            ->assertOk();

        // Admin sees hidden test metadata and hidden count cue on /practice
        $this->actingAs($this->admin)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSee('Manage Library (1 hidden)')
            ->assertSee('libraryQuickEditModal');
    }

    public function test_quick_edit_syncs_published_and_draft_and_enforces_test_type_guards(): void
    {
        $test = $this->createPublishedModuleTest('Original Title', true);

        // Direct PUT /admin/tests/{published} still stays immutable (409)
        $this->actingAs($this->admin)
            ->putJson("/admin/tests/{$test->id}", ['title' => 'Should 409'])
            ->assertStatus(409);

        // Quick edit updates metadata + compatible test_type (module_only -> custom_test) on both live and draft
        $this->actingAs($this->admin)
            ->patchJson(route('admin.test-library.update', $test), [
                'title' => 'Updated Library Title',
                'description' => 'Updated summary for students.',
                'library_category' => 'Section Drills',
                'is_featured' => true,
                'is_public' => true,
                'test_type' => Test::TYPE_CUSTOM,
            ])
            ->assertOk()
            ->assertJsonPath('data.title', 'Updated Library Title')
            ->assertJsonPath('data.test_type', Test::TYPE_CUSTOM);

        $this->assertSame('Updated Library Title', $test->fresh()->title);
        $this->assertSame(Test::TYPE_CUSTOM, $test->fresh()->test_type);
        $this->assertSame('Updated Library Title', $test->family->draftTest->fresh()->title);
        $this->assertSame(Test::TYPE_CUSTOM, $test->family->draftTest->fresh()->test_type);
        $this->assertFalse((bool) $test->family->draftTest->fresh()->has_unpublished_changes);

        // Incompatible test_type transition (1-module test -> full_length) fails with 422
        $this->actingAs($this->admin)
            ->patchJson(route('admin.test-library.update', $test), [
                'test_type' => Test::TYPE_FULL,
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['test_type']]);

        // Once an attempt exists, test_type cannot be changed even to a compatible type
        UserTest::create([
            'user_id' => $this->student->id,
            'test_id' => $test->id,
            'status' => 'in_progress',
            'current_module_id' => $test->sections()->first()->modules()->first()->id,
        ]);

        $this->actingAs($this->admin)
            ->patchJson(route('admin.test-library.update', $test), [
                'test_type' => Test::TYPE_MODULE_ONLY,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('test_type');
    }

    public function test_test_type_is_locked_when_assignment_or_exam_session_references_test(): void
    {
        $tWithAssignment = $this->createPublishedModuleTest('Assigned Test', true);
        $classroom = Classroom::create(['owner_id' => $this->teacher->id, 'name' => 'Class A', 'status' => 'active']);
        Assignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $this->teacher->id,
            'test_id' => $tWithAssignment->id,
            'title' => 'HW 1',
            'attempt_limit' => 1,
            'status' => 'published',
            'published_at' => now(),
        ]);

        $this->actingAs($this->admin)
            ->patchJson(route('admin.test-library.update', $tWithAssignment), [
                'test_type' => Test::TYPE_CUSTOM,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('test_type');

        $tWithSession = $this->createPublishedModuleTest('Live Session Test', true);
        ExamSession::create([
            'teacher_id' => $this->teacher->id,
            'test_id' => $tWithSession->id,
            'title' => 'Proctored Session',
            'join_code' => 'ABC123',
            'status' => 'scheduled',
        ]);

        $this->actingAs($this->admin)
            ->patchJson(route('admin.test-library.update', $tWithSession), [
                'test_type' => Test::TYPE_CUSTOM,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('test_type');
    }

    public function test_legacy_unfamilied_active_tests_can_also_be_reordered_and_curated(): void
    {
        $legacyA = Test::create([
            'title' => 'Legacy Test A',
            'test_type' => Test::TYPE_MODULE_ONLY,
            'status' => 'active',
            'created_by' => $this->admin->id,
            'is_public' => true,
        ]);
        $legacyB = Test::create([
            'title' => 'Legacy Test B',
            'test_type' => Test::TYPE_MODULE_ONLY,
            'status' => 'active',
            'created_by' => $this->admin->id,
            'is_public' => true,
        ]);

        $this->actingAs($this->admin)
            ->postJson(route('admin.test-library.reorder'), [
                'test_ids' => [$legacyB->id, $legacyA->id],
            ])
            ->assertOk();

        $this->actingAs($this->admin)
            ->patchJson(route('admin.test-library.update', $legacyB), [
                'library_category' => 'Legacy Set',
                'is_featured' => true,
            ])
            ->assertOk();

        $this->actingAs($this->student)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSeeInOrder(['Legacy Test B', 'Legacy Test A'])
            ->assertSee('Legacy Set');
    }

    public function test_admin_navigation_rail_exposes_test_library_link(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.teacher-applications.index'))
            ->assertOk()
            ->assertSeeInOrder(['Teacher applications', 'Test Library', 'Test Builder'], false)
            ->assertSee('href="'.route('home.practice').'"', false);
    }

    public function test_admin_bulk_group_operations_and_accordion_defaults(): void
    {
        $t1 = $this->createPublishedModuleTest('Group Test One', true);
        $t2 = $this->createPublishedModuleTest('Group Test Two', true);
        $t3 = $this->createPublishedModuleTest('Group Test Three', true);

        // Non-admin forbidden on bulk endpoint
        $this->actingAs($this->student)
            ->postJson(route('admin.test-library.bulk'), [
                'action' => 'set_category',
                'test_ids' => [$t1->id],
                'library_category' => 'Diagnostics',
            ])
            ->assertForbidden();

        // Bulk assign t1 to Diagnostics and t2 to Math Drills
        $this->actingAs($this->admin)
            ->postJson(route('admin.test-library.bulk'), [
                'action' => 'set_category',
                'test_ids' => [$t1->id],
                'library_category' => 'Diagnostics',
            ])
            ->assertOk();

        $this->actingAs($this->admin)
            ->postJson(route('admin.test-library.bulk'), [
                'action' => 'set_category',
                'test_ids' => [$t2->id],
                'library_category' => 'Math Drills',
            ])
            ->assertOk();

        // Reorder groups so Math Drills appears before Diagnostics
        $this->actingAs($this->admin)
            ->postJson(route('admin.test-library.bulk'), [
                'action' => 'reorder_groups',
                'ordered_categories' => ['Math Drills', 'Diagnostics'],
            ])
            ->assertOk();

        // Rename Math Drills -> Quantitative Drills
        $this->actingAs($this->admin)
            ->postJson(route('admin.test-library.bulk'), [
                'action' => 'rename_group',
                'from_category' => 'Math Drills',
                'to_category' => 'Quantitative Drills',
            ])
            ->assertOk();

        // Student has an in-progress attempt on t1 (inside Diagnostics, the 2nd group)
        UserTest::create([
            'user_id' => $this->student->id,
            'test_id' => $t1->id,
            'status' => 'in_progress',
            'current_module_id' => $t1->sections()->first()->modules()->first()->id,
        ]);

        $html = $this->actingAs($this->student)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSeeInOrder(['Quantitative Drills', 'Diagnostics', 'Other practice tests'])
            ->getContent();

        // 1st group (Quantitative Drills) + Diagnostics (has in_progress attempt) open by default; Other practice tests collapsed
        $this->assertMatchesRegularExpression('/data-group-name="Quantitative Drills".*?aria-expanded="true"/s', $html);
        $this->assertMatchesRegularExpression('/data-group-name="Diagnostics".*?aria-expanded="true"/s', $html);
        $this->assertMatchesRegularExpression('/data-is-ungrouped="1".*?aria-expanded="false"/s', $html);

        // Delete (ungroup) Diagnostics moves t1 to Other practice tests without deleting test
        $this->actingAs($this->admin)
            ->postJson(route('admin.test-library.bulk'), [
                'action' => 'delete_group',
                'from_category' => 'Diagnostics',
            ])
            ->assertOk();

        $this->assertNull($t1->fresh()->libraryCategory());
        $this->assertSame('active', $t1->fresh()->status);
    }

    public function test_admin_cards_expose_original_upload_date_and_hide_it_from_students(): void
    {
        $published = $this->createPublishedModuleTest('Chronology Test', true);
        $family = $published->family;
        $draft = $family->draftTest;

        $originalUploadedAt = now()->subDays(12)->startOfSecond();
        $draft->forceFill(['created_at' => $originalUploadedAt])->saveQuietly();
        $family->forceFill(['created_at' => $originalUploadedAt])->saveQuietly();

        // Republish v2 with a fresh created_at / published_at
        $v2 = $this->testManagement->publishTest($draft->fresh(), $this->admin);
        $this->assertSame($originalUploadedAt->getTimestamp(), $v2->fresh()->libraryUploadedAt()?->getTimestamp());

        $expectedLabel = 'Added '.$originalUploadedAt->format('M j, Y');

        $adminHtml = $this->actingAs($this->admin)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSee('id="openSortMenuBtn"', false)
            ->assertSee('id="librarySortUndoBar"', false)
            ->assertSee('data-uploaded-at="'.$originalUploadedAt->getTimestamp().'"', false)
            ->assertSee($expectedLabel)
            ->getContent();

        $this->assertStringContainsString('data-sort-by="date_desc"', $adminHtml);

        $this->actingAs($this->student)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertDontSee('id="openSortMenuBtn"', false)
            ->assertDontSee('id="librarySortUndoBar"', false)
            ->assertDontSee('data-uploaded-at=', false)
            ->assertDontSee($expectedLabel);
    }

    public function test_quick_filter_exposes_test_formats_even_without_custom_groups(): void
    {
        $moduleOnly = $this->createPublishedModuleTest('Format Module Test', true);

        // Single format and zero custom groups keeps the filter bar hidden
        $singleHtml = $this->actingAs($this->student)
            ->get(route('home.practice'))
            ->assertOk()
            ->getContent();
        $this->assertMatchesRegularExpression('/id="libraryFilterWrap"[^>]*\bhidden\b/', $singleHtml);

        $customTest = $this->createPublishedModuleTest('Format Custom Test', true);
        $this->testManagement->updateLibraryMetadata($customTest, ['test_type' => Test::TYPE_CUSTOM]);

        $this->assertSame(Test::TYPE_MODULE_ONLY, $moduleOnly->fresh()->test_type);
        $this->assertSame(Test::TYPE_CUSTOM, $customTest->fresh()->test_type);

        $html = $this->actingAs($this->student)
            ->get(route('home.practice'))
            ->assertOk()
            ->assertSee('id="libraryFormatFilterBar"', false)
            ->assertSee('data-format-filter="all"', false)
            ->assertSee('data-format-filter="module_only"', false)
            ->assertSee('data-format-filter="custom_test"', false)
            ->assertSee('Module Only')
            ->assertSee('Custom Test')
            ->assertSee('id="libraryResetFiltersBtn"', false)
            ->getContent();

        $this->assertDoesNotMatchRegularExpression('/id="libraryFilterWrap"[^>]*\bhidden\b/', $html);
        $this->assertMatchesRegularExpression('/id="libraryFilterBar"[^>]*\bhidden\b/', $html);
    }
}
