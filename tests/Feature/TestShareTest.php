<?php

namespace Tests\Feature;

use App\Models\Classroom;
use App\Models\Test as TestModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TestShareTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_can_search_approved_teachers(): void
    {
        $teacher = User::factory()->create([
            'role' => 'teacher',
            'teacher_approval_status' => 'approved',
            'name' => 'Search Requester',
            'username' => 'search-requester',
            'email' => 'requester@school.edu',
        ]);
        $colleague = User::factory()->create([
            'role' => 'teacher',
            'name' => 'Jane Colleague',
            'email' => 'jane@school.edu',
            'teacher_approval_status' => 'approved',
        ]);
        $unapproved = User::factory()->create([
            'role' => 'teacher',
            'name' => 'Jane Pending',
            'email' => 'jane-pending@school.edu',
            'teacher_approval_status' => 'pending',
        ]);

        $response = $this->actingAs($teacher)->getJson(route('home-dashboard.teachers.search', ['q' => 'Jane']));
        $response->assertOk();
        $data = $response->json('data');

        $this->assertCount(1, $data);
        $this->assertSame($colleague->id, $data[0]['id']);
        $this->assertSame('jane@school.edu', $data[0]['email']);
        $this->assertNotContains($unapproved->id, array_column($data, 'id'));
    }

    public function test_owner_can_share_and_view_and_remove_test_shares(): void
    {
        $owner = User::factory()->create(['role' => 'teacher', 'teacher_approval_status' => 'approved']);
        $colleague = User::factory()->create(['role' => 'teacher', 'teacher_approval_status' => 'approved']);
        $test = TestModel::create(['title' => 'Shareable Test', 'test_type' => TestModel::TYPE_FULL, 'created_by' => $owner->id]);

        // 1. Store share
        $storeResp = $this->actingAs($owner)->postJson(route('home-dashboard.tests.shares.store', $test), [
            'teacher_id' => $colleague->id,
        ]);
        $storeResp->assertStatus(201);
        $this->assertDatabaseHas('test_shares', [
            'test_id' => $test->id,
            'user_id' => $colleague->id,
            'shared_by' => $owner->id,
        ]);

        // 2. Index shares
        $indexResp = $this->actingAs($owner)->getJson(route('home-dashboard.tests.shares.index', $test));
        $indexResp->assertOk();
        $this->assertCount(1, $indexResp->json('data'));

        // 3. Destroy share
        $destroyResp = $this->actingAs($owner)->deleteJson(route('home-dashboard.tests.shares.destroy', [$test, $colleague]));
        $destroyResp->assertOk();
        $this->assertDatabaseMissing('test_shares', [
            'test_id' => $test->id,
            'user_id' => $colleague->id,
        ]);
    }

    public function test_sharing_validations_block_self_unapproved_or_missing_teachers(): void
    {
        $owner = User::factory()->create(['role' => 'teacher', 'teacher_approval_status' => 'approved']);
        $test = TestModel::create(['title' => 'Validation Test', 'test_type' => TestModel::TYPE_FULL, 'created_by' => $owner->id]);

        // Missing teacher
        $this->actingAs($owner)->postJson(route('home-dashboard.tests.shares.store', $test), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['teacher']);

        // Self-sharing
        $this->actingAs($owner)->postJson(route('home-dashboard.tests.shares.store', $test), ['teacher_id' => $owner->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['teacher']);

        // Unapproved teacher
        $pending = User::factory()->create(['role' => 'teacher', 'teacher_approval_status' => 'pending']);
        $this->actingAs($owner)->postJson(route('home-dashboard.tests.shares.store', $test), ['teacher_id' => $pending->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['teacher']);
    }

    public function test_sharing_for_classroom_teachers(): void
    {
        $owner = User::factory()->create(['role' => 'teacher', 'teacher_approval_status' => 'approved']);
        $coTeacher = User::factory()->create(['role' => 'teacher', 'teacher_approval_status' => 'approved']);
        $test = TestModel::create(['title' => 'Classroom Shared Test', 'test_type' => TestModel::TYPE_FULL, 'created_by' => $owner->id]);

        $classroom = Classroom::create([
            'name' => 'SAT Cohort 1',
            'owner_id' => $owner->id,
            'status' => 'active',
            'join_code' => 'TEST10',
        ]);
        $classroom->coTeachers()->attach($coTeacher->id);

        // Shareable classes
        $classesResp = $this->actingAs($owner)->getJson(route('home-dashboard.tests.shareable-classes', $test));
        $classesResp->assertOk();
        $this->assertCount(1, $classesResp->json('data'));

        // Store for class
        $storeClassResp = $this->actingAs($owner)->postJson(route('home-dashboard.tests.shares.class', $test), [
            'classroom_id' => $classroom->id,
        ]);
        $storeClassResp->assertStatus(201);
        $this->assertSame(1, $storeClassResp->json('data.added'));
        $this->assertDatabaseHas('test_shares', [
            'test_id' => $test->id,
            'user_id' => $coTeacher->id,
        ]);

        // Unauthorized access to another teacher's class
        $stranger = User::factory()->create(['role' => 'teacher', 'teacher_approval_status' => 'approved']);
        $otherTest = TestModel::create(['title' => 'Other Test', 'test_type' => TestModel::TYPE_FULL, 'created_by' => $stranger->id]);
        $this->actingAs($stranger)->postJson(route('home-dashboard.tests.shares.class', $otherTest), [
            'classroom_id' => $classroom->id,
        ])->assertStatus(403);
    }
}
