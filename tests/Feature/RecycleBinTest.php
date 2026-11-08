<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\ClassroomDocument;
use App\Models\Module;
use App\Models\Passage;
use App\Models\Question;
use App\Models\Section;
use App\Models\Test as TestModel;
use App\Models\TestFamily;
use App\Models\User;
use App\Models\UserTest;
use App\Services\RecycleBinBlockedException;
use App\Services\RecycleBinService;
use App\Services\TestManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RecycleBinTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_a_cloned_test_does_not_soft_delete_shared_questions(): void
    {
        $management = app(TestManagementService::class);
        $original = $management->generateFullSatStructure('Original', TestModel::TYPE_FULL);
        $module = $original->sections->first()->modules->first();
        $question = Question::create([
            'section_type' => Section::TYPE_RW,
            'stem' => 'Shared question',
            'question_type' => Question::TYPE_MCQ,
            'skill_domain' => 'information_and_ideas',
            'is_complete' => true,
        ]);
        $module->questions()->attach($question->id, ['position' => 1]);
        $clone = $management->cloneTest($original->id);

        $management->deleteTest($clone->id, true);

        $this->assertDatabaseHas('questions', ['id' => $question->id, 'deleted_at' => null]);
        $this->assertSoftDeleted('tests', ['id' => $clone->id]);
        $this->assertSoftDeleted('sections', ['test_id' => $clone->id]);
    }

    public function test_recycle_bin_keeps_recent_deletions_and_purges_after_seven_days(): void
    {
        Carbon::setTestNow('2026-08-31 12:00:00');
        $test = TestModel::create(['title' => 'Recent deletion', 'test_type' => TestModel::TYPE_FULL]);
        $test->delete();

        $this->artisan('recycle-bin:purge')->assertSuccessful();
        $this->assertSoftDeleted('tests', ['id' => $test->id]);

        $test->deleted_at = now()->subDays(8);
        $test->save();

        app(RecycleBinService::class)->purgeExpired();

        $this->assertDatabaseMissing('tests', ['id' => $test->id]);
        Carbon::setTestNow();
    }

    public function test_a_trashed_item_can_be_permanently_deleted_individually(): void
    {
        $test = TestModel::create(['title' => 'Delete forever', 'test_type' => TestModel::TYPE_FULL]);
        $test->delete();

        $admin = new User;
        $admin->role = 'admin';
        $result = app(RecycleBinService::class)->permanentlyDeleteItem('test', $test->id, $admin);

        $this->assertSame(1, $result['purged']);
        $this->assertDatabaseMissing('tests', ['id' => $test->id]);
    }

    public function test_restoring_a_module_recalculates_the_displayed_test_duration(): void
    {
        $owner = User::factory()->create(['role' => 'teacher']);
        $test = TestModel::create([
            'title' => 'Module duration display',
            'test_type' => TestModel::TYPE_FULL,
            'total_duration_minutes' => 32,
            'created_by' => $owner->id,
        ]);
        $section = Section::create([
            'test_id' => $test->id,
            'name' => 'Reading and Writing',
            'type' => Section::TYPE_RW,
            'order' => 1,
            'created_by' => $owner->id,
        ]);
        $module = Module::create([
            'section_id' => $section->id,
            'key' => 'RESTORE_DURATION_M1',
            'module_number' => 1,
            'difficulty_level' => Module::DIFFICULTY_STANDARD,
            'duration_minutes' => 32,
            'total_questions' => 27,
            'order' => 1,
            'created_by' => $owner->id,
        ]);

        app(TestManagementService::class)->deleteModule($module->id, false);
        $this->assertDatabaseHas('tests', ['id' => $test->id, 'total_duration_minutes' => 0]);

        app(RecycleBinService::class)->restoreItem('module', $module->id, $owner);

        $this->assertDatabaseHas('modules', ['id' => $module->id, 'deleted_at' => null]);
        $this->assertSame(1, $section->modules()->count());
        $restored = TestModel::findOrFail($test->id)->load('sections.modules');
        $this->assertSame(1, $restored->sections->count());
        $this->assertSame(1, $restored->sections->first()->modules->count());
        $this->assertSame(32, (int) $restored->sections->first()->modules->first()->duration_minutes);
        $this->assertDatabaseHas('tests', ['id' => $test->id, 'total_duration_minutes' => 32]);

        app(TestManagementService::class)->deleteSection($section->id, true);
        $this->assertDatabaseHas('tests', ['id' => $test->id, 'total_duration_minutes' => 0]);

        app(RecycleBinService::class)->restoreItem('section', $section->id, $owner);

        $this->assertDatabaseHas('tests', ['id' => $test->id, 'total_duration_minutes' => 32]);
    }

    public function test_emptying_recycle_bin_permanently_deletes_visible_items(): void
    {
        $test = TestModel::create(['title' => 'Clear all', 'test_type' => TestModel::TYPE_FULL]);
        $test->delete();

        $admin = new User;
        $admin->role = 'admin';
        $result = app(RecycleBinService::class)->permanentlyDeleteAll($admin);

        $this->assertSame(1, $result['purged']);
        $this->assertSame(0, $result['skipped']);
        $this->assertDatabaseMissing('tests', ['id' => $test->id]);
    }

    public function test_cannot_restore_section_module_or_question_when_parent_test_is_trashed(): void
    {
        $owner = User::factory()->create(['role' => 'teacher']);
        $test = TestModel::create(['title' => 'Trashed Parent', 'test_type' => TestModel::TYPE_FULL, 'created_by' => $owner->id]);
        $section = Section::create(['test_id' => $test->id, 'name' => 'RW', 'type' => Section::TYPE_RW, 'order' => 1, 'created_by' => $owner->id]);
        $module = Module::create(['section_id' => $section->id, 'key' => 'M1', 'module_number' => 1, 'difficulty_level' => Module::DIFFICULTY_STANDARD, 'duration_minutes' => 32, 'total_questions' => 27, 'order' => 1, 'created_by' => $owner->id]);
        $question = Question::create(['section_type' => Section::TYPE_RW, 'stem' => 'Item', 'question_type' => Question::TYPE_MCQ, 'skill_domain' => 'information_and_ideas', 'is_complete' => true, 'created_by' => $owner->id]);
        $module->questions()->attach($question->id, ['position' => 1]);

        $test->delete();
        $section->delete();
        $module->delete();
        $question->delete();

        $service = app(RecycleBinService::class);

        try {
            $service->restoreItem('section', $section->id, $owner);
            $this->fail('Expected ValidationException on restoring section with trashed parent');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Restore the parent test', $e->getMessage());
        }

        try {
            $service->restoreItem('module', $module->id, $owner);
            $this->fail('Expected ValidationException on restoring module with trashed parent');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Restore the parent test', $e->getMessage());
        }

        try {
            $service->restoreItem('question', $question->id, $owner);
            $this->fail('Expected ValidationException on restoring question with trashed parent');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Restore the parent test', $e->getMessage());
        }
    }

    public function test_permanently_delete_blocks_when_student_history_or_active_dependents_exist(): void
    {
        $owner = User::factory()->create(['role' => 'teacher']);
        $test = TestModel::create(['title' => 'Blocked Test', 'test_type' => TestModel::TYPE_FULL, 'created_by' => $owner->id]);
        $section = Section::create(['test_id' => $test->id, 'name' => 'Math', 'type' => Section::TYPE_MATH, 'order' => 1, 'created_by' => $owner->id]);
        $module = Module::create(['section_id' => $section->id, 'key' => 'MATH_M1', 'module_number' => 1, 'difficulty_level' => Module::DIFFICULTY_STANDARD, 'duration_minutes' => 35, 'total_questions' => 22, 'order' => 1, 'created_by' => $owner->id]);
        $question = Question::create(['section_type' => Section::TYPE_MATH, 'stem' => 'Math Stem', 'question_type' => Question::TYPE_MCQ, 'skill_domain' => 'algebra', 'is_complete' => true, 'created_by' => $owner->id]);
        $module->questions()->attach($question->id, ['position' => 1]);

        $test->delete();
        $section->delete();
        $module->delete();
        $question->delete();

        $service = app(RecycleBinService::class);

        // 1. Attempt blocks test deletion
        $student = User::factory()->create(['role' => 'student']);
        $attempt = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $test->id,
            'status' => 'completed',
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        try {
            $service->permanentlyDeleteItem('test', $test->id, $owner);
            $this->fail('Expected RecycleBinBlockedException');
        } catch (RecycleBinBlockedException $e) {
            $this->assertStringContainsString('Student attempts still reference this test', $e->getMessage());
        }

        $attempt->delete();

        // 2. Active section blocks test deletion
        $section->restore();
        try {
            $service->permanentlyDeleteItem('test', $test->id, $owner);
            $this->fail('Expected RecycleBinBlockedException on active section');
        } catch (RecycleBinBlockedException $e) {
            $this->assertStringContainsString('Active test content still exists', $e->getMessage());
        }
        $section->delete();

        // 3. Question blocked by active module
        $activeSection = Section::create(['test_id' => $test->id, 'name' => 'Active Sec', 'type' => Section::TYPE_MATH, 'order' => 2, 'created_by' => $owner->id]);
        $activeModule = Module::create(['section_id' => $activeSection->id, 'key' => 'MATH_M2', 'module_number' => 2, 'difficulty_level' => Module::DIFFICULTY_STANDARD, 'duration_minutes' => 35, 'total_questions' => 22, 'order' => 2, 'created_by' => $owner->id]);
        $activeModule->questions()->attach($question->id, ['position' => 1]);

        try {
            $service->permanentlyDeleteItem('question', $question->id, $owner);
            $this->fail('Expected RecycleBinBlockedException for question in active module');
        } catch (RecycleBinBlockedException $e) {
            $this->assertStringContainsString('An active module still uses this question', $e->getMessage());
        }
    }

    public function test_cleanup_superseded_versions_dry_run_and_real_run(): void
    {
        $author = User::factory()->create(['role' => 'teacher']);
        $family = TestFamily::create(['name' => 'Test Family', 'created_by' => $author->id]);

        $superseded = TestModel::create([
            'title' => 'Superseded V1',
            'test_type' => TestModel::TYPE_FULL,
            'test_family_id' => $family->id,
            'version_number' => 1,
            'superseded_at' => now()->subDays(10),
            'created_by' => $author->id,
        ]);

        $sec = Section::create(['test_id' => $superseded->id, 'name' => 'RW', 'type' => Section::TYPE_RW, 'order' => 1, 'created_by' => $author->id]);
        $mod = Module::create(['section_id' => $sec->id, 'key' => 'M1', 'module_number' => 1, 'difficulty_level' => Module::DIFFICULTY_STANDARD, 'duration_minutes' => 32, 'total_questions' => 27, 'order' => 1, 'created_by' => $author->id]);
        $passage = Passage::create(['title' => 'Passage', 'content' => 'Passage text', 'created_by' => $author->id]);
        $snapQuestion = Question::create([
            'section_type' => Section::TYPE_RW,
            'stem' => 'Snapshot item',
            'question_type' => Question::TYPE_MCQ,
            'skill_domain' => 'information_and_ideas',
            'is_complete' => true,
            'is_snapshot' => true,
            'passage_id' => $passage->id,
            'created_by' => $author->id,
        ]);
        $mod->questions()->attach($snapQuestion->id, ['position' => 1]);

        $set = DB::table('score_conversion_sets')->insertGetId([
            'test_id' => $superseded->id,
            'version' => 1,
            'source_name' => 'Official College Board',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('score_conversions')->insert([
            'score_conversion_set_id' => $set,
            'section_type' => Section::TYPE_RW,
            'raw_score' => 20,
            'scaled_score' => 500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = app(RecycleBinService::class);

        // Dry run
        $dry = $service->cleanupSupersededVersions(dryRun: true);
        $this->assertSame(1, $dry['purged']);
        $this->assertDatabaseHas('tests', ['id' => $superseded->id]);

        // Real run
        $real = $service->cleanupSupersededVersions(dryRun: false);
        $this->assertSame(1, $real['purged']);
        $this->assertDatabaseMissing('tests', ['id' => $superseded->id]);
        $this->assertDatabaseMissing('sections', ['id' => $sec->id]);
        $this->assertDatabaseMissing('modules', ['id' => $mod->id]);
        $this->assertDatabaseMissing('questions', ['id' => $snapQuestion->id]);
        $this->assertDatabaseMissing('passages', ['id' => $passage->id]);
        $this->assertDatabaseMissing('score_conversion_sets', ['id' => $set]);
    }

    public function test_cleanup_superseded_versions_skips_active_family_draft_or_published(): void
    {
        $author = User::factory()->create(['role' => 'teacher']);
        $family = TestFamily::create(['name' => 'Active Family', 'created_by' => $author->id]);

        $test = TestModel::create([
            'title' => 'Active Draft',
            'test_type' => TestModel::TYPE_FULL,
            'test_family_id' => $family->id,
            'version_number' => 2,
            'superseded_at' => now()->subDays(10),
            'created_by' => $author->id,
        ]);
        $family->update(['draft_test_id' => $test->id]);

        $service = app(RecycleBinService::class);
        $result = $service->cleanupSupersededVersions(dryRun: false);

        $this->assertSame(0, $result['purged']);
        $this->assertDatabaseHas('tests', ['id' => $test->id]);
    }

    public function test_purge_expired_cleans_documents_assignments_and_questions(): void
    {
        Storage::fake('local');
        $author = User::factory()->create(['role' => 'teacher']);

        // 1. Expired document with file
        Storage::disk('local')->put('documents/sample.pdf', 'content');
        $classroom = Classroom::create([
            'name' => 'SAT Cohort Doc',
            'owner_id' => $author->id,
            'status' => 'active',
            'join_code' => 'DOC10',
        ]);
        $doc = ClassroomDocument::create([
            'classroom_id' => $classroom->id,
            'title' => 'Trashed doc',
            'source_type' => 'file',
            'type' => 'file',
            'disk' => 'local',
            'path' => 'documents/sample.pdf',
            'created_by' => $author->id,
        ]);
        $doc->deleted_at = now()->subDays(10);
        $doc->save();

        // 2. Expired assignment with recipients
        $assignTest = TestModel::create(['title' => 'Assign Test', 'test_type' => TestModel::TYPE_FULL, 'created_by' => $author->id]);
        $assignment = Assignment::create([
            'classroom_id' => $classroom->id,
            'title' => 'Expired assign',
            'teacher_id' => $author->id,
            'test_id' => $assignTest->id,
            'status' => 'draft',
        ]);
        DB::table('assignment_recipients')->insert([
            'assignment_id' => $assignment->id,
            'student_id' => $author->id,
            'status' => 'active',
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $assignment->deleted_at = now()->subDays(10);
        $assignment->save();

        $service = app(RecycleBinService::class);
        $result = $service->purgeExpired();

        $this->assertGreaterThanOrEqual(2, $result['purged']);
        $this->assertDatabaseMissing('classroom_documents', ['id' => $doc->id]);
        $this->assertFalse(Storage::disk('local')->exists('documents/sample.pdf'));
        $this->assertDatabaseMissing('assignments', ['id' => $assignment->id]);
        $this->assertDatabaseMissing('assignment_recipients', ['assignment_id' => $assignment->id]);
    }

    public function test_recycle_bin_controller_api_endpoints(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'teacher_approval_status' => 'approved']);
        $test = TestModel::create(['title' => 'Trashed Item', 'test_type' => TestModel::TYPE_FULL, 'created_by' => $teacher->id]);
        $test->delete();

        // 1. Index
        $response = $this->actingAs($teacher)->getJson(route('home-dashboard.recycle-bin.index'));
        $response->assertOk();
        $this->assertNotEmpty($response->json('data'));

        // 2. Restore
        $restoreResp = $this->actingAs($teacher)->postJson(route('home-dashboard.recycle-bin.restore', ['type' => 'test', 'id' => $test->id]));
        $restoreResp->assertOk();
        $this->assertDatabaseHas('tests', ['id' => $test->id, 'deleted_at' => null]);

        // 3. Destroy
        $test->delete();
        $destroyResp = $this->actingAs($teacher)->deleteJson(route('home-dashboard.recycle-bin.destroy', ['type' => 'test', 'id' => $test->id]));
        $destroyResp->assertOk();
        $this->assertDatabaseMissing('tests', ['id' => $test->id]);
    }
}
