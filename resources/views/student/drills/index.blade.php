<x-layouts.student :user="$user" title="Practice Drills" header-type="none" ui="product" body-class="antialiased">
    @push('styles')
        @vite(['resources/css/student/practice.css'])
    @endpush

    <div class="app-shell app-shell--no-list">
        <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser($user)" :avatar-label="$user->initials"
            :items="\App\Support\NavRail::forUser($user, 'drills')" />

        <main class="shell-content">
            <x-ui.flash />

            <div class="drill-shell">
                <header class="drill-header">
                    <div>
                        <h1>Practice Drills</h1>
                        <p>Build a focused, untimed set from your unlocked practice bank or past mistakes. Custom drills stay separate from your full-test score trend.</p>
                    </div>
                    <div class="drill-header__actions">
                        <x-ui.button :href="route('student.error-log')" variant="secondary" size="sm">Open Error Log</x-ui.button>
                        <x-ui.button :href="route('home.practice')" variant="secondary" size="sm">Open Test Library</x-ui.button>
                    </div>
                </header>

                <section class="drill-card" aria-labelledby="drill-builder-title">
                    <div class="drill-card__head">
                        <h2 id="drill-builder-title">Build a custom drill</h2>
                        <span class="drill-count-pill" data-matching-badge aria-live="polite">Matching questions: —</span>
                    </div>

                    <form method="POST" action="{{ route('student.drills.store') }}" class="drill-form" data-drill-builder>
                        @csrf

                        <fieldset class="drill-source-fieldset">
                            <legend>Question source</legend>
                            <div class="drill-segmented">
                                <label class="drill-seg-option">
                                    <input type="radio" name="source" value="all" @checked($prefill['source'] === 'all')>
                                    <span>Available practice bank</span>
                                </label>
                                <label class="drill-seg-option">
                                    <input type="radio" name="source" value="missed" @checked($prefill['source'] === 'missed')>
                                    <span>My missed questions (unresolved)</span>
                                </label>
                            </div>
                        </fieldset>

                        <div class="drill-filter-grid">
                            <label>
                                <span>Section</span>
                                <select name="section">
                                    <option value="">All sections</option>
                                    <option value="reading_writing" @selected($prefill['section'] === 'reading_writing')>Reading &amp; Writing</option>
                                    <option value="math" @selected($prefill['section'] === 'math')>Math</option>
                                </select>
                            </label>

                            <label>
                                <span>Skill domain</span>
                                <select name="domain">
                                    <option value="">All domains</option>
                                    @foreach($availableDomains as $key => $label)
                                        <option value="{{ $key }}" @selected($prefill['domain'] === $key)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>

                            <label>
                                <span>Difficulty</span>
                                <select name="difficulty">
                                    <option value="">Any difficulty</option>
                                    <option value="easy" @selected($prefill['difficulty'] === 'easy')>Easy</option>
                                    <option value="medium" @selected($prefill['difficulty'] === 'medium')>Medium</option>
                                    <option value="hard" @selected($prefill['difficulty'] === 'hard')>Hard</option>
                                </select>
                            </label>

                            <label>
                                <span>Questions</span>
                                <select name="count">
                                    @foreach([5, 10, 15, 20] as $size)
                                        <option value="{{ $size }}" @selected($prefill['count'] === $size)>{{ $size }} questions</option>
                                    @endforeach
                                </select>
                            </label>
                        </div>

                        @error('count')
                            <p class="drill-error" role="alert">{{ $message }}</p>
                        @enderror

                        <p class="drill-empty-hint" data-empty-pool-hint hidden>
                            No questions match these filters right now. Try switching back to All sections or <a href="{{ route('home.practice') }}">explore Test Library</a>.
                        </p>
                        @if(! empty($hasClearedMistakes))
                            <p class="drill-empty-hint" data-inbox-zero-hint hidden>
                                All logged mistakes are cleared. Switch to Available practice bank or review your <a href="{{ route('student.error-log', ['status' => 'cleared']) }}">cleared Error Log</a>.
                            </p>
                        @endif

                        <div class="drill-form__foot">
                            <x-ui.button type="submit" data-start-drill>Start drill</x-ui.button>
                        </div>
                    </form>
                </section>

                <section class="drill-history" aria-labelledby="drill-history-title">
                    <div class="drill-card__head">
                        <h2 id="drill-history-title">Recent drills</h2>
                    </div>

                    @if($recentDrills->isNotEmpty())
                        <ul class="drill-history-list">
                            @foreach($recentDrills as $drill)
                                <li class="drill-history-item">
                                    <div class="drill-history-item__meta">
                                        <div class="drill-history-item__badges">
                                            <x-ui.status-badge :status="$drill->status === 'completed' ? 'success' : 'brand'">
                                                {{ $drill->status === 'completed' ? 'Completed' : 'In progress' }}
                                            </x-ui.status-badge>
                                            <span class="drill-pill">{{ $drill->source === 'missed' ? 'Missed questions' : 'Practice bank' }}</span>
                                        </div>
                                        <h3>{{ $drill->summaryLabel() }}</h3>
                                        <p>
                                            {{ $drill->answeredCount() }} of {{ $drill->total_questions }} answered
                                            &middot; {{ $drill->correct_count }} correct
                                            @if($drill->accuracyPercent() !== null && $drill->answeredCount() > 0)
                                                ({{ $drill->accuracyPercent() }}%)
                                            @endif
                                            &middot; {{ $drill->created_at?->diffForHumans() }}
                                        </p>
                                    </div>
                                    <div class="drill-history-item__actions">
                                        <x-ui.button :href="route('student.drills.show', $drill)" variant="secondary" size="sm">
                                            {{ $drill->status === 'completed' ? 'Review' : 'Resume' }}
                                        </x-ui.button>
                                        <form method="POST" action="{{ route('student.drills.destroy', $drill) }}">
                                            @csrf
                                            @method('DELETE')
                                            <x-ui.button type="submit" variant="secondary" size="sm">Delete</x-ui.button>
                                        </form>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <div class="drill-empty">
                            <h3>No custom drills yet</h3>
                            <p>Pick a topic above or jump here from your Error Log to practice a targeted set.</p>
                        </div>
                    @endif
                </section>
            </div>
        </main>
    </div>

    @push('scripts')
        <script>
            (() => {
                const form = document.querySelector('[data-drill-builder]');
                if (!form) return;

                const pool = @js($poolSummary);
                const badge = document.querySelector('[data-matching-badge]');
                const emptyHint = form.querySelector('[data-empty-pool-hint]');
                const inboxZeroHint = form.querySelector('[data-inbox-zero-hint]');
                const submitBtn = form.querySelector('[data-start-drill]');

                function updateCount() {
                    const source = form.querySelector('input[name="source"]:checked')?.value || 'all';
                    const section = form.querySelector('select[name="section"]')?.value || '';
                    const domain = form.querySelector('select[name="domain"]')?.value || '';
                    const difficulty = form.querySelector('select[name="difficulty"]')?.value || '';

                    const buckets = Array.isArray(pool[source]) ? pool[source] : [];
                    const unfilteredTotal = buckets.reduce((sum, item) => sum + Number(item.count || 0), 0);
                    const total = buckets.reduce((sum, item) => {
                        if (section && item.section !== section) return sum;
                        if (domain && item.domain !== domain) return sum;
                        if (difficulty && item.difficulty !== difficulty) return sum;
                        return sum + Number(item.count || 0);
                    }, 0);
                    const isInboxZero = source === 'missed' && unfilteredTotal === 0 && inboxZeroHint !== null;

                    if (badge) {
                        badge.textContent = `Matching questions: ${total}`;
                    }
                    if (inboxZeroHint) {
                        inboxZeroHint.hidden = !isInboxZero;
                    }
                    if (emptyHint) {
                        emptyHint.hidden = total > 0 || isInboxZero;
                    }
                    if (submitBtn) {
                        submitBtn.disabled = total === 0;
                    }
                }

                form.addEventListener('change', updateCount);
                updateCount();
            })();
        </script>
    @endpush
</x-layouts.student>
