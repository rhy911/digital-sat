<?php

namespace Tests\Unit;

use App\Models\Section;
use App\Models\Test as TestModel;
use App\Models\User;
use App\Policies\SectionPolicy;
use App\Policies\TestPolicy;
use Tests\TestCase;

class PoliciesCoverageTest extends TestCase
{
    public function test_section_policy_allows_admin_and_creator(): void
    {
        $policy = new SectionPolicy;

        $admin = new User;
        $admin->role = 'admin';

        $creator = new User;
        $creator->id = 10;
        $creator->role = 'teacher';

        $stranger = new User;
        $stranger->id = 20;
        $stranger->role = 'teacher';

        $student = new User;
        $student->id = 30;
        $student->role = 'student';

        $section = new Section;
        $section->created_by = 10;

        $this->assertTrue($policy->update($admin, $section));
        $this->assertTrue($policy->delete($admin, $section));

        $this->assertTrue($policy->update($creator, $section));
        $this->assertTrue($policy->delete($creator, $section));

        $this->assertFalse($policy->update($stranger, $section));
        $this->assertFalse($policy->delete($stranger, $section));

        $this->assertFalse($policy->update($student, $section));
        $this->assertFalse($policy->delete($student, $section));
    }

    public function test_test_policy_authorizations(): void
    {
        $policy = new TestPolicy;

        $admin = new User;
        $admin->role = 'admin';

        $creator = new User;
        $creator->id = 10;
        $creator->role = 'teacher';

        $stranger = new User;
        $stranger->id = 20;
        $stranger->role = 'teacher';

        $student = new User;
        $student->id = 30;
        $student->role = 'student';

        $test = new TestModel;
        $test->created_by = 10;

        // Admin
        $this->assertTrue($policy->view($admin, $test));
        $this->assertTrue($policy->update($admin, $test));
        $this->assertTrue($policy->delete($admin, $test));
        $this->assertTrue($policy->manageSharing($admin, $test));
        $this->assertTrue($policy->clone($admin, $test));

        // Creator
        $this->assertTrue($policy->view($creator, $test));
        $this->assertTrue($policy->update($creator, $test));
        $this->assertTrue($policy->delete($creator, $test));
        $this->assertTrue($policy->manageSharing($creator, $test));

        // Stranger teacher
        $this->assertFalse($policy->update($stranger, $test));
        $this->assertFalse($policy->delete($stranger, $test));
        $this->assertFalse($policy->manageSharing($stranger, $test));

        // Student
        $this->assertFalse($policy->view($student, $test));
        $this->assertFalse($policy->update($student, $test));
    }
}
