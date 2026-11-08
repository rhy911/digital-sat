<?php

namespace Tests\Unit;

use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\ClassroomAnnouncement;
use App\Models\User;
use App\Notifications\AnnouncementPostedNotification;
use App\Notifications\AssignmentPublishedNotification;
use App\Notifications\TeacherApprovalDecisionNotification;
use Tests\TestCase;

class NotificationsCoverageTest extends TestCase
{
    public function test_announcement_posted_notification_mail_and_array(): void
    {
        $classroom = new Classroom(['name' => 'Math Cohort']);
        $classroom->ulid = '01JCLASSROOM00000000000001';
        $announcement = new ClassroomAnnouncement(['body' => 'Welcome to the new module!']);
        $announcement->setRelation('classroom', $classroom);

        $notification = new AnnouncementPostedNotification($announcement);
        $user = new User(['name' => 'Alex Student', 'email' => 'alex@example.com']);

        $this->assertSame(['mail', 'database'], $notification->via($user));

        $mail = $notification->toMail($user);
        $this->assertSame('New announcement in Math Cohort', $mail->subject);

        $array = $notification->toArray($user);
        $this->assertSame('announcement_posted', $array['type']);
        $this->assertStringContainsString('Math Cohort', $array['body']);
    }

    public function test_assignment_published_notification_array(): void
    {
        $classroom = new Classroom(['name' => 'Verbal Intensive']);
        $assignment = new Assignment(['title' => 'Reading Diagnostic']);
        $assignment->ulid = '01JASSIGNMENT0000000000001';
        $assignment->setRelation('classroom', $classroom);

        $notification = new AssignmentPublishedNotification($assignment);
        $user = new User(['name' => 'Sam Student']);

        $this->assertSame(['database'], $notification->via($user));

        $array = $notification->toArray($user);
        $this->assertSame('assignment_published', $array['type']);
        $this->assertStringContainsString('Reading Diagnostic', $array['body']);
    }

    public function test_teacher_approval_decision_notification_approved_and_rejected(): void
    {
        $user = new User(['name' => 'Dr. Jones', 'email' => 'jones@school.edu']);

        // Approved
        $approvedNotif = new TeacherApprovalDecisionNotification(true);
        $this->assertSame(['mail', 'database'], $approvedNotif->via($user));
        $appArray = $approvedNotif->toArray($user);
        $this->assertSame('Teacher account approved', $appArray['title']);
        $appMail = $approvedNotif->toMail($user);
        $this->assertStringContainsString('approved', (string) $appMail->introLines[0]);

        // Rejected
        $rejectedNotif = new TeacherApprovalDecisionNotification(false, 'Missing accreditation certificate.');
        $rejArray = $rejectedNotif->toArray($user);
        $this->assertSame('Teacher account not approved', $rejArray['title']);
        $this->assertStringContainsString('Missing accreditation', $rejArray['body']);
        $rejMail = $rejectedNotif->toMail($user);
        $this->assertStringContainsString('not approved', (string) $rejMail->introLines[0]);
    }
}
