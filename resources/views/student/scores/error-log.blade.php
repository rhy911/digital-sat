@php
    $hasFilters = $filters['section'] !== '' || $filters['domain'] !== '' || $filters['error_type'] !== '' || $filters['q'] !== '';
@endphp
<x-layouts.student :user="$user" title="Error Log" header-type="none" ui="product" body-class="antialiased">
    @push('styles')
        @vite(['resources/css/student/scores.css'])
    @endpush

    <div class="app-shell app-shell--no-list">
        <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser($user)" :avatar-label="$user->initials"
            :items="\App\Support\NavRail::forUser($user, 'error-log')" />

        <main class="shell-content">
            <x-ui.flash />

            <div class="error-log-shell">
                <header class="error-log-header">
                    <div>
                        <h1>Error Log</h1>
                        <p>Track missed and omitted questions across all completed practice tests, tag why they happened, and save personal takeaways.</p>
                    </div>
                    <div class="error-log-header__actions">
                        <x-ui.button :href="route('student.drills.index', array_filter(['source' => 'missed', 'section' => $filters['section'], 'domain' => $filters['domain']]))" variant="secondary" size="sm">Practice missed questions</x-ui.button>
                        <x-ui.button :href="route('home.practice')" variant="secondary" size="sm">Open Test Library</x-ui.button>
                    </div>
                </header>

                <section class="error-log-summary" aria-label="Error log summary">
                    <div class="error-log-stat">
                        <span>Logged mistakes</span>
                        <strong>{{ number_format($summary['total']) }}</strong>
                    </div>
                    <div class="error-log-stat">
                        <span>Classified</span>
                        <strong>{{ number_format($summary['classified']) }} / {{ number_format($summary['total']) }}</strong>
                    </div>
                    <div class="error-log-stat">
                        <span>Most common cause</span>
                        <strong>{{ $summary['topCause'] ?? 'Not tagged yet' }}</strong>
                    </div>
                </section>

                <form method="GET" action="{{ route('student.error-log') }}" class="error-log-filters" role="search" aria-label="Filter missed questions">
                    <label>
                        <span>Section</span>
                        <select name="section">
                            <option value="">All sections</option>
                            <option value="reading_writing" @selected($filters['section'] === 'reading_writing')>Reading &amp; Writing</option>
                            <option value="math" @selected($filters['section'] === 'math')>Math</option>
                        </select>
                    </label>
                    <label>
                        <span>Domain</span>
                        <select name="domain">
                            <option value="">All domains</option>
                            @foreach($availableDomains as $key => $label)
                                <option value="{{ $key }}" @selected($filters['domain'] === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>
                        <span>Cause</span>
                        <select name="error_type">
                            <option value="">All causes</option>
                            <option value="unclassified" @selected($filters['error_type'] === 'unclassified')>Unclassified</option>
                            @foreach($errorLabels as $key => $label)
                                <option value="{{ $key }}" @selected($filters['error_type'] === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="error-log-search">
                        <span>Search</span>
                        <input type="search" name="q" value="{{ $filters['q'] }}" maxlength="100" placeholder="Test title, skill domain, or personal note">
                    </label>
                    <div class="error-log-filter-actions">
                        <x-ui.button type="submit" size="sm">Apply</x-ui.button>
                        @if($hasFilters)
                            <a href="{{ route('student.error-log') }}" class="error-log-clear">Reset</a>
                        @endif
                    </div>
                </form>

                @if($entries->isNotEmpty())
                    <ul class="error-log-list">
                        @foreach($entries as $entry)
                            <li class="error-log-card" data-error-log-card>
                                <div class="error-log-card__head">
                                    <div class="error-log-card__meta">
                                        <div class="error-log-card__badges">
                                            <span class="error-log-pill error-log-pill--section">{{ $entry['sectionLabel'] }}</span>
                                            <span class="error-log-pill">{{ $entry['domainLabel'] }}</span>
                                            <span class="error-log-pill">{{ $entry['difficulty'] }}</span>
                                        </div>
                                        <h2>
                                            {{ $entry['testTitle'] }}
                                            <span>&middot; @if($entry['moduleNumber'])Module {{ $entry['moduleNumber'] }} &middot; @endif Question {{ $entry['questionNumber'] }}</span>
                                        </h2>
                                    </div>
                                    <div class="error-log-card__answers">
                                        <span class="error-log-answer error-log-answer--yours">Your answer: <strong>{{ $entry['yourAnswer'] }}</strong></span>
                                        <span class="error-log-answer error-log-answer--correct">Correct: <strong>{{ $entry['correctAnswer'] }}</strong></span>
                                    </div>
                                </div>

                                @if($hasReviews)
                                    <div class="error-log-card__edit" data-review-url="{{ $entry['reviewUrl'] }}">
                                        <label>
                                            <span>Why was this missed?</span>
                                            <select data-error-type>
                                                <option value="">Not classified</option>
                                                @foreach($errorLabels as $key => $label)
                                                    <option value="{{ $key }}" @selected($entry['studentErrorType'] === $key)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <label class="error-log-note-field">
                                            <span>Personal study note</span>
                                            <textarea data-student-note rows="2" maxlength="1000" placeholder="Add a short takeaway so you recognize this trap next time...">{{ $entry['studentNote'] }}</textarea>
                                        </label>
                                        <div class="error-log-card__save">
                                            <x-ui.button type="button" variant="secondary" size="sm" data-save-review>Save</x-ui.button>
                                            <span class="error-log-status" data-review-status role="status" aria-live="polite"></span>
                                            @if($entry['teacherOverride'])
                                                <span class="error-log-override">Teacher override: {{ $entry['teacherOverride'] }}</span>
                                            @endif
                                        </div>
                                    </div>
                                @endif

                                <div class="error-log-card__actions">
                                    <a href="{{ $entry['reportUrl'] }}">Open score report</a>
                                    <a href="{{ $entry['forumDiscussUrl'] }}">Discuss in Forum</a>
                                </div>
                            </li>
                        @endforeach
                    </ul>

                    <div class="error-log-pagination">{{ $entries->links() }}</div>
                @else
                    <div class="error-log-empty">
                        @if($hasFilters)
                            <h2>No matching mistakes</h2>
                            <p>Try widening your section, domain, or cause filter.</p>
                            <x-ui.button :href="route('student.error-log')" variant="secondary" size="sm">Reset filters</x-ui.button>
                        @else
                            <h2>No missed questions logged yet</h2>
                            <p>Complete a practice test and any missed or omitted questions will appear here for structured review.</p>
                            <x-ui.button :href="route('home.practice')" size="sm">Browse Test Library</x-ui.button>
                        @endif
                    </div>
                @endif
            </div>
        </main>
    </div>

    @push('scripts')
        <script>
            document.addEventListener('click', async (event) => {
                const saveBtn = event.target.closest('[data-save-review]');
                if (!saveBtn) return;

                const row = saveBtn.closest('[data-review-url]');
                const selectEl = row?.querySelector('[data-error-type]');
                const noteEl = row?.querySelector('[data-student-note]');
                const statusEl = row?.querySelector('[data-review-status]');
                if (!row || !row.dataset.reviewUrl) return;

                saveBtn.disabled = true;
                if (statusEl) {
                    statusEl.textContent = 'Saving…';
                    statusEl.dataset.state = '';
                }

                try {
                    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                    const response = await fetch(row.dataset.reviewUrl, {
                        method: 'PATCH',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
                        },
                        body: JSON.stringify({
                            error_type: selectEl ? (selectEl.value || null) : null,
                            student_note: noteEl ? noteEl.value : null,
                        }),
                    });

                    const payload = await response.json().catch(() => ({}));
                    if (!response.ok) {
                        throw new Error(payload.message || 'Could not save review.');
                    }

                    if (noteEl && typeof payload.student_note === 'string') {
                        noteEl.value = payload.student_note;
                    }
                    if (statusEl) {
                        statusEl.textContent = 'Saved.';
                        statusEl.dataset.state = 'saved';
                    }
                } catch (err) {
                    if (statusEl) {
                        statusEl.textContent = err.message || 'Could not save review.';
                        statusEl.dataset.state = 'error';
                    }
                } finally {
                    saveBtn.disabled = false;
                }
            });
        </script>
    @endpush
</x-layouts.student>
