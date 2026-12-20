<x-layouts.landing title="DFET SAT — Digital SAT Practice & Progress Tracking">
    <section class="public-hero">
        <div class="public-wrap public-hero__grid">
            <div class="public-hero__copy">
                <h1>Practice with focus.<br><span>Know what to do next.</span></h1>
                <p class="public-lede">Take Digital SAT practice in a calm, test-like workspace. See your result right away, then make a plan from the questions you missed.</p>
                <div class="public-actions">
                    <x-ui.button href="{{ route('public-trial.index') }}" class="min-h-[3.15rem] rounded-xl px-5 text-base">Try DFET SAT</x-ui.button>
                    <x-ui.button variant="secondary" href="#score-reports" class="min-h-[3.15rem] rounded-xl px-5 text-base">See a sample report</x-ui.button>
                </div>
                <p class="public-note">Start without an account &middot; Timed practice requires 900 &times; 500 screen &middot; Demo, module, or full test</p>
            </div>
            <figure class="public-device-wrap" x-data="{
                tab: 'rw',
                selected: { rw: null, math: null },
                marked: { rw: false, math: false },
                questions: {
                    rw: {
                        correct: 'A',
                        explanation: 'Choice A is correct: the highlighted sentence presents the central empirical finding that the following sentence interprets.',
                        choices: [
                            { key: 'A', text: 'It introduces the empirical finding that the rest of the text contextualizes.' },
                            { key: 'B', text: 'It questions the reliability of the municipal zoning records examined.' },
                            { key: 'C', text: 'It defines a transit metric introduced in the opening sentence.' },
                            { key: 'D', text: 'It provides an exception to the general trend observed by the researchers.' }
                        ]
                    },
                    math: {
                        correct: 'B',
                        explanation: 'Choice B is correct: 30 notebooks cost 30 × 8 = 240 dollars, leaving 240 dollars for packets (240 ÷ 12 = 20).',
                        choices: [
                            { key: 'A', text: '15 practice packets' },
                            { key: 'B', text: '20 practice packets' },
                            { key: 'C', text: '24 practice packets' },
                            { key: 'D', text: '30 practice packets' }
                        ]
                    }
                },
                pick(choice) { this.selected[this.tab] = choice; },
                toggleMark() { this.marked[this.tab] = !this.marked[this.tab]; }
            }">
                <div class="public-device" aria-label="Interactive Digital SAT sample interface">
                    <div class="public-device__bar">
                        <div class="public-device__tabs" role="tablist" aria-label="Sample section">
                            <button id="hero-tab-rw" type="button" role="tab" class="public-device__tab" aria-controls="hero-sample-panel" :aria-selected="(tab === 'rw').toString()" :tabindex="tab === 'rw' ? 0 : -1" @click="tab = 'rw'" @keydown.arrow-right.prevent="tab = 'math'; $nextTick(() => $refs.mathTab.focus())" @keydown.arrow-left.prevent="tab = 'math'; $nextTick(() => $refs.mathTab.focus())" x-ref="rwTab">Reading and Writing</button>
                            <button id="hero-tab-math" type="button" role="tab" class="public-device__tab" aria-controls="hero-sample-panel" :aria-selected="(tab === 'math').toString()" :tabindex="tab === 'math' ? 0 : -1" @click="tab = 'math'" @keydown.arrow-right.prevent="tab = 'rw'; $nextTick(() => $refs.rwTab.focus())" @keydown.arrow-left.prevent="tab = 'rw'; $nextTick(() => $refs.rwTab.focus())" x-ref="mathTab">Math</button>
                        </div>
                        <span class="public-device__timer">Module 1 <i x-text="tab === 'rw' ? '31:48' : '34:12'">31:48</i></span>
                    </div>
                    <div id="hero-sample-panel" class="public-device__body" role="tabpanel" :aria-labelledby="tab === 'rw' ? 'hero-tab-rw' : 'hero-tab-math'">
                        <div class="public-device__passage" x-show="tab === 'rw'">
                            <span class="public-tool">Highlights &amp; Notes</span>
                            <h2>Migration Patterns in Urban Transit</h2>
                            <p>Researchers compared weekday rail usage against revised municipal zoning data. <mark>Commute density shifted most sharply near mixed-use commercial corridors where residential development expanded alongside rapid transit.</mark> This finding suggests that integrating housing with transit infrastructure directly reduces single-occupancy vehicle travel in metropolitan centers.</p>
                        </div>
                        <div class="public-device__passage" x-show="tab === 'math'" x-cloak>
                            <span class="public-tool">Built-in Calculator Ready</span>
                            <h2>Word Problem &middot; Linear Equations</h2>
                            <p>Use the sample budget constraint to solve for the remaining quantity. In the full workspace, Desmos graphing and the SAT reference sheet stay one click away.</p>
                            <div class="public-device__math-note">12p + 8n = 480 &nbsp;&middot;&nbsp; n = 30</div>
                        </div>
                        <div class="public-device__question">
                            <div class="public-device__meta">
                                <span x-text="tab === 'rw' ? 'Question 14' : 'Question 8'">Question 14</span>
                                <button type="button" class="public-device__mark" :class="{ 'is-marked': marked[tab] }" :aria-pressed="marked[tab].toString()" @click="toggleMark()">
                                    <span x-text="marked[tab] ? 'Marked for Review' : 'Mark for Review'">Mark for Review</span>
                                </button>
                            </div>
                            <p x-show="tab === 'rw'">Which choice best describes the function of the highlighted sentence in the overall structure of the text?</p>
                            <p x-show="tab === 'math'" x-cloak>A tutoring center budgets 480 dollars for printed practice packets and graph notebooks. Each packet costs 12 dollars and each notebook costs 8 dollars. If the center buys 30 notebooks, how many practice packets can it buy?</p>
                            <div class="public-device__choices">
                                <template x-for="choice in questions[tab].choices" :key="tab + '-' + choice.key">
                                    <button type="button" class="public-answer" :aria-pressed="(selected[tab] === choice.key).toString()" :class="{
                                        'is-correct': selected[tab] && choice.key === questions[tab].correct,
                                        'is-incorrect': selected[tab] === choice.key && choice.key !== questions[tab].correct
                                    }" @click="pick(choice.key)"><b x-text="choice.key"></b><span x-text="choice.text"></span></button>
                                </template>
                            </div>
                            <div class="public-device__feedback" x-show="selected[tab]" x-cloak role="status" aria-live="polite">
                                <strong x-text="selected[tab] === questions[tab].correct ? 'Correct' : 'Not quite'"></strong>
                                <span x-text="questions[tab].explanation"></span>
                            </div>
                        </div>
                    </div>
                    <div class="public-device__footer">
                        <span>Question review</span>
                        <span x-text="tab === 'rw' ? 'Highlights & Notes' : 'Reference & Calculator'">Highlights &amp; Notes</span>
                        <a href="{{ route('public-trial.index') }}" class="public-device__demo-link">Try 12 more in the live demo &rarr;</a>
                    </div>
                </div>
                <figcaption>Interactive sample. Shown for illustration.</figcaption>
            </figure>
        </div>
    </section>

    <section id="students" class="public-section public-section--white">
        <div class="public-wrap public-split">
            <div>
                <h2>Make practice feel clear from the first question.</h2>
                <p class="public-copy">Move through passages and questions, flag items to revisit, and use the tools available in each section. Your answers and timing stay together through the test.</p>
                <a href="{{ route('public-trial.index') }}" class="public-text-link">Explore the test experience <span aria-hidden="true">→</span></a>
            </div>
            <div class="public-tool-col">
                <div class="public-marking-card" aria-label="Preview of question marking and navigator tools">
                    <div class="public-marking-card__header">
                        <div class="public-marking-card__status">
                            <span class="public-marking-ribbon" aria-hidden="true">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="#F6B93B" stroke="#10234A" stroke-width="2"><path d="M19 21l-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/></svg>
                            </span>
                            <strong>Question 14</strong>
                            <span class="public-marking-badge">Marked for Review</span>
                        </div>
                        <div class="public-marking-btn" aria-hidden="true">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="#F6B93B" stroke="currentColor" stroke-width="2"><path d="M19 21l-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/></svg>
                            <span>Mark for Review</span>
                        </div>
                    </div>
                    <div class="public-marking-card__body">
                        <p class="public-marking-sub">Question Navigator &middot; Section 1</p>
                        <div class="public-marking-grid" aria-hidden="true">
                            <span class="is-answered">11</span>
                            <span class="is-answered">12</span>
                            <span class="is-answered">13</span>
                            <span class="is-current is-flagged">14<i>★</i></span>
                            <span class="is-unanswered">15</span>
                            <span class="is-answered">16</span>
                        </div>
                    </div>
                </div>
                <div class="public-tool-list" aria-label="Practice tools">
                    <div><p><strong>Stay oriented</strong><span>See your section, module, timer, and question position.</span></p></div>
                    <div><p><strong>Work your way</strong><span>Mark questions, navigate back, and review before you submit.</span></p></div>
                    <div><p><strong>Use section tools</strong><span>Annotate Reading and Writing passages and open the calculator in Math.</span></p></div>
                </div>
            </div>
        </div>
    </section>

    <section id="score-reports" class="public-section public-section--canvas">
        <div class="public-wrap public-report-grid">
            <div>
                <h2>A score is a starting point. The next step matters more.</h2>
                <p class="public-copy">Get a quick view of your practice performance, then open the full answer review and skill analysis with an account. Parents and tutors can use the report to talk through what to practice next.</p>
                <p class="public-note">Any scores shown in this sample are illustrative, not a student result.</p>
                <a href="{{ route('public-trial.index') }}" class="public-text-link">Try a test and see your result <span aria-hidden="true">→</span></a>
            </div>
            <figure class="public-report">
                <figcaption><span>Sample report</span><span>Illustrative data</span></figcaption>
                <div class="public-report__score"><span>Estimated total score</span><strong>1280</strong><small>Practice estimate &middot; 400&ndash;1600 scale &middot; Not official</small></div>
                <div class="public-report__subjects"><div><span>Reading and Writing</span><strong>610</strong></div><div><span>Math</span><strong>670</strong></div></div>
                <div class="public-report__sample-question">
                    <div class="public-report__sample-head">
                        <span class="public-report__sample-tag">Missed question review</span>
                        <span class="public-report__sample-domain">Craft and Structure</span>
                    </div>
                    <p class="public-report__sample-prompt">Which choice best describes the function of the highlighted sentence in the overall structure of the text?</p>
                    <div class="public-report__sample-answers">
                        <div class="answer-chip is-student">Your answer: <strong>C</strong> (Defines a transit metric)</div>
                        <div class="answer-chip is-correct">Correct answer: <strong>A</strong> (Introduces the empirical finding)</div>
                    </div>
                    <p class="public-report__sample-expl">The sentence reports the primary empirical observation regarding commute shifts; subsequent sentences discuss its implications.</p>
                </div>
                <div class="public-report__skills">
                    <span class="public-report__skills-title">Skill mastery snapshot</span>
                    <div class="public-skill-bar">
                        <div class="public-skill-bar__meta"><span>Craft and Structure</span><strong>6 / 8 (75%)</strong></div>
                        <div class="public-skill-bar__track"><div class="public-skill-bar__fill" style="width: 75%;"></div></div>
                    </div>
                    <div class="public-skill-bar">
                        <div class="public-skill-bar__meta"><span>Standard English Conventions</span><strong>8 / 10 (80%)</strong></div>
                        <div class="public-skill-bar__track"><div class="public-skill-bar__fill" style="width: 80%;"></div></div>
                    </div>
                    <div class="public-skill-bar">
                        <div class="public-skill-bar__meta"><span>Advanced Math</span><strong>9 / 12 (75%)</strong></div>
                        <div class="public-skill-bar__track"><div class="public-skill-bar__fill" style="width: 75%;"></div></div>
                    </div>
                </div>
                <div class="public-report__locked"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/></svg><p><strong>See what to work on next with an account</strong><span>Unlock all 98 question reviews, complete explanations, and mistake classification.</span></p></div>
            </figure>
        </div>
    </section>

    <section id="tutors" class="public-section public-section--navy">
        <div class="public-wrap public-tutor-grid">
            <div>
                <h2>Bring practice and student progress into one place.</h2>
            </div>
            <div>
                <p class="public-copy">Assign practice, follow student results, and review performance with tools built for tutoring. Teacher access is approved before classroom features become available.</p>
                <x-ui.button href="{{ route('signup', ['role' => 'teacher']) }}" class="mt-6 rounded-xl px-5">Apply for teacher access</x-ui.button>
            </div>
        </div>
    </section>

    <section id="faq" class="public-section public-section--white">
        <div class="public-wrap public-faq">
            <div><h2>Good to know.</h2></div>
            <div class="public-faq__items">
                <details><summary>Can I try DFET SAT without creating an account?</summary><p>Yes. Explore the interface demo, complete one module, or take a full adaptive practice test. You can see a partial result as soon as you finish.</p></details>
                <details><summary>What does an account add?</summary><p>An account saves your result and opens full answer review, skill analysis, and mistake patterns.</p></details>
                <details><summary>Is the estimated score official?</summary><p>No. DFET SAT practice estimates are for practice guidance and are not official College Board scores.</p></details>
                <details><summary>What device do I need for a practice test?</summary><p>The test engine workspace requires a laptop, desktop, or landscape tablet with a screen at least 900 by 500 pixels. Landing pages and score guides are mobile-friendly.</p></details>
                <details><summary>How do tutors get access?</summary><p>Apply as a teacher. An administrator reviews teacher accounts before classroom tools are available.</p></details>
            </div>
        </div>
    </section>

    <section class="public-final-cta"><div class="public-wrap"><h2>See how practice feels before you decide.</h2><p>Start with the interface demo or choose a complete practice experience.</p><x-ui.button href="{{ route('public-trial.index') }}" class="mt-6 rounded-xl px-5">Try DFET SAT</x-ui.button></div></section>
</x-layouts.landing>
