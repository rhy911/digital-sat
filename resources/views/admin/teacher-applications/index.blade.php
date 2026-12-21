@php
    $tabs = [
        'pending' => 'Pending',
        'rejected' => 'Rejected',
        'all' => 'All',
    ];
    $emptyMessage = match ($status) {
        'pending' => 'No pending teacher applications.',
        'rejected' => 'No rejected teacher applications.',
        default => 'No pending or rejected applications.',
    };
@endphp
<x-layouts.student :user="auth()->user()" title="Teacher applications">
    <div class="app-shell app-shell--no-list">
        <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser(auth()->user())" :avatar-label="auth()->user()->initials"
            :items="\App\Support\NavRail::forUser(auth()->user(), 'applications')" />

        <main class="shell-content">
            <div class="teacher-apps-shell flex flex-col gap-5">
                <x-ui.flash />

                <header class="page-header">
                    <h1>Teacher applications</h1>
                    <p>Approve verified educators before they can create classes or content.</p>
                </header>

                <x-admin.health-strip />

                <nav class="filter-tabs" aria-label="Application status">
                    @foreach ($tabs as $key => $label)
                        <a href="{{ route('admin.teacher-applications.index', ['status' => $key]) }}"
                            class="filter-tab {{ $status === $key ? 'is-active' : '' }}"
                            @if ($status === $key) aria-current="page" @endif>
                            <span>{{ $label }}</span>
                            <span class="filter-tab__count">{{ number_format($counts[$key]) }}</span>
                        </a>
                    @endforeach
                </nav>

                <p class="teacher-apps-scroll-cue md:hidden">Scroll horizontally to view all columns and actions.</p>

                <div class="ui-card teacher-apps-table-wrap border" tabindex="0" role="region" aria-label="Teacher applications">
                    <table class="teacher-apps-table">
                        <thead>
                            <tr>
                                <th scope="col">Applicant</th>
                                <th scope="col">Status</th>
                                <th scope="col">Joined</th>
                                <th scope="col" class="w-88">Decision</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($applications as $teacher)
                                @php
                                    $isOpenReject = (int) old('rejected_teacher_id') === $teacher->id;
                                    $hasRowError = $isOpenReject && $errors->has('reason');
                                @endphp
                                <tr>
                                    <td class="min-w-56">
                                        <div class="teacher-apps-applicant__name">{{ $teacher->name }}</div>
                                        <div class="teacher-apps-applicant__email">{{ $teacher->email }}</div>
                                        @if ($teacher->teacher_approval_status === 'rejected' && $teacher->teacher_rejection_reason)
                                            <p class="teacher-apps-reason">
                                                <strong>Rejection reason:</strong> {{ $teacher->teacher_rejection_reason }}
                                            </p>
                                        @endif
                                    </td>
                                    <td>
                                        <x-ui.status-badge :status="$teacher->teacher_approval_status === 'rejected' ? 'danger' : 'warning'">
                                            {{ ucfirst($teacher->teacher_approval_status) }}
                                        </x-ui.status-badge>
                                    </td>
                                    <td class="teacher-apps-date">{{ $teacher->created_at->format('M j, Y') }}</td>
                                    <td>
                                        <form method="POST" action="{{ route('admin.teacher-applications.decide', $teacher) }}"
                                            class="flex flex-wrap items-start gap-2">
                                            @csrf
                                            <input type="hidden" name="rejected_teacher_id" value="{{ $teacher->id }}">
                                            <x-ui.button type="submit" name="decision" value="approved" formnovalidate
                                                variant="secondary" size="sm">Approve</x-ui.button>

                                            <details class="teacher-apps-reject" @if ($isOpenReject) open @endif>
                                                <summary class="teacher-apps-reject__trigger">Reject&hellip;</summary>
                                                <div class="teacher-apps-reject__form">
                                                    <label for="reject-reason-{{ $teacher->id }}">Rejection reason</label>
                                                    <textarea id="reject-reason-{{ $teacher->id }}" name="reason" rows="2" required maxlength="2000"
                                                        placeholder="Explain why the request cannot be approved"
                                                        @if ($hasRowError) aria-invalid="true" aria-describedby="reject-error-{{ $teacher->id }}" @endif>{{ $isOpenReject ? old('reason') : ($teacher->teacher_rejection_reason ?? '') }}</textarea>
                                                    @if ($hasRowError)
                                                        <p id="reject-error-{{ $teacher->id }}" class="teacher-apps-field-error" role="alert">{{ $errors->first('reason') }}</p>
                                                    @endif
                                                    <div class="flex justify-end">
                                                        <x-ui.button type="submit" name="decision" value="rejected" variant="danger" size="sm">Confirm reject</x-ui.button>
                                                    </div>
                                                </div>
                                            </details>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="teacher-apps-empty">{{ $emptyMessage }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{ $applications->links() }}
            </div>
        </main>
    </div>
</x-layouts.student>
