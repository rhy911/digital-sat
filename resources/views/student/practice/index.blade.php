<x-layouts.student :user="$user" title="Test Library" header-type="none" ui="product">
    @push('styles')
        @vite(['resources/css/classroom-workspace.css', 'resources/css/student/practice.css', 'resources/css/student/analytics.css'])
    @endpush

    @php
        $viewerCanSeePrivate = $user->role === 'teacher';
        $initialVisibleTests = ($isAdmin && ! $viewerCanSeePrivate)
            ? $tests->where('is_public', true)->values()
            : $tests;
        $initialFeaturedVisibleCount = $featuredTests
            ->filter(fn($t) => ! ($isAdmin && ! $t->is_public))
            ->count();
        $initialHiddenCount = $isAdmin ? $tests->where('is_public', false)->count() : 0;
        $initialCategories = $libraryGroups
            ->filter(fn($g) => ! $g['is_ungrouped'])
            ->filter(fn($g) => $g['tests']->contains(fn($t) => ! ($isAdmin && ! $t->is_public)))
            ->pluck('raw_category')
            ->values();
        $initialFormatTypes = $initialVisibleTests->pluck('test_type')->filter()->unique()->all();
        $initialFormats = collect(\App\Models\Test::libraryTypeOptions())
            ->filter(fn(string $label, string $key) => in_array($key, $initialFormatTypes, true));
        $showGroupPills = $initialCategories->isNotEmpty() && $initialVisibleTests->isNotEmpty();
        $showFormatPills = $initialFormats->count() > 1 && $initialVisibleTests->isNotEmpty();
        $showInitialFilterBar = $showGroupPills || $showFormatPills;
        $allLibraryCategories = $isAdmin
            ? $libraryGroups->filter(fn($g) => ! $g['is_ungrouped'])->pluck('raw_category')->values()
            : collect();
    @endphp

    <div class="app-shell app-shell--no-list">
        <!-- COLUMN 1: ICON RAIL -->
        <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser($user)" :avatar-label="$user->initials"
            :items="\App\Support\NavRail::forUser($user, 'practice')" />

        <!-- COLUMN 2: CONTENT -->
        <div class="shell-content" id="practiceLibraryRoot"
            data-is-admin="{{ $isAdmin ? '1' : '0' }}"
            data-user-id="{{ $user->id }}"
            data-viewer-can-see-private="{{ $viewerCanSeePrivate ? '1' : '0' }}"
            data-reorder-url="{{ $isAdmin ? route('admin.test-library.reorder') : '' }}"
            data-bulk-url="{{ $isAdmin ? route('admin.test-library.bulk') : '' }}"
            data-update-url-template="{{ $isAdmin ? str_replace('999999', '__TEST_ID__', route('admin.test-library.update', ['test' => 999999])) : '' }}">
            <x-ui.flash />

            <div class="binder-panel">
                <div class="ledger-header">
                    <div class="dh-left">
                        <h2>{{ __('classroom.nav_practice') }} <span class="handwriting status-quote">"Practice makes perfect"</span></h2>
                        <div class="dh-desc">
                            Pick an active practice test, then continue an unfinished attempt or start fresh.
                        </div>
                    </div>
                    <div class="library-header-actions">
                        @if ($isAdmin)
                            <button type="button" id="manageLibraryToggle" class="btn-outline library-manage-toggle" aria-pressed="false">
                                <span data-manage-label>{{ $initialHiddenCount > 0 ? "Manage Library ({$initialHiddenCount} hidden)" : 'Manage Library' }}</span>
                            </button>
                        @endif
                        <a href="{{ route('student.scores.index') }}" class="btn-outline">My Score Reports</a>
                        <a href="{{ route('test.preview') }}" class="btn-outline">Preview test format</a>
                    </div>
                </div>

                <div id="ajaxErrorContainer" class="toast toast-error hidden" role="alert" style="margin-top: 18px;">
                    <span id="ajaxErrorMessage"></span>
                </div>
                <div id="libraryLiveStatus" class="sr-only-live" aria-live="polite"></div>

                @if ($inProgressAttempts->isNotEmpty())
                    <section class="library-section" aria-labelledby="active-work-title">
                        <div class="library-section-head">
                            <h3 id="active-work-title" class="library-section-heading">Continue where you left off</h3>
                        </div>
                        <div class="library-resume-grid">
                            @foreach ($inProgressAttempts as $attempt)
                                @php
                                    $moduleUlid =
                                        $attempt->currentModule?->ulid ??
                                        $attempt->test?->sections?->first()?->modules?->first()?->ulid;
                                    $currentModule = $attempt->currentModule;
                                    $currentSection = $currentModule?->section;
                                @endphp
                                <article class="library-resume-card">
                                    <div class="library-resume-card__info">
                                        <div class="library-resume-icon" aria-hidden="true">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                                <path d="M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" stroke-linecap="round" stroke-linejoin="round" />
                                                <path d="M15.91 11.672a.375.375 0 0 1 0 .656l-5.603 3.113a.375.375 0 0 1-.557-.328V8.887c0-.286.307-.466.557-.327l5.603 3.112Z" stroke-linecap="round" stroke-linejoin="round" />
                                            </svg>
                                        </div>
                                        <div>
                                            <span class="library-resume-card__title">{{ $attempt->test->title }}</span>
                                            <span class="library-resume-card__status">
                                                @if ($currentModule && $currentSection)
                                                    Currently on: {{ $currentSection->name }} &bull; Module {{ $currentModule->module_number }}
                                                @else
                                                    Ready to start: Section 1, Module 1
                                                @endif
                                            </span>
                                            <span class="library-resume-card__meta">
                                                Last active {{ $attempt->updated_at->diffForHumans() }}
                                            </span>
                                        </div>
                                    </div>

                                    <div class="library-resume-card__action">
                                        @if ($moduleUlid && !$attempt->assignment_id)
                                            {{-- Same confirmation the test card below opens: attempt-options
                                                 only knows about self-study attempts, so an assignment attempt
                                                 keeps the direct link. --}}
                                            <button type="button" class="library-btn-primary"
                                                data-test-id="{{ $attempt->test_id }}">
                                                Resume
                                            </button>
                                        @elseif ($moduleUlid)
                                            <a href="{{ route('engine.session', ['ulid' => $moduleUlid]) }}?attempt={{ $attempt->ulid }}"
                                                class="library-btn-primary">
                                                Resume
                                            </a>
                                        @else
                                            <span class="library-btn-outline" aria-disabled="true">Unavailable</span>
                                        @endif
                                    </div>
                                </article>
                            @endforeach
                        </div>
                    </section>
                @endif

                <section class="library-section" id="libraryCatalogSection" aria-label="Test library catalog">
                    @if ($isAdmin)
                        <div id="libraryManageToolbar" class="library-manage-toolbar" hidden>
                            <div class="library-manage-toolbar__copy">
                                <strong>Manage mode:</strong> Drag cards within or across groups, tick cards for bulk actions, or edit groups.
                            </div>
                            <div class="library-manage-toolbar__controls">
                                <div class="library-sort-wrap">
                                    <button type="button" id="openSortMenuBtn" class="library-admin-btn" aria-haspopup="true" aria-expanded="false" aria-controls="librarySortMenu">
                                        Sort by <span aria-hidden="true">&#9662;</span>
                                    </button>
                                    <div id="librarySortMenu" class="library-sort-menu" role="region" aria-label="Quick sort tests" hidden>
                                        <div class="library-sort-scope">
                                            <label for="librarySortScopeSelect" class="library-sort-scope__label">Apply to</label>
                                            <select id="librarySortScopeSelect" class="library-sort-scope__select">
                                                <option value="all_groups">All groups</option>
                                                <option value="featured">Featured tests</option>
                                            </select>
                                        </div>
                                        <div class="library-sort-options" role="group" aria-label="Sort presets">
                                            <button type="button" class="library-sort-option" data-sort-by="name_asc">Name (A &rarr; Z)</button>
                                            <button type="button" class="library-sort-option" data-sort-by="name_desc">Name (Z &rarr; A)</button>
                                            <button type="button" class="library-sort-option" data-sort-by="date_desc">Date uploaded (Newest)</button>
                                            <button type="button" class="library-sort-option" data-sort-by="date_asc">Date uploaded (Oldest)</button>
                                            <button type="button" class="library-sort-option" data-sort-by="format">Test format</button>
                                            <button type="button" class="library-sort-option" data-sort-by="visibility">Visibility (Public first)</button>
                                        </div>
                                    </div>
                                </div>
                                <button type="button" id="openManageGroupsBtn" class="library-admin-btn library-admin-btn--brand">Manage Groups</button>
                                <span id="libraryManageCounts" class="library-manage-counts">{{ $initialVisibleTests->count() }} public &middot; {{ $initialHiddenCount }} hidden</span>
                                <div class="library-manage-tabs" role="group" aria-label="Manage visibility filter">
                                    <button type="button" class="library-manage-tab is-active" data-manage-visibility="all" aria-pressed="true">All</button>
                                    <button type="button" class="library-manage-tab" data-manage-visibility="public" aria-pressed="false">Public</button>
                                    <button type="button" class="library-manage-tab" data-manage-visibility="hidden" aria-pressed="false">Hidden</button>
                                </div>
                            </div>
                        </div>

                        <div id="librarySortUndoBar" class="library-sort-undo-bar" hidden>
                            <span id="librarySortUndoText" class="library-sort-undo-bar__text"></span>
                            <div class="library-sort-undo-bar__actions">
                                <button type="button" id="librarySortUndoBtn" class="library-admin-btn library-admin-btn--brand">Undo sort</button>
                                <button type="button" id="librarySortUndoDismissBtn" class="library-admin-btn">Dismiss</button>
                            </div>
                        </div>

                        <div id="libraryBulkBar" class="library-bulk-bar" hidden>
                            <div class="library-bulk-bar__left">
                                <strong id="libraryBulkCount">0 selected</strong>
                                <button type="button" id="libraryBulkClearBtn" class="library-admin-btn">Clear</button>
                            </div>
                            <div class="library-bulk-bar__actions">
                                <select id="libraryBulkGroupSelect" aria-label="Move selected tests to group" class="library-bulk-select"></select>
                                <input id="libraryBulkNewGroupInput" type="text" maxlength="80" placeholder="New group name" class="library-bulk-input" hidden>
                                <button type="button" id="libraryBulkMoveBtn" class="library-admin-btn library-admin-btn--brand">Move to group</button>
                                <button type="button" data-bulk-action="feature" class="library-admin-btn">Feature</button>
                                <button type="button" data-bulk-action="unfeature" class="library-admin-btn">Unfeature</button>
                                <button type="button" data-bulk-action="show" class="library-admin-btn">Show</button>
                                <button type="button" data-bulk-action="hide" class="library-admin-btn">Hide</button>
                            </div>
                        </div>
                    @endif

                    <div id="libraryFilterWrap" class="library-filter-wrap" @unless ($showInitialFilterBar) hidden @endunless>
                        <div class="library-filter-rows">
                            <div id="libraryFilterBar" class="library-filter-bar" role="group" aria-label="Filter tests by group" @unless ($showGroupPills) hidden @endunless>
                                @if ($showGroupPills)
                                    <button type="button" class="library-filter-pill is-active" data-filter-key="all" aria-pressed="true">All</button>
                                    @foreach ($initialCategories as $cat)
                                        <button type="button" class="library-filter-pill" data-filter-key="category:{{ $cat }}" aria-pressed="false">{{ $cat }}</button>
                                    @endforeach
                                @endif
                            </div>
                            <div id="libraryFormatFilterBar" class="library-filter-bar library-filter-bar--formats" role="group" aria-label="Filter tests by format" @unless ($showFormatPills) hidden @endunless>
                                @if ($showFormatPills)
                                    <span class="library-filter-label" aria-hidden="true">Format</span>
                                    <button type="button" class="library-filter-pill is-active" data-format-filter="all" aria-pressed="true">All formats</button>
                                    @foreach ($initialFormats as $formatKey => $formatLabel)
                                        <button type="button" class="library-filter-pill" data-format-filter="{{ $formatKey }}" aria-pressed="false">{{ $formatLabel }}</button>
                                    @endforeach
                                @endif
                            </div>
                        </div>
                        <button type="button" id="libraryExpandAllBtn" class="library-admin-btn library-expand-all-btn" @unless ($showGroupPills) hidden @endunless>
                            Expand all
                        </button>
                    </div>

                    @if ($tests->isNotEmpty())
                        <section class="library-section library-featured-section" id="libraryFeaturedSection" data-drop-zone="featured" aria-labelledby="featured-library-title" @if ($initialFeaturedVisibleCount === 0) hidden @endif>
                            <div class="library-section-head">
                                <h3 id="featured-library-title" class="library-section-heading">Featured tests</h3>
                                <span id="libraryFeaturedCount" class="library-count">{{ $initialFeaturedVisibleCount }}
                                    {{ \Illuminate\Support\Str::plural('test', $initialFeaturedVisibleCount) }}</span>
                            </div>
                            <div class="tests-grid library-featured-grid" id="libraryFeaturedGrid" data-drop-zone="featured">
                                @foreach ($featuredTests as $test)
                                    @include('student.practice.partials.test-card', [
                                        'test' => $test,
                                        'isAdmin' => $isAdmin,
                                        'typeLockReasons' => $typeLockReasons,
                                        'position' => $loop->iteration,
                                        'slot' => 'featured',
                                    ])
                                @endforeach
                            </div>
                        </section>

                        <div id="libraryGroupsContainer" class="library-groups-container">
                            @php $seenFirstVisibleGroup = false; @endphp
                            @foreach ($libraryGroups as $group)
                                @php
                                    $groupVisibleTests = ($isAdmin && ! $viewerCanSeePrivate)
                                        ? $group['tests']->where('is_public', true)->values()
                                        : $group['tests'];
                                    $groupVisibleCount = $groupVisibleTests->count();
                                    $groupHiddenCount = $isAdmin ? $group['tests']->where('is_public', false)->count() : 0;
                                    $inProgressInGroup = $groupVisibleTests->filter(fn($t) => $t->userTests->where('status', 'in_progress')->isNotEmpty())->count();
                                    $completedInGroup = $groupVisibleTests->filter(fn($t) => $t->userTests->where('status', 'completed')->isNotEmpty())->count();
                                    $isFirstVisibleGroup = false;
                                    if ($groupVisibleCount > 0 && ! $seenFirstVisibleGroup) {
                                        $isFirstVisibleGroup = true;
                                        $seenFirstVisibleGroup = true;
                                    }
                                    $isCollapsible = $initialCategories->isNotEmpty();
                                    $defaultOpen = ! $isCollapsible || $isFirstVisibleGroup || $inProgressInGroup > 0;
                                    $panelId = 'library-group-panel-' . $loop->index;
                                @endphp
                                <section class="library-group-section {{ $isCollapsible ? 'is-collapsible' : '' }}"
                                    data-group-section="1"
                                    data-group-key="{{ $group['key'] }}"
                                    data-group-name="{{ $group['raw_category'] }}"
                                    data-is-ungrouped="{{ $group['is_ungrouped'] ? '1' : '0' }}"
                                    data-default-open="{{ $defaultOpen ? '1' : '0' }}"
                                    @if ($groupVisibleCount === 0) hidden @endif>
                                    <div class="library-group-head-row">
                                        @if ($isCollapsible)
                                            <button type="button" class="library-group-header" data-group-toggle aria-expanded="{{ $defaultOpen ? 'true' : 'false' }}" aria-controls="{{ $panelId }}">
                                                <span class="library-group-header__left">
                                                    <svg class="library-group-chevron" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                                        <path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd" />
                                                    </svg>
                                                    <span class="library-group-title">{{ $group['name'] }}</span>
                                                </span>
                                                <span class="library-group-badges">
                                                    @if ($completedInGroup > 0)
                                                        <span class="library-group-progress">{{ $completedInGroup }}/{{ $groupVisibleCount }} completed</span>
                                                    @endif
                                                    @if ($inProgressInGroup > 0)
                                                        <span class="library-group-progress is-active">{{ $inProgressInGroup }} in progress</span>
                                                    @endif
                                                    <span class="library-count" data-group-count>{{ $groupVisibleCount }} {{ \Illuminate\Support\Str::plural('test', $groupVisibleCount) }}</span>
                                                </span>
                                            </button>
                                        @else
                                            <div class="library-section-head library-group-static-head">
                                                <h3 id="practice-library-title" class="library-section-heading library-group-title">{{ $group['name'] }}</h3>
                                                <span class="library-count" data-group-count>{{ $groupVisibleCount }} {{ \Illuminate\Support\Str::plural('test', $groupVisibleCount) }}</span>
                                            </div>
                                        @endif
                                    </div>
                                    <div class="library-group-panel" id="{{ $panelId }}" @unless ($defaultOpen) hidden @endunless>
                                        <div class="tests-grid library-group-grid" data-group-grid @if ($group['is_ungrouped']) id="libraryTestsGrid" @endif>
                                            @foreach ($group['tests'] as $test)
                                                @include('student.practice.partials.test-card', [
                                                    'test' => $test,
                                                    'isAdmin' => $isAdmin,
                                                    'typeLockReasons' => $typeLockReasons,
                                                    'position' => $loop->iteration,
                                                    'slot' => 'group',
                                                ])
                                            @endforeach
                                        </div>
                                        <div class="library-group-empty-drop" data-group-empty-drop hidden>
                                            Drop tests here or select cards to move into this group.
                                        </div>
                                    </div>
                                </section>
                            @endforeach
                        </div>

                        <div id="libraryFilterEmpty" class="empty-grid-cell library-empty-note" hidden>
                            <strong>No tests match this filter</strong>
                            <p style="margin-top: 4px;">Choose another group or test format, or reset filters to view every available test.</p>
                            <button type="button" id="libraryResetFiltersBtn" class="library-admin-btn library-admin-btn--brand" style="margin-top: 10px;">
                                Reset filters
                            </button>
                        </div>

                        @if ($isAdmin)
                            <div id="libraryHiddenOnlyEmpty" class="empty-grid-cell library-empty-note" @if ($initialVisibleTests->isNotEmpty() || $initialHiddenCount === 0) hidden @endif>
                                <strong>No public tests in the student library</strong>
                                <p style="margin-top: 4px;">All active tests are currently hidden. Click <strong>Manage Library</strong> above to reveal or reorder tests.</p>
                            </div>
                        @endif
                    @else
                        <div class="empty-grid-cell">
                            <strong>No active practice tests</strong>
                            <p style="margin-top: 4px;">Ask a teacher to publish a practice test, then return here to begin.</p>
                        </div>
                    @endif
                </section>
            </div>
        </div>
    </div>

    <div id="attemptModal" class="ds-modal" aria-modal="true" role="dialog" aria-labelledby="attemptModalTitle">
        <div class="ds-modal__backdrop"></div>

        <div class="ds-modal__content">
            <div class="ds-modal__icon ds-modal__icon--warning">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5"
                    stroke="currentColor" class="h-6 w-6" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round"
                        d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z" />
                </svg>
            </div>
            <div>
                <h3 id="attemptModalTitle" class="ds-modal__title">Resume or start fresh?</h3>
                <p class="ds-modal__body">
                    You have an unfinished attempt for this practice test. Continue where you left off or start a fresh
                    attempt.
                </p>
            </div>

            <div class="ds-modal__actions">
                <x-ui.button id="btnContinueAttempt" type="button" variant="primary">
                    Continue in progress
                </x-ui.button>
                <x-ui.button id="btnFreshAttempt" type="button" variant="secondary">
                    Start fresh
                </x-ui.button>
                <x-ui.button id="btnCancelAttempt" type="button" variant="secondary"
                    style="border-color: transparent; background: transparent;">
                    Cancel
                </x-ui.button>
            </div>
        </div>
    </div>

    <!-- READY START MODAL FOR FRESH PRACTICE TESTS -->
    <div id="readyStartModal" class="ds-modal" aria-modal="true" role="dialog" aria-labelledby="readyStartModalTitle">
        <div class="ds-modal__backdrop"></div>

        <div class="ds-modal__content">
            <div class="ds-modal__icon" style="background: var(--accent-soft); color: var(--accent);">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8"
                    stroke="currentColor" class="h-6 w-6" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round"
                        d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
            </div>
            <div>
                <h3 id="readyStartModalTitle" class="ds-modal__title">Ready to Begin Practice Test?</h3>
                <div class="ds-modal__body mt-2 text-xs text-slate-600 leading-relaxed">
                    Review your readiness before launching:
                    <ul class="list-disc pl-4 mt-2 space-y-1 text-xs text-slate-600">
                        <li>Ensure you have a stable internet connection.</li>
                        <li>Timer starts immediately when you click <strong>I'm Ready</strong>.</li>
                        <li>Built-in calculator &amp; reference sheet are provided inside engine.</li>
                    </ul>
                </div>
            </div>

            <div class="ds-modal__actions mt-4">
                <x-ui.button id="btnConfirmReadyStart" type="button" variant="primary">
                    I'm Ready — Begin Test
                </x-ui.button>
                <x-ui.button id="btnCancelReadyStart" type="button" variant="secondary">
                    Cancel
                </x-ui.button>
            </div>
        </div>
    </div>

    @if ($isAdmin)
        <div id="libraryQuickEditModal" class="ds-modal library-edit-modal" aria-modal="true" role="dialog" aria-labelledby="quickEditModalTitle">
            <div class="ds-modal__backdrop"></div>

            <div class="ds-modal__content">
                <h3 id="quickEditModalTitle" class="ds-modal__title">Quick Edit Test Library Card</h3>
                <div id="quickEditErrors" class="library-edit-errors" role="alert" hidden></div>

                <form id="libraryQuickEditForm" class="library-edit-form">
                    <div class="library-edit-field">
                        <label for="quickEditTitle">Title</label>
                        <input id="quickEditTitle" name="title" type="text" maxlength="255" required>
                    </div>

                    <div class="library-edit-field">
                        <label for="quickEditDescription">Description</label>
                        <textarea id="quickEditDescription" name="description" rows="3" maxlength="2000" placeholder="Short summary shown on the Test Library card"></textarea>
                    </div>

                    <div class="library-edit-field">
                        <label for="quickEditCategory">Category label</label>
                        <input id="quickEditCategory" name="library_category" type="text" maxlength="80" list="libraryCategoriesList" placeholder="e.g. Official Practice, Diagnostic (leave blank for none)">
                        <datalist id="libraryCategoriesList">
                            @foreach ($allLibraryCategories as $cat)
                                <option value="{{ $cat }}"></option>
                            @endforeach
                        </datalist>
                    </div>

                    <div class="library-edit-field">
                        <label for="quickEditTestType">Test type</label>
                        <select id="quickEditTestType" name="test_type" aria-describedby="quickEditTypeHint">
                            @foreach ($libraryTypeOptions as $typeKey => $typeLabel)
                                <option value="{{ $typeKey }}">{{ $typeLabel }}</option>
                            @endforeach
                        </select>
                        <p id="quickEditTypeHint" class="library-edit-hint"></p>
                    </div>

                    <div class="library-edit-checks">
                        <label class="library-edit-check">
                            <input id="quickEditIsPublic" name="is_public" type="checkbox">
                            <span>Visible in Public Test Library</span>
                        </label>
                        <label class="library-edit-check">
                            <input id="quickEditIsFeatured" name="is_featured" type="checkbox">
                            <span>Feature this test</span>
                        </label>
                    </div>

                    <div class="library-edit-actions">
                        <x-ui.button id="quickEditCancelBtn" type="button" variant="secondary">
                            Cancel
                        </x-ui.button>
                        <x-ui.button id="quickEditSaveBtn" type="submit" variant="primary">
                            Save changes
                        </x-ui.button>
                    </div>
                </form>
            </div>
        </div>

        <div id="libraryGroupsModal" class="ds-modal library-edit-modal" aria-modal="true" role="dialog" aria-labelledby="manageGroupsModalTitle">
            <div class="ds-modal__backdrop"></div>

            <div class="ds-modal__content">
                <h3 id="manageGroupsModalTitle" class="ds-modal__title">Manage Test Groups</h3>
                <p class="library-edit-hint" style="margin-bottom: 12px;">
                    Create, rename, reorder, or ungroup sections. Ungrouping never deletes tests&mdash;it moves them to Other practice tests.
                </p>
                <div id="manageGroupsErrors" class="library-edit-errors" role="alert" hidden></div>

                <form id="createGroupForm" class="library-groups-create">
                    <label for="newGroupNameInput" class="sr-only-live">New group name</label>
                    <input id="newGroupNameInput" type="text" maxlength="80" placeholder="New group name (e.g. Diagnostic Exams)">
                    <x-ui.button id="createGroupSubmitBtn" type="submit" variant="primary">
                        Add group
                    </x-ui.button>
                </form>

                <div id="manageGroupsList" class="library-groups-modal-list"></div>

                <div class="library-edit-actions" style="margin-top: 16px;">
                    <x-ui.button id="manageGroupsCloseBtn" type="button" variant="secondary">
                        Done
                    </x-ui.button>
                </div>
            </div>
        </div>
    @endif

    @push('scripts')
        @vite(['resources/js/student/practice-library.js'])
        <script>
            function triggerLoadingScreen(message = 'Preparing your test…') {
                const loadingScreen = document.getElementById('loadingScreen');
                const loadingStatusText = document.getElementById('loadingStatusText');

                if (loadingStatusText) {
                    loadingStatusText.textContent = message;
                }

                if (loadingScreen) {
                    loadingScreen.classList.remove('hidden');
                    loadingScreen.setAttribute('aria-hidden', 'false');
                }

                document.body.style.cursor = 'wait';
            }

            function hideLoadingScreen() {
                const loadingScreen = document.getElementById('loadingScreen');

                if (loadingScreen) {
                    loadingScreen.classList.add('hidden');
                    loadingScreen.setAttribute('aria-hidden', 'true');
                }

                document.body.style.cursor = '';
            }

            function navigateAfterLoaderPaint(href) {
                triggerLoadingScreen();
                requestAnimationFrame(() => {
                    requestAnimationFrame(() => {
                        window.location.href = href;
                    });
                });
            }

            function showAjaxError(message) {
                const errorContainer = document.getElementById('ajaxErrorContainer');
                const errorMessage = document.getElementById('ajaxErrorMessage');
                if (errorContainer && errorMessage) {
                    errorMessage.textContent = message;
                    errorContainer.classList.remove('hidden');
                    errorContainer.scrollIntoView({
                        behavior: 'smooth',
                        block: 'nearest'
                    });
                }
            }

            function hideAjaxError() {
                const errorContainer = document.getElementById('ajaxErrorContainer');
                if (errorContainer) {
                    errorContainer.classList.add('hidden');
                }
            }

            let lastFocusedElement = null;
            let activeKeydownListener = null;

            function showAttemptOptionsModal(testId, options) {
                const modal = document.getElementById('attemptModal');
                const backdrop = modal?.querySelector('.ds-modal__backdrop');
                const content = modal?.querySelector('.ds-modal__content');
                const btnContinue = document.getElementById('btnContinueAttempt');
                const btnFresh = document.getElementById('btnFreshAttempt');
                const btnCancel = document.getElementById('btnCancelAttempt');

                if (!modal || !backdrop || !content || !btnContinue || !btnFresh || !btnCancel) {
                    return;
                }

                hideAjaxError();
                lastFocusedElement = document.activeElement;
                const canStartFresh = options.can_start_fresh !== false;
                btnFresh.hidden = !canStartFresh;

                btnContinue.onclick = function() {
                    hideAttemptModal();
                    const redirectUrl =
                        `/engine/session/${options.latest_in_progress_current_module_ulid}?attempt=${options.latest_in_progress_ulid}`;
                    navigateAfterLoaderPaint(redirectUrl);
                };

                btnFresh.onclick = function() {
                    if (!canStartFresh) {
                        return;
                    }
                    hideAttemptModal();
                    startTestFresh(testId, options.first_module_ulid);
                };

                btnCancel.onclick = hideAttemptModal;

                // Escape key and Focus Trap
                activeKeydownListener = function(e) {
                    if (e.key === 'Escape') {
                        hideAttemptModal();
                        e.preventDefault();
                        return;
                    }
                    if (e.key === 'Tab') {
                        const focusables = [btnContinue, btnFresh, btnCancel].filter(btn => !btn.hidden);
                        const first = focusables[0];
                        const last = focusables[focusables.length - 1];
                        if (e.shiftKey) {
                            if (document.activeElement === first) {
                                last.focus();
                                e.preventDefault();
                            }
                        } else {
                            if (document.activeElement === last) {
                                first.focus();
                                e.preventDefault();
                            }
                        }
                    }
                };

                modal.classList.add('show');
                window.setTimeout(() => {
                    backdrop.classList.add('is-visible');
                    content.classList.add('is-visible');
                    btnContinue.focus();
                }, 10);

                window.addEventListener('keydown', activeKeydownListener);
            }

            function hideAttemptModal() {
                const modal = document.getElementById('attemptModal');
                const backdrop = modal?.querySelector('.ds-modal__backdrop');
                const content = modal?.querySelector('.ds-modal__content');

                if (!modal || !backdrop || !content) {
                    return;
                }

                if (activeKeydownListener) {
                    window.removeEventListener('keydown', activeKeydownListener);
                    activeKeydownListener = null;
                }

                backdrop.classList.remove('is-visible');
                content.classList.remove('is-visible');
                window.setTimeout(() => {
                    modal.classList.remove('show');
                    if (lastFocusedElement) {
                        lastFocusedElement.focus();
                        lastFocusedElement = null;
                    }
                }, 250);
            }

            async function startTestFresh(testId, firstModuleUlid) {
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

                hideAjaxError();
                triggerLoadingScreen('Creating fresh attempt...');

                try {
                    const response = await fetch(`/engine/test/start/${testId}`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify({
                            mode: 'fresh',
                            confirm_fresh: true
                        }),
                    });

                    if (!response.ok) {
                        throw new Error('Failed to start test');
                    }

                    const data = await response.json();

                    if (data.redirect_url) {
                        window.location.href = data.redirect_url;
                        return;
                    }

                    window.location.href =
                        `/engine/session/${data.first_module_ulid || firstModuleUlid}?attempt=${data.user_test_ulid}`;
                } catch (err) {
                    console.error(err);
                    hideLoadingScreen();
                    showAjaxError('Could not start a new attempt. Please try again.');
                }
            }

            function showReadyStartModal(testId, firstModuleUlid) {
                const modal = document.getElementById('readyStartModal');
                const backdrop = modal?.querySelector('.ds-modal__backdrop');
                const content = modal?.querySelector('.ds-modal__content');
                const btnConfirm = document.getElementById('btnConfirmReadyStart');
                const btnCancel = document.getElementById('btnCancelReadyStart');

                if (!modal || !backdrop || !content || !btnConfirm || !btnCancel) {
                    startTestFresh(testId, firstModuleUlid);
                    return;
                }

                hideAjaxError();

                const hideReadyModal = function() {
                    backdrop.classList.remove('is-visible');
                    content.classList.remove('is-visible');
                    window.setTimeout(() => modal.classList.remove('show'), 250);
                };

                btnConfirm.onclick = function() {
                    hideReadyModal();
                    startTestFresh(testId, firstModuleUlid);
                };

                btnCancel.onclick = hideReadyModal;

                modal.classList.add('show');
                window.setTimeout(() => {
                    backdrop.classList.add('is-visible');
                    content.classList.add('is-visible');
                    btnConfirm.focus();
                }, 10);
            }

            document.addEventListener('DOMContentLoaded', function() {
                document.addEventListener('click', async function(event) {
                    const action = event.target.closest('.test-index-card [data-test-id], .library-resume-card [data-test-id]');
                    if (!action) {
                        return;
                    }
                    const testId = action.dataset.testId;
                    if (!testId) {
                        return;
                    }

                    hideAjaxError();
                    try {
                        const response = await fetch(`/engine/test/${testId}/attempt-options`, {
                            headers: {
                                'Accept': 'application/json',
                            },
                        });

                        if (!response.ok) {
                            throw new Error('Failed to load attempt options');
                        }

                        const optionsData = await response.json();

                        if (optionsData.has_in_progress) {
                            showAttemptOptionsModal(testId, optionsData);
                            return;
                        }

                        showReadyStartModal(testId, optionsData.first_module_ulid);
                    } catch (err) {
                        console.error(err);
                        showAjaxError(
                            'An error occurred while loading attempt options. Please try again.'
                        );
                    }
                });

                const selectedTestId = new URLSearchParams(window.location.search).get('test_id');
                if (selectedTestId) {
                    document.querySelector(`.test-index-card [data-test-id="${selectedTestId}"], .library-resume-card [data-test-id="${selectedTestId}"]`)?.click();
                }
            });
        </script>
    @endpush
</x-layouts.student>
