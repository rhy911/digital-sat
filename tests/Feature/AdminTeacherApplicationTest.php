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
        User::factory()->create([
            'role' => 'teacher',
            'teacher_approval_status' => 'pending',
            'email_verified_at' => now(),
            'name' => 'Pending Applicant',
        ]);
        User::factory()->create([
            'role' => 'teacher',
            'teacher_approval_status' => 'rejected',
            'teacher_rejection_reason' => 'School email could not be verified',
            'email_verified_at' => now(),
            'name' => 'Rejected Applicant',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.teacher-applications.index'));

        $response->assertOk()
            ->assertSee('product-ui')
            ->assertSee('formnovalidate', false)
            ->assertSee('Pending Applicant')
            ->assertDontSee('Rejected Applicant');

        $this->assertSame(1, substr_count($response->getContent(), '/admin/teacher-applications/'.User::where('name', 'Pending Applicant')->value('id')));

        $this->actingAs($admin)->get(route('admin.teacher-applications.index', ['status' => 'rejected']))
            ->assertOk()
            ->assertSee('Rejected Applicant')
            ->assertSee('School email could not be verified')
            ->assertDontSee('Pending Applicant');

        $this->actingAs($admin)->get(route('admin.teacher-applications.index', ['status' => 'all']))
            ->assertOk()
            ->assertSee('Pending Applicant')
            ->assertSee('Rejected Applicant');
    }

    public function test_rejecting_teacher_requires_a_reason(): void
    {
        Notification::fake();

        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $teacher = User::factory()->create([
            'role' => 'teacher',
            'teacher_approval_status' => 'pending',
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($admin)
            ->from(route('admin.teacher-applications.index'))
            ->post(route('admin.teacher-applications.decide', $teacher), [
                'decision' => 'rejected',
                'rejected_teacher_id' => $teacher->id,
                'reason' => '',
            ]);

        $response->assertSessionHasErrors('reason');
        $this->assertSame('pending', $teacher->fresh()->teacher_approval_status);
        Notification::assertNothingSent();

        $this->actingAs($admin)
            ->get(route('admin.teacher-applications.index'))
            ->assertOk()
            ->assertSee('<details class="teacher-apps-reject"  open', false)
            ->assertSee('id="reject-error-'.$teacher->id.'"', false);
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
        $pending = User::factory()->create([
            'role' => 'teacher',
            'teacher_approval_status' => 'pending',
            'email_verified_at' => now(),
        ]);

        $this->actingAs($pending)->get(route('teacher.application.status'))
            ->assertOk()
            ->assertSee('Status: Pending review')
            ->assertSee($pending->email);

        $rejectedWithReason = User::factory()->create([
            'role' => 'teacher',
            'teacher_approval_status' => 'rejected',
            'teacher_rejection_reason' => 'Missing institutional email',
            'email_verified_at' => now(),
        ]);

        $this->actingAs($rejectedWithReason)->get(route('teacher.application.status'))
            ->assertOk()
            ->assertSee('Application not approved')
            ->assertSee('Missing institutional email')
            ->assertSee('support@digisat.org');

        $rejectedNoReason = User::factory()->create([
            'role' => 'teacher',
            'teacher_approval_status' => 'rejected',
            'teacher_rejection_reason' => null,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($rejectedNoReason)->get(route('teacher.application.status'))
            ->assertOk()
            ->assertSee('Please contact our support team for details on your application.');
    }
}
