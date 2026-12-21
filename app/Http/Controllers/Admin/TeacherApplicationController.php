<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\TeacherApprovalDecisionNotification;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TeacherApplicationController extends Controller
{
    public function index(Request $request): View
    {
        $requestedStatus = $request->query('status', 'pending');
        $status = in_array($requestedStatus, ['pending', 'rejected', 'all'], true) ? $requestedStatus : 'pending';

        $baseQuery = User::where('role', 'teacher')
            ->whereNotNull('email_verified_at')
            ->whereIn('teacher_approval_status', ['pending', 'rejected']);

        $statusCounts = (clone $baseQuery)
            ->selectRaw('teacher_approval_status, COUNT(*) as total')
            ->groupBy('teacher_approval_status')
            ->pluck('total', 'teacher_approval_status');

        $counts = [
            'pending' => (int) ($statusCounts['pending'] ?? 0),
            'rejected' => (int) ($statusCounts['rejected'] ?? 0),
            'all' => (int) ($statusCounts['pending'] ?? 0) + (int) ($statusCounts['rejected'] ?? 0),
        ];

        $applications = (clone $baseQuery)
            ->when($status !== 'all', fn ($query) => $query->where('teacher_approval_status', $status))
            ->latest()
            ->paginate(30)
            ->withQueryString();

        return view('admin.teacher-applications.index', compact('applications', 'status', 'counts'));
    }

    public function decide(Request $request, User $teacher): RedirectResponse
    {
        abort_unless($teacher->role === 'teacher', 404);
        if (! $teacher->hasVerifiedEmail()) {
            throw ValidationException::withMessages(['teacher' => 'Teacher must verify their email before approval.']);
        }
        $data = $request->validate([
            'decision' => 'required|in:approved,rejected',
            'reason' => 'required_if:decision,rejected|nullable|string|max:2000',
        ], [
            'reason.required_if' => 'Please provide a concise reason when rejecting a teacher application.',
        ]);
        $teacher->update([
            'teacher_approval_status' => $data['decision'],
            'teacher_reviewed_by' => $request->user()->id,
            'teacher_reviewed_at' => now(),
            'teacher_rejection_reason' => $data['decision'] === 'rejected' ? ($data['reason'] ?? null) : null,
        ]);
        $teacher->notify(new TeacherApprovalDecisionNotification($data['decision'] === 'approved', $data['reason'] ?? null));

        return back()->with('success', 'Teacher application updated.');
    }
}
