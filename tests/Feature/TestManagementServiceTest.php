<?php

namespace Tests\Feature;

use App\Models\ExamSession;
use App\Models\Module;
use App\Models\Section;
use App\Models\Test;
use App\Models\User;
use App\Models\UserTest;
use App\Services\RecycleBinService;
use App\Services\TestManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TestManagementServiceTest extends TestCase
{
    use RefreshDatabase;

    protected TestManagementService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(TestManagementService::class);
        User::factory()->create(['id' => 1]);
    }

    public function test_generate_full_sat_structure(): void
    {
        $test = $this->service->generateFullSatStructure('Digital SAT Test Alpha', 'full_length');

        $this->assertDatabaseHas('tests', [
            'id' => $test->id,
            'title' => 'Digital SAT Test Alpha',
            'test_type' => 'full_length',
            'status' => 'draft',
        ]);

        $this->assertCount(2, $test->sections);

        $rwSection = $test->sections->where('type', Section::TYPE_RW)->first();
        $this->assertNotNull($rwSection);
        $this->assertCount(2, $rwSection->modules); // Fixed Module 1 and Module 2

        $mathSection = $test->sections->where('type', Section::TYPE_MATH)->first();
        $this->assertNotNull($mathSection);
        $this->assertCount(2, $mathSection->modules); // Fixed Module 1 and Module 2
    }

    public function test_clone_test(): void
    {
        $original = $this->service->generateFullSatStructure('Original Test', 'full_length');
        $cloned = $this->service->cloneTest($original->id);

        $this->assertDatabaseHas('tests', [
            'id' => $cloned->id,
            'title' => 'Original Test (Clone)',
        ]);

        $this->assertCount(2, $cloned->sections);

        $clonedFromModel = $this->service->cloneTest($original);
        $this->assertDatabaseHas('tests', ['id' => $clonedFromModel->id]);
    }

    public function test_clone_module(): void
    {
        $module = Module::create([
            'module_number' => 1,
            'difficulty_level' => Module::DIFFICULTY_STANDARD,
            'duration_minutes' => 30,
            'total_questions' => 20,
            'key' => 'MOD_TEST_KEY',
            'order' => 1,
        ]);

        $cloned = $this->service->cloneModule($module->id);

        $this->assertDatabaseHas('modules', [
            'id' => $cloned->id,
            'module_number' => 1,
            'difficulty_level' => Module::DIFFICULTY_STANDARD,
        ]);

        $this->assertNotEquals($module->key, $cloned->key);

        $clonedFromModel = $this->service->cloneModule($module);
        $this->assertDatabaseHas('modules', ['id' => $clonedFromModel->id]);
    }

    public function test_cascade_delete_test(): void
    {
        $test = $this->service->generateFullSatStructure('Test to Delete', 'full_length');
        $sectionId = $test->sections->first()->id;

        $this->service->deleteTest($test->id, true);

        $this->assertSoftDeleted('tests', ['id' => $test->id]);
        $this->assertSoftDeleted('sections', ['id' => $sectionId]);
    }

    public function test_cascade_delete_test_with_attempts_fails(): void
    {
        $test = $this->service->generateFullSatStructure('Test to Delete With Attempts', 'full_length');
        $user = User::factory()->create(['role' => 'student']);

        UserTest::create([
            'user_id' => $user->id,
            'test_id' => $test->id,
            'status' => 'completed',
        ]);

        $this->expectException(ValidationException::class);
        $this->service->deleteTest($test->id, true);
    }

    public function test_admin_force_cascade_delete_test_with_attempts_succeeds(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);

        $test = $this->service->generateFullSatStructure('Test to Force Delete', 'full_length');
        $sectionId = $test->sections->first()->id;
        $user = User::factory()->create(['role' => 'student']);

        $userTest = UserTest::create([
            'user_id' => $user->id,
            'test_id' => $test->id,
            'status' => 'completed',
        ]);

        $teacher = User::factory()->teacher()->create();
        $session = ExamSession::create([
            'teacher_id' => $teacher->id,
            'test_id' => $test->id,
            'title' => 'Session on Test to Force Delete',
            'session_code' => 'FORCE1',
            'status' => 'active',
            'allow_guest' => true,
        ]);

        $this->service->deleteTest($test->id, true, true);

        // Verify hard deletion of test, sections, user tests, and exam sessions
        $this->assertDatabaseMissing('tests', ['id' => $test->id]);
        $this->assertDatabaseMissing('sections', ['id' => $sectionId]);
        $this->assertDatabaseMissing('user_tests', ['id' => $userTest->id]);
        $this->assertDatabaseMissing('exam_sessions', ['id' => $session->id]);
    }

    public function test_force_delete_preserves_shared_modules_and_other_test_submissions(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);

        $testA = $this->service->generateFullSatStructure('Test A', 'full_length');
        $testB = $this->service->generateFullSatStructure('Test B', 'full_length');

        $moduleA = $testA->sections->first()->modules->first();
        $sectionB = $testB->sections->first();

        // Share moduleA with sectionB
        $sectionB->modules()->syncWithoutDetaching([$moduleA->id]);

        $student = User::factory()->create(['role' => 'student']);
        $userTestB = UserTest::create([
            'user_id' => $student->id,
            'test_id' => $testB->id,
            'status' => 'completed',
        ]);

        $submissionB = DB::table('user_test_module_submissions')->insertGetId([
            'user_test_id' => $userTestB->id,
            'module_id' => $moduleA->id,
            'result' => json_encode(['score' => 10]),
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Force-delete testA
        $this->service->deleteTest($testA->id, true, true);

        // testA is deleted
        $this->assertDatabaseMissing('tests', ['id' => $testA->id]);

        // testB retains moduleA and submissionB
        $this->assertDatabaseHas('modules', ['id' => $moduleA->id]);
        $this->assertDatabaseHas('user_test_module_submissions', ['id' => $submissionB]);
        $this->assertCount(3, $sectionB->fresh()->modules);
    }

    public function test_soft_delete_and_restore_preserves_shared_module_attachments(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $testA = $this->service->generateFullSatStructure('Shared Draft A', 'full_length');
        $testB = $this->service->generateFullSatStructure('Shared Draft B', 'full_length');
        $sectionA = $testA->sections->first();
        $sectionB = $testB->sections->first();
        $this->assertNotNull($sectionA);
        $this->assertNotNull($sectionB);
        $sharedModule = $sectionA->modules->first();
        $this->assertNotNull($sharedModule);
        $sectionB->modules()->attach($sharedModule->id);
        $originalModuleIds = $sectionA->modules->modelKeys();

        foreach ([false, true] as $deleteChildren) {
            $this->service->deleteTest($testA->id, $deleteChildren);

            $this->assertDatabaseHas('section_modules', [
                'section_id' => $sectionA->id,
                'module_id' => $sharedModule->id,
            ]);
            $this->assertTrue($sectionB->fresh()->modules->contains('id', $sharedModule->id));
            $this->assertFalse($sharedModule->fresh()->trashed());

            app(RecycleBinService::class)->restoreItem('test', $testA->id, $admin);

            $this->assertEqualsCanonicalizing($originalModuleIds, $sectionA->fresh()->modules->modelKeys());
            $this->assertSame($sectionA->id, $sharedModule->fresh()->section_id);
        }
    }

    public function test_derive_from_section(): void
    {
        $original = $this->service->generateFullSatStructure('Original Test', 'full_length');
        $section = $original->sections->first();

        $derived = $this->service->deriveFromSection($section, 'Derived Test', 1);

        $this->assertDatabaseHas('tests', [
            'id' => $derived->id,
            'title' => 'Derived Test',
            'test_type' => 'section_only',
        ]);
        $this->assertCount(1, $derived->sections);
        $this->assertEquals($section->type, $derived->sections->first()->type);
    }

    public function test_derive_from_module(): void
    {
        $original = $this->service->generateFullSatStructure('Original Test', 'full_length');
        $section = $original->sections->first();
        $module = $section->modules->first();

        $derived = $this->service->deriveFromModule($module, $section, 'Derived Module Test', 1);

        $this->assertDatabaseHas('tests', [
            'id' => $derived->id,
            'title' => 'Derived Module Test',
            'test_type' => 'module_only',
        ]);
        $this->assertCount(1, $derived->sections);
        $this->assertCount(1, $derived->sections->first()->modules);
    }

    public function test_copy_section(): void
    {
        $source = $this->service->generateFullSatStructure('Source Test', 'full_length');
        $destination = Test::create([
            'title' => 'Empty Destination',
            'test_type' => Test::TYPE_FULL,
            'status' => 'draft',
        ]);
        $section = $source->sections->where('type', Section::TYPE_RW)->first();

        $copiedSection = $this->service->copySection($section, $destination, 1);

        $this->assertDatabaseHas('sections', [
            'id' => $copiedSection->id,
            'test_id' => $destination->id,
            'type' => Section::TYPE_RW,
        ]);
    }

    public function test_test_model_family_and_version_helpers(): void
    {
        $test = $this->service->generateFullSatStructure('Family Test', 'full_length');
        $this->assertNotNull($test->test_family_id);
        $this->assertTrue($test->isDraft());
        $this->assertFalse($test->isPublishedVersion());

        $family = $test->family;
        $this->assertNotNull($family);
        $this->assertSame($test->id, $family->draft_test_id);
        $this->assertFalse($family->is_published);
        $this->assertSame(0, $family->version_counter);
    }
}
