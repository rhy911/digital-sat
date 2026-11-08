<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\TeacherApprovalDecisionNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AdminTeacherApplicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_and_non_admin_cannot_access_teacher_applications(): void
    {
        $this->get(route('admin.teacher-applications.index'))->assertRedirect(route('signin'));

        $student = User::factory()->student()->create();
        $this->actingAs($student)->get(route('admin.teacher-applications.index'))->assertForbidden();

        $teacher = User::factory()->teacher()->create();
        $this->actingAs($teacher)->get(route('admin.teacher-applications.index'))->assertForbidden();
    }

    public function test_admin_can_view_pending_teacher_applications(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $pendingTeacher = User::factory()->create([
            'role' => 'teacher',
            'teacher_approval_status' => 'pending',
            'email_verified_at' => now(),
            'name' => 'Pending Applicant',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.teacher-applications.index'));

        $response->assertOk();
        $response->assertSee('Pending Applicant');
    }

    public function test_admin_can_approve_verified_teacher(): void
    {
        Notification::fake();

        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $teacher = User::factory()->create([
            'role' => 'teacher',
            'teacher_approval_status' => 'pending',
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.teacher-applications.decide', $teacher), [
            'decision' => 'approved',
        ]);

        $response->assertRedirect();
        $teacher->refresh();
        $this->assertSame('approved', $teacher->teacher_approval_status);
        $this->assertSame($admin->id, $teacher->teacher_reviewed_by);
        $this->assertNotNull($teacher->teacher_reviewed_at);

        Notification::assertSentTo($teacher, TeacherApprovalDecisionNotification::class);
    }

    public function test_admin_can_reject_teacher_with_reason(): void
    {
        Notification::fake();

        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $teacher = User::factory()->create([
            'role' => 'teacher',
            'teacher_approval_status' => 'pending',
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.teacher-applications.decide', $teacher), [
            'decision' => 'rejected',
            'reason' => 'Missing credentials verification',
        ]);

        $response->assertRedirect();
        $teacher->refresh();
        $this->assertSame('rejected', $teacher->teacher_approval_status);
        $this->assertSame('Missing credentials verification', $teacher->teacher_rejection_reason);

        Notification::assertSentTo($teacher, TeacherApprovalDecisionNotification::class);
    }

    public function test_unverified_teacher_application_cannot_be_approved(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $unverifiedTeacher = User::factory()->create([
            'role' => 'teacher',
            'teacher_approval_status' => 'pending',
            'email_verified_at' => null,
        ]);

        $response = $this->actingAs($admin)->post(route('admin.teacher-applications.decide', $unverifiedTeacher), [
            'decision' => 'approved',
        ]);

        $response->assertSessionHasErrors('teacher');
        $this->assertSame('pending', $unverifiedTeacher->fresh()->teacher_approval_status);
    }

    public function test_teacher_can_view_application_status(): void
    {
        $teacher = User::factory()->create([
            'role' => 'teacher',
            'teacher_approval_status' => 'pending',
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($teacher)->get(route('teacher.application.status'));
        $response->assertOk();
    }
}
