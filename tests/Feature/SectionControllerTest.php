<?php

namespace Tests\Feature;

use App\Models\Section;
use App\Models\Test as TestModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SectionControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_can_crud_sections_on_draft_test(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'teacher_approval_status' => 'approved']);
        $test = TestModel::create([
            'title' => 'Authoring Test',
            'test_type' => TestModel::TYPE_FULL,
            'created_by' => $teacher->id,
        ]);

        // 1. Store
        $storeResp = $this->actingAs($teacher)->postJson(route('home-dashboard.sections.store'), [
            'test_id' => $test->id,
            'type' => Section::TYPE_RW,
            'name' => 'Reading and Writing Diagnostic',
        ]);
        $storeResp->assertStatus(201);
        $sectionId = (int) $storeResp->json('data.id');
        $this->assertDatabaseHas('sections', ['id' => $sectionId, 'name' => 'Reading and Writing Diagnostic']);

        // 2. Search
        $searchResp = $this->actingAs($teacher)->getJson(route('home-dashboard.sections.search', [
            'q' => 'Diagnostic',
            'test_id' => $test->id,
        ]));
        $searchResp->assertOk();
        $this->assertCount(1, $searchResp->json('data'));

        // 3. Update
        $updateResp = $this->actingAs($teacher)->putJson(route('home-dashboard.sections.update', $sectionId), [
            'name' => 'Updated RW Diagnostic',
        ]);
        $updateResp->assertOk();
        $this->assertDatabaseHas('sections', ['id' => $sectionId, 'name' => 'Updated RW Diagnostic']);

        // 4. Delete
        $deleteResp = $this->actingAs($teacher)->deleteJson(route('home-dashboard.sections.delete', $sectionId));
        $deleteResp->assertOk();
        $this->assertSoftDeleted('sections', ['id' => $sectionId]);
    }
}
