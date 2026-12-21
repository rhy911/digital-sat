<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\AssignmentRecipient;
use App\Models\User;
use App\Models\UserTest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssignmentService
{
    public function __construct(
        private AttemptEngine $engine,
    ) {}

    public function startOrResume(Assignment $assignment, User $student): UserTest
    {
        return DB::transaction(function () use ($assignment, $student) {
            $assignment = Assignment::with(['classroom', 'test'])->lockForUpdate()->findOrFail($assignment->id);
            $recipient = AssignmentRecipient::where('assignment_id', $assignment->id)
                ->where('student_id', $student->id)->lockForUpdate()->first();

            if (! $recipient || $recipient->status !== 'active') {
                throw ValidationException::withMessages(['assignment' => 'This assignment is not available to you.']);
            }

            $inProgress = UserTest::where('assignment_id', $assignment->id)
                ->where('user_id', $student->id)->where('status', 'in_progress')->latest()->first();
            if ($inProgress) {
                if ($inProgress->current_module_id || $this->engine->firstModule($assignment->test, $inProgress)) {
                    $this->engine->issueInitialModule($inProgress, $assignment->test);
                }

                return $inProgress;
            }

            if (! $assignment->acceptsNewStarts()) {
                throw ValidationException::withMessages(['assignment' => 'This assignment is not open for a new attempt.']);
            }
            if ($assignment->test->status !== 'active') {
                throw ValidationException::withMessages(['assignment' => 'The assigned test is no longer active.']);
            }

            $attemptNumber = (int) UserTest::where('assignment_id', $assignment->id)
                ->where('user_id', $student->id)->max('attempt_number') + 1;
            if (! $assignment->hasUnlimitedAttempts()) {
                $maxAllowed = (int) ($assignment->attempt_limit + ($recipient->extra_attempts ?? 0));
                if ($attemptNumber > $maxAllowed) {
                    throw ValidationException::withMessages(['assignment' => 'You have used every allowed attempt.']);
                }
            }

            $attempt = UserTest::create([
                'user_id' => $student->id,
                'test_id' => $assignment->test_id,
                'assignment_id' => $assignment->id,
                'attempt_number' => $attemptNumber,
                'status' => 'in_progress',
                'attempt_type' => $assignment->assign_type ?? 'full',
                'section_type' => $assignment->section_type,
            ]);

            $this->engine->issueInitialModule($attempt, $assignment->test);

            return $attempt;
        });
    }

    /**
     * @param  array<int, int|string>|null  $targetStudentIds
     */
    public function publish(Assignment $assignment, ?array $targetStudentIds = null): Assignment
    {
        return DB::transaction(function () use ($assignment, $targetStudentIds) {
            $assignment = Assignment::with(['classroom.activeMemberships', 'test'])->lockForUpdate()->findOrFail($assignment->id);
            if ($assignment->classroom->status !== 'active' || $assignment->test->status !== 'active') {
                throw ValidationException::withMessages(['assignment' => 'Class and test must both be active.']);
            }
            if (! $assignment->test->isStructurallyComplete()) {
                throw ValidationException::withMessages(['assignment' => 'Test must contain questions in every module before publishing.']);
            }

            $eligibleMemberships = $assignment->classroom->activeMemberships;
            if ($assignment->isTargeted()) {
                $selectedIds = $targetStudentIds ?? $assignment->recipients()->where('status', 'active')->pluck('student_id')->all();
                $selectedIds = array_values(array_unique(array_map('intval', $selectedIds)));
                $eligibleMemberships = $eligibleMemberships->whereIn('student_id', $selectedIds);
                if ($selectedIds === [] || $eligibleMemberships->count() !== count($selectedIds)) {
                    throw ValidationException::withMessages(['student_ids' => 'Choose one or more students who are active members of this class.']);
                }
            }

            $eligibleIds = $eligibleMemberships->pluck('student_id');
            $assignment->recipients()->where('status', 'active')->whereNotIn('student_id', $eligibleIds)->update([
                'status' => 'withdrawn',
                'withdrawn_at' => now(),
            ]);

            foreach ($eligibleMemberships as $membership) {
                AssignmentRecipient::updateOrCreate(
                    ['assignment_id' => $assignment->id, 'student_id' => $membership->student_id],
                    ['status' => 'active', 'assigned_at' => now(), 'withdrawn_at' => null]
                );
            }

            $assignment->update(['status' => 'published', 'published_at' => now(), 'closed_at' => null]);

            return $assignment->fresh(['recipients.student', 'classroom', 'test']);
        });
    }

    public function close(Assignment $assignment): void
    {
        if ($assignment->classroom->status !== 'active') {
            throw ValidationException::withMessages(['assignment' => 'Archived classes are read-only.']);
        }
        DB::transaction(function () use ($assignment) {
            $assignment = Assignment::lockForUpdate()->findOrFail($assignment->id);
            $assignment->update(['status' => 'closed', 'closed_at' => now()]);
        });
    }

    public function reopen(Assignment $assignment): void
    {
        if ($assignment->classroom->status !== 'active' || ($assignment->due_at && now()->gte($assignment->due_at))) {
            throw ValidationException::withMessages(['assignment' => 'Extend the due time and activate the class before reopening.']);
        }

        DB::transaction(function () use ($assignment) {
            $assignment->update(['status' => 'published', 'closed_at' => null]);

            $assignment->classroom->load('activeMemberships');
            $memberships = $assignment->classroom->activeMemberships;
            if ($assignment->isTargeted()) {
                $selectedStudentIds = $assignment->recipients()->pluck('student_id');
                $memberships = $memberships->whereIn('student_id', $selectedStudentIds);
            }
            foreach ($memberships as $membership) {
                AssignmentRecipient::updateOrCreate(
                    ['assignment_id' => $assignment->id, 'student_id' => $membership->student_id],
                    ['status' => 'active', 'assigned_at' => now(), 'withdrawn_at' => null]
                );
            }
        });
    }

    public function delete(Assignment $assignment): void
    {
        DB::transaction(function () use ($assignment) {
            $assignment = Assignment::lockForUpdate()->findOrFail($assignment->id);
            $assignment->delete();
        });
    }

    public function updateVersion(Assignment $assignment, int $expectedVersion, int $requestedVersion, User $teacher): Assignment
    {
        return DB::transaction(function () use ($assignment, $expectedVersion, $requestedVersion) {
            $assignment = Assignment::with('test.family.tests')->lockForUpdate()->findOrFail($assignment->id);
            $currentTest = $assignment->test;

            if ((int) $currentTest->version_number !== $expectedVersion) {
                abort(409, 'A student has started or the assignment version was modified. This assignment will keep its current version.');
            }

            $family = $currentTest->family;
            if (! $family) {
                abort(404, 'Test family not found.');
            }

            $requested = $family->tests()->where('version_number', $requestedVersion)->first();
            if (! $requested) {
                abort(404, 'Requested test version not found in this family.');
            }

            // Compatibility check: same test mode and matching section if section assignment
            if ($requested->test_type !== $currentTest->test_type) {
                abort(422, 'Requested version test type is incompatible with this assignment.');
            }
            if ($assignment->section_type) {
                $hasSection = $requested->sections()->where('type', $assignment->section_type)->exists();
                if (! $hasSection) {
                    abort(422, 'Requested version does not contain the required section.');
                }
            }

            // Strict zero attempts of any status check under lock
            $attemptCount = UserTest::where('assignment_id', $assignment->id)->lockForUpdate()->count();
            if ($attemptCount > 0) {
                abort(409, 'A student has started. This assignment will keep its current version.');
            }

            if ($requestedVersion <= (int) $currentTest->version_number || $requested->id !== $family->current_published_test_id || ! $family->is_published) {
                abort(422, 'Can only update to the latest published version.');
            }

            $assignment->update(['test_id' => $requested->id]);

            return $assignment->fresh(['test.family', 'classroom', 'recipients.student']);
        });
    }
}
