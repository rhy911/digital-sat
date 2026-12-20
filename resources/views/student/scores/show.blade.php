@php
    $viewer = $authUser ?? auth()->user();
    $isGuest = (bool) ($viewer?->is_guest);
    $isTeacherView = $viewer && $viewer->role !== 'student' && ! $isGuest;
    $userInitials = $viewer->initials ?? 'U';
@endphp

<x-layouts.student :user="$viewer" title="Score Details - {{ $user->name }} — {{ $userTest->test->title }}" header-type="none" ui="product" :body-class="$isTeacherView ? 'antialiased teacher-workspace' : 'antialiased'">
    @push('styles')
        @vite(['resources/css/classroom-workspace.css', 'resources/css/student/scores.css', 'resources/js/question-renderer.js'])
    @endpush

    <div @class(['app-shell', 'app-shell--guest' => $isGuest]) x-data="{ searchQuery: '', statusFilter: 'all' }">

        @if (! $isGuest)
            <!-- COLUMN 1: ICON RAIL -->
            <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser($viewer)" :avatar-label="$userInitials"
                :items="\App\Support\NavRail::forUser($viewer, $isTeacherView ? 'reports' : 'scores')" />

            <!-- COLUMN 2: ATTEMPTS LIST -->
            <x-shell.sidebar-list :title="$isTeacherView ? $user->name . ' Scores' : 'My Scores'"
                item-label="attempts"
                count-text="{{ $attempts->count() }} completed"
                search-placeholder="Search attempts..." :filters="[
                    ['value' => 'all', 'label' => 'All'],
                    ['value' => 'full', 'label' => 'Full tests'],
                    ['value' => 'section', 'label' => 'Sections'],
                ]" :items="$attempts
                    ->map(
                        fn($a) => [
                            'route' => route('student.scores.show', $a),
                            'name' => $a->test->title,
                            'status' => $a->attempt_type,
                            'selected' => $a->ulid === $selectedUlid,
                            'meta' => [
                                optional($a->completed_at)->format('M j, Y'),
                                $a->attempt_type === 'section'
                                    ? (($a->section_type === 'reading_writing' ? $a->score_reading_writing : $a->score_math) !== null
                                        ? (($a->section_type === 'reading_writing' ? $a->score_reading_writing : $a->score_math) . ' / 800')
                                        : 'Practice attempt')
                                    : ($a->total_score !== null ? ($a->total_score . ' / 1600') : 'Practice attempt'),
                            ],
                        ],
                    )
                    ->all()">
            </x-shell.sidebar-list>
        @endif

        <!-- COLUMN 3: LEDGER PANE (continuous paper workspace, no corkboard) -->
        <div class="ledger-pane no-corkboard">
            <x-ui.flash />

            <!-- MAIN LEDGER COLUMN -->
            <div class="binder-panel">
                @if ($isGuest)
                    <div class="sd-guest-top-bar">
                        <x-brand.wordmark href="/" size="md" tone="brand" />
                        <div style="display: flex; gap: 0.5rem; align-items: center;">
                            <a href="{{ route('exam-join.link-account', ['destination' => 'signup']) }}"
                               class="sd-guest-btn sd-guest-btn-primary">
                                Sign Up
                            </a>
                            <a href="{{ route('exam-join.link-account', ['destination' => 'signin']) }}"
                               class="sd-guest-btn sd-guest-btn-secondary">
                                Sign In
                            </a>
                        </div>
                    </div>

                    <div class="sd-guest-banner">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink: 0;">
                            <circle cx="12" cy="12" r="10" />
                            <line x1="12" y1="16" x2="12" y2="12" />
                            <line x1="12" y1="8" x2="12.01" y2="8" />
                        </svg>
                        <span style="font-size: 0.875rem; color: #1e3a8a;">
                            <strong>This result is not saved yet.</strong>
                            <a href="{{ route('exam-join.link-account', ['destination' => 'signin']) }}" style="color: #1d4ed8; font-weight: 600; text-decoration: underline;">Sign in</a> or
                            <a href="{{ route('exam-join.link-account', ['destination' => 'signup']) }}" style="color: #1d4ed8; font-weight: 600; text-decoration: underline;">sign up</a> and it moves to your account, alongside your other scores.
                        </span>
                    </div>
                @endif

                @php
                    $versionMeta = $userTest->test?->versionMetadata();
                @endphp
                @if ($versionMeta && $versionMeta['has_newer_version'])
                    <div style="margin-bottom: 1.25rem; padding: 0.85rem 1.15rem; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 0.75rem; color: #1e40af; font-size: 0.875rem; display: flex; align-items: center; gap: 0.75rem;">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink: 0;">
                            <circle cx="12" cy="12" r="10" />
                            <line x1="12" y1="16" x2="12" y2="12" />
                            <line x1="12" y1="8" x2="12.01" y2="8" />
                        </svg>
                        <span>This score report is for Version {{ $versionMeta['version_number'] ?? 1 }} of this test. A newer version (v{{ $versionMeta['latest_version_number'] }}) has since been published.</span>
                    </div>
                @endif

                <div class="ledger-header" style="display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; flex-wrap: wrap; margin-bottom: 1.5rem; padding-bottom: 1rem; border-bottom: 1px solid var(--ds-border-default, #e2e8f0);">
                    <div class="dh-left" style="flex: 1 1 16rem; min-width: 0;">
                        @if ($isTeacherView)
                            <div class="sd-teacher-student-card">
                                <span class="sd-teacher-student-badge">Student</span>
                                <span class="sd-teacher-student-name">{{ $user->name }}</span>
                                <span class="sd-teacher-student-email">({{ $user->email }})</span>
                            </div>
                        @endif

                        <h1 style="font-size: 1.6rem; font-weight: 800; color: var(--ds-text-primary, #0f172a); line-height: 1.25; margin: 0;">{{ $userTest->test->title }}</h1>
                        <div class="dh-desc" style="font-size: 0.85rem; color: var(--ds-text-secondary, #64748b); margin-top: 0.35rem;">
                            <span>{{ $userTest->attempt_type === 'section' ? ($userTest->section_type === 'reading_writing' ? 'Reading & Writing section' : 'Math section') : 'Full-length practice test' }}</span>
                            &middot;
                            <span>Completed {{ optional($userTest->completed_at)->format('F j, Y') ?: 'In progress' }}</span>
                            @if ($userTest->assignment)
                                &middot;
                                <span>via {{ $userTest->assignment->classroom?->name ?: ($userTest->assignment->title ?: 'Assignment') }}</span>
                            @elseif ($userTest->examSession)
                                &middot;
                                <span>via {{ $userTest->examSession->title ?: 'Exam Session' }}</span>
                            @else
                                &middot;
                                <span>Self-Paced Practice</span>
                            @endif
                        </div>
                    </div>

                    <div class="dh-right" style="display: flex; gap: 0.75rem; align-items: center;">
                        @if (! $isGuest)
                            <a href="{{ $progressUrl }}"
                               class="sd-action-btn secondary"
                               title="View long-term progress analytics">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                    <polyline points="23 6 13.5 15.5 8.5 10.5 1 18"></polyline>
                                    <polyline points="17 6 23 6 23 12"></polyline>
                                </svg>
                                View Progress
                            </a>
                        @endif
                    </div>
                </div>

                @if (! empty($sectionMergeState['requires_merge']) || ! empty($sectionMergeState['can_optional_merge']))
                    <div class="section-merge-banner {{ ! empty($sectionMergeState['requires_merge']) ? 'is-required' : '' }}" role="region" aria-label="Combine completed sections">
                        <div class="section-merge-banner__copy">
                            @if (! empty($sectionMergeState['requires_merge']))
                                <strong>You have completed a full test, choose sections to merge score.</strong>
                                <span>Select one Reading &amp; Writing and one Math section below to combine into a full 1600 score report. Unselected attempts stay saved in My Scores.</span>
                            @else
                                <strong>You have a completed opposite section available to combine.</strong>
                                <span>Optionally merge this section with an earlier unmerged attempt, or continue practicing fresh retakes freely.</span>
                            @endif
                        </div>
                        <x-ui.button type="button" variant="primary" size="sm" id="btn-banner-section-merge">
                            {{ ! empty($sectionMergeState['requires_merge']) ? 'Choose sections to merge' : 'Merge sections' }}
                        </x-ui.button>
                    </div>
                @endif

                @include('student.scores.partials.report')

                @if (! empty($hasMorePaidTests))
                    <section class="commerce-analysis-bridge" aria-labelledby="score-store-bridge-title">
                        <div>
                            <strong id="score-store-bridge-title">Ready to measure your next score jump?</strong>
                            <p>Unlock more full adaptive tests to build your score trend, track pacing, and spot recurring mistake patterns.</p>
                        </div>
                        <x-ui.button :href="route('commerce.store')" variant="secondary" size="sm">Explore practice store</x-ui.button>
                    </section>
                @endif
            </div>
        </div>
    </div>

    @include('student.scores.partials.modal')

    @if (! empty($sectionMergeState['rw_candidates']) && ! empty($sectionMergeState['math_candidates']) && ! empty($mergeTargetTestId))
        <div id="sectionMergeModal" class="sd-modal-backdrop hidden" role="dialog" aria-modal="true" aria-labelledby="sectionMergeModalTitle"
            data-auto-open="{{ (! empty($sectionMergeState['requires_merge']) && $userTest->attempt_type === 'section') ? 'true' : 'false' }}">
            <div class="sd-modal sd-merge-modal" tabindex="-1">
                <div class="sd-modal-header">
                    <h3 class="sd-modal-title" id="sectionMergeModalTitle">You have completed a full test, choose sections to merge score</h3>
                    <button class="sd-modal-close" id="sectionMergeCloseBtn" type="button" aria-label="Close merge dialog" data-dialog-initial-focus>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                            <line x1="18" y1="6" x2="6" y2="18" />
                            <line x1="6" y1="6" x2="18" y2="18" />
                        </svg>
                    </button>
                </div>
                <form id="sectionMergeForm" data-merge-url="{{ route('engine.test.merge-sections', ['test_id' => $mergeTargetTestId]) }}">
                    <div class="sd-modal-body">
                        <p class="section-merge-intro">
                            Choose one Reading &amp; Writing section and one Math section to combine into your full test report. The newest section attempts are selected by default, and any unselected attempts will remain in My Scores as separate section reports.
                        </p>
                        <div id="sectionMergeError" class="section-merge-error" role="alert" hidden></div>
                        <div class="section-merge-columns">
                            @foreach ([
                                ['legend' => 'Reading & Writing', 'name' => 'rw_attempt_ulid', 'candidates' => $sectionMergeState['rw_candidates'], 'default' => $sectionMergeState['default_rw_ulid']],
                                ['legend' => 'Math', 'name' => 'math_attempt_ulid', 'candidates' => $sectionMergeState['math_candidates'], 'default' => $sectionMergeState['default_math_ulid']],
                            ] as $column)
                                <fieldset class="section-merge-column">
                                    <legend class="section-merge-column__title">{{ $column['legend'] }}</legend>
                                    @foreach ($column['candidates'] as $idx => $candidate)
                                        <label class="section-merge-option">
                                            <input type="radio" name="{{ $column['name'] }}" value="{{ $candidate['ulid'] }}"
                                                data-score="{{ $candidate['score'] ?? '' }}"
                                                @checked($candidate['ulid'] === $column['default'])>
                                            <span class="section-merge-option__body">
                                                <span class="section-merge-option__top">
                                                    <strong>{{ $candidate['score'] !== null ? $candidate['score'].' / 800' : 'Completed (Raw)' }}</strong>
                                                    @if ($idx === 0)
                                                        <span class="section-merge-tag is-newest">Newest</span>
                                                    @elseif (! $candidate['is_fresh'])
                                                        <span class="section-merge-tag">Earlier candidate</span>
                                                    @endif
                                                </span>
                                                <span class="section-merge-option__meta">{{ $candidate['completed_at_label'] }}</span>
                                            </span>
                                        </label>
                                    @endforeach
                                </fieldset>
                            @endforeach
                        </div>
                        <div class="section-merge-preview" id="sectionMergePreview" hidden></div>
                    </div>
                    <div class="sd-modal-footer">
                        <button type="button" class="sd-modal-btn-close" id="sectionMergeCancelBtn">Later</button>
                        <x-ui.button type="submit" variant="primary" id="btnConfirmSectionMerge">Merge selected sections</x-ui.button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <x-slot name="scripts">
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                if (typeof window.initScoreDetailsPage === 'function') {
                    window.initScoreDetailsPage();
                }
            });
        </script>
    </x-slot>
</x-layouts.student>
