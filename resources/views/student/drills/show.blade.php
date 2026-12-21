<x-layouts.student :user="$user" title="Drill Session" header-type="none" ui="product" body-class="antialiased">
    @push('styles')
        @vite(['resources/css/student/practice.css', 'resources/js/question-renderer.js'])
    @endpush

    <div class="app-shell app-shell--no-list">
        <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser($user)" :avatar-label="$user->initials"
            :items="\App\Support\NavRail::forUser($user, 'drills')" />

        <main class="shell-content">
            <x-ui.flash />

            <div class="drill-session" data-drill-session>
                <header class="drill-session__bar">
                    <div>
                        <a href="{{ route('student.drills.index') }}" class="drill-back-link">&larr; Back to Practice Drills</a>
                        <h1>{{ $drill->summaryLabel() }}</h1>
                    </div>
                    <div class="drill-session__status">
                        <span class="drill-score-chip" data-drill-score>
                            {{ $drill->correct_count }} / {{ $drill->total_questions }} correct
                        </span>
                        @if($drill->status !== 'completed')
                            <form method="POST" action="{{ route('student.drills.complete', $drill) }}">
                                @csrf
                                <x-ui.button type="submit" variant="secondary" size="sm">Finish drill</x-ui.button>
                            </form>
                        @endif
                    </div>
                </header>

                @if($drill->status === 'completed')
                    <section class="drill-summary-banner" aria-label="Drill summary">
                        <div>
                            <strong>Drill complete: {{ $drill->correct_count }} of {{ $drill->total_questions }} correct ({{ $drill->accuracyPercent() ?? 0 }}%)</strong>
                            <p>Review each question below, or start a fresh targeted drill.</p>
                        </div>
                        <x-ui.button :href="route('student.drills.index')" size="sm">Build another drill</x-ui.button>
                    </section>
                @endif

                <nav class="drill-jumper" aria-label="Drill questions" data-drill-jumper></nav>

                <article class="drill-stage" data-drill-stage>
                    <div class="drill-stage__meta">
                        <span class="drill-pill drill-pill--section" data-q-section></span>
                        <span class="drill-pill" data-q-domain></span>
                        <span class="drill-pill" data-q-difficulty></span>
                        <span class="drill-stage__progress" data-q-progress></span>
                    </div>

                    <div class="drill-stage__split" data-q-split>
                        <section class="drill-passage math-content" data-q-passage-wrap hidden aria-label="Reading passage">
                            <h2>Passage</h2>
                            <div data-q-passage></div>
                        </section>

                        <section class="drill-question">
                            <div class="drill-stem math-content" data-q-stem></div>

                            <div class="drill-choices math-content" data-q-choices hidden></div>

                            <div class="drill-spr" data-q-spr hidden>
                                <label for="drillSprInput">Your answer</label>
                                <input id="drillSprInput" type="text" maxlength="100" autocomplete="off" placeholder="Enter integer, fraction, or decimal">
                            </div>

                            <p class="drill-error" data-q-error hidden role="alert"></p>

                            <div class="drill-feedback" data-q-feedback hidden>
                                <div class="drill-feedback__banner" data-q-feedback-banner></div>
                                <div class="drill-feedback__expl math-content" data-q-explanation hidden></div>
                                <div class="drill-feedback__rationales math-content" data-q-rationales hidden></div>
                                <div class="drill-feedback__links">
                                    <a data-q-forum-link class="drill-forum-link">Discuss in Forum</a>
                                </div>
                            </div>
                        </section>
                    </div>

                    <x-student.report-issue-panel id-prefix="drillReport" />

                    <footer class="drill-stage__foot">
                        <div class="drill-stage__nav">
                            <x-ui.button type="button" variant="secondary" size="sm" data-prev-btn>&larr; Previous</x-ui.button>
                            <x-ui.button type="button" variant="secondary" size="sm" data-next-btn>Next &rarr;</x-ui.button>
                            <x-ui.button type="button" variant="secondary" size="sm" data-drill-report-btn aria-expanded="false" aria-controls="drillReportPanel">Report issue</x-ui.button>
                        </div>
                        @if($drill->status !== 'completed')
                            <x-ui.button type="button" data-check-btn>Check answer</x-ui.button>
                        @endif
                    </footer>
                </article>
            </div>
        </main>
    </div>

    @push('scripts')
        <script>
            (() => {
                const root = document.querySelector('[data-drill-session]');
                if (!root) return;

                const questions = @js($questions);
                const drillId = @js((int) $drill->id);
                const isCompleted = @js($drill->status === 'completed');
                const answerUrl = @js(route('student.drills.answer', $drill));
                const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

                if (!Array.isArray(questions) || questions.length === 0) return;

                let currentIdx = Math.max(0, questions.findIndex((q) => !q.result));

                const jumperEl = root.querySelector('[data-drill-jumper]');
                const scoreEl = root.querySelector('[data-drill-score]');
                const sectionEl = root.querySelector('[data-q-section]');
                const domainEl = root.querySelector('[data-q-domain]');
                const difficultyEl = root.querySelector('[data-q-difficulty]');
                const progressEl = root.querySelector('[data-q-progress]');
                const splitEl = root.querySelector('[data-q-split]');
                const passageWrap = root.querySelector('[data-q-passage-wrap]');
                const passageEl = root.querySelector('[data-q-passage]');
                const stemEl = root.querySelector('[data-q-stem]');
                const choicesEl = root.querySelector('[data-q-choices]');
                const sprWrap = root.querySelector('[data-q-spr]');
                const sprInput = root.querySelector('#drillSprInput');
                const errorEl = root.querySelector('[data-q-error]');
                const feedbackWrap = root.querySelector('[data-q-feedback]');
                const feedbackBanner = root.querySelector('[data-q-feedback-banner]');
                const explanationEl = root.querySelector('[data-q-explanation]');
                const rationalesEl = root.querySelector('[data-q-rationales]');
                const forumLink = root.querySelector('[data-q-forum-link]');
                const prevBtn = root.querySelector('[data-prev-btn]');
                const nextBtn = root.querySelector('[data-next-btn]');
                const checkBtn = root.querySelector('[data-check-btn]');
                let drillReport = { reset() {} };
                const initDrillReport = () => {
                    if (typeof window.bindQuestionReportPanel === 'function') {
                        drillReport = window.bindQuestionReportPanel('drillReport', root.querySelector('[data-drill-report-btn]'), () => {
                            const q = questions[currentIdx];
                            return q ? { question_id: q.id, practice_drill_id: drillId } : null;
                        });
                    }
                };
                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', initDrillReport, { once: true });
                } else {
                    initDrillReport();
                }

                let selectedDraft = '';

                function renderJumper() {
                    if (!jumperEl) return;
                    jumperEl.replaceChildren(...questions.map((q, idx) => {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'drill-jumper__btn';
                        const state = q.result
                            ? (q.result.is_correct ? 'correct' : 'incorrect')
                            : 'unanswered';
                        const mark = state === 'correct' ? ' ✓' : (state === 'incorrect' ? ' ×' : '');
                        btn.textContent = `${q.number}${mark}`;
                        btn.setAttribute('aria-label', `Question ${q.number}, ${state}`);
                        if (idx === currentIdx) btn.setAttribute('aria-current', 'step');
                        btn.dataset.state = state;
                        btn.addEventListener('click', () => {
                            currentIdx = idx;
                            renderQuestion();
                        });
                        return btn;
                    }));
                }

                function renderFeedback(q) {
                    if (!q.result) {
                        feedbackWrap.hidden = true;
                        return;
                    }

                    feedbackWrap.hidden = false;
                    feedbackBanner.dataset.correct = q.result.is_correct ? 'true' : 'false';
                    feedbackBanner.textContent = q.result.is_correct
                        ? `Correct (${q.result.correct_answer})`
                        : (q.result.selected_answer
                            ? `Incorrect · Your answer: ${q.result.selected_answer} · Correct answer: ${q.result.correct_answer}`
                            : `Unanswered · Correct answer: ${q.result.correct_answer}`);

                    if (q.result.explanation_html) {
                        explanationEl.innerHTML = `<h3>Explanation</h3>${q.result.explanation_html}`;
                        explanationEl.hidden = false;
                    } else {
                        explanationEl.innerHTML = '';
                        explanationEl.hidden = true;
                    }

                    const rationaleMap = q.result.choice_rationales ?? {};
                    const isMcqWithChoices = q.question_type === 'multiple_choice' && Array.isArray(q.choices) && q.choices.length > 0;
                    const rationaleEntries = isMcqWithChoices
                        ? q.choices.map((c) => [c.label, rationaleMap[c.label] || ''])
                        : Object.entries(rationaleMap);

                    if (rationaleEntries.length > 0) {
                        const heading = document.createElement('h3');
                        heading.textContent = 'Choice Rationales';
                        rationalesEl.replaceChildren(heading, ...rationaleEntries.map(([label, html]) => {
                            const row = document.createElement('div');
                            row.className = 'drill-rationale-item';
                            const badge = document.createElement('strong');
                            badge.textContent = label;
                            const body = document.createElement('div');
                            if (html) {
                                body.innerHTML = html;
                            } else {
                                const empty = document.createElement('p');
                                empty.style.margin = '0';
                                empty.style.fontStyle = 'italic';
                                empty.style.color = 'var(--ds-text-tertiary, #64748b)';
                                empty.textContent = q.result.correct_answer === label && q.result.explanation_html
                                    ? 'Correct answer — see the explanation above.'
                                    : `No rationale has been added for choice ${label} yet.`;
                                body.appendChild(empty);
                            }
                            row.append(badge, body);
                            return row;
                        }));
                        rationalesEl.hidden = false;
                    } else {
                        rationalesEl.replaceChildren();
                        rationalesEl.hidden = true;
                    }

                    if (forumLink) {
                        forumLink.href = q.forum_discuss_url;
                    }
                }

                function renderQuestion() {
                    const q = questions[currentIdx];
                    if (!q) return;

                    renderJumper();
                    drillReport.reset();
                    errorEl.hidden = true;
                    selectedDraft = q.saved_answer || '';

                    sectionEl.textContent = q.section_label;
                    domainEl.textContent = q.domain_label;
                    difficultyEl.textContent = q.difficulty;
                    progressEl.textContent = `Question ${currentIdx + 1} of ${questions.length}`;

                    const hasPassage = Boolean(q.passage_html);
                    splitEl.classList.toggle('drill-stage__split--two', hasPassage);
                    passageWrap.hidden = !hasPassage;
                    passageEl.innerHTML = q.passage_html || '';

                    stemEl.innerHTML = q.stem_html || '';

                    const locked = Boolean(q.result) || isCompleted;

                    if (q.question_type === 'multiple_choice') {
                        sprWrap.hidden = true;
                        choicesEl.hidden = false;
                        choicesEl.replaceChildren(...q.choices.map((choice) => {
                            const label = document.createElement('label');
                            label.className = 'drill-choice';

                            const input = document.createElement('input');
                            input.type = 'radio';
                            input.name = `drill-q-${q.id}`;
                            input.value = choice.label;
                            input.checked = selectedDraft === choice.label;
                            input.disabled = locked;
                            input.addEventListener('change', () => {
                                selectedDraft = input.value;
                            });

                            const letter = document.createElement('span');
                            letter.className = 'drill-choice__letter';
                            letter.textContent = choice.label;

                            const body = document.createElement('span');
                            body.className = 'drill-choice__body';
                            body.innerHTML = choice.content_html;

                            label.append(input, letter, body);
                            return label;
                        }));
                    } else {
                        choicesEl.hidden = true;
                        choicesEl.replaceChildren();
                        sprWrap.hidden = false;
                        sprInput.value = selectedDraft;
                        sprInput.disabled = locked;
                    }

                    if (checkBtn) {
                        checkBtn.hidden = locked;
                        checkBtn.disabled = locked;
                    }
                    if (prevBtn) prevBtn.disabled = currentIdx === 0;
                    if (nextBtn) nextBtn.disabled = currentIdx >= questions.length - 1;

                    renderFeedback(q);

                    if (typeof window.smartRenderMath === 'function') {
                        window.smartRenderMath(root);
                    }
                }

                sprInput?.addEventListener('input', () => {
                    selectedDraft = sprInput.value;
                });

                prevBtn?.addEventListener('click', () => {
                    if (currentIdx > 0) {
                        currentIdx -= 1;
                        renderQuestion();
                    }
                });

                nextBtn?.addEventListener('click', () => {
                    if (currentIdx < questions.length - 1) {
                        currentIdx += 1;
                        renderQuestion();
                    }
                });

                checkBtn?.addEventListener('click', async () => {
                    const q = questions[currentIdx];
                    if (!q || q.result || isCompleted) return;

                    const answer = (q.question_type === 'multiple_choice'
                        ? selectedDraft
                        : (sprInput?.value ?? '')).trim();
                    if (!answer) {
                        errorEl.textContent = 'Select or enter an answer first.';
                        errorEl.hidden = false;
                        return;
                    }

                    errorEl.hidden = true;
                    checkBtn.disabled = true;

                    try {
                        const response = await fetch(answerUrl, {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'Content-Type': 'application/json',
                                ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
                            },
                            body: JSON.stringify({ question_id: q.id, answer }),
                        });
                        const payload = await response.json().catch(() => ({}));
                        if (!response.ok) {
                            throw new Error(payload.message || 'Could not check answer.');
                        }

                        q.saved_answer = payload.selected_answer;
                        q.result = payload;
                        if (scoreEl) {
                            scoreEl.textContent = `${payload.correct_count} / ${payload.total_questions} correct`;
                        }
                        renderQuestion();
                    } catch (err) {
                        errorEl.textContent = err.message || 'Could not check answer.';
                        errorEl.hidden = false;
                        checkBtn.disabled = false;
                    }
                });

                renderQuestion();
            })();
        </script>
    @endpush
</x-layouts.student>
