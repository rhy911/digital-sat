@php
    $rwScore = $latestCompleted?->score_reading_writing;
    $mathScore = $latestCompleted?->score_math;
    $targetStudent = $student ?? $user;
    $targetScore = $targetStudent?->target_score !== null ? (int) $targetStudent->target_score : null;
    $targetExamDate = $targetStudent?->target_exam_date;
    $isStudentView = !isset($student);
    $goalProgressPct = ($targetScore && $latestScore) ? min(100, (int) round(($latestScore / $targetScore) * 100)) : null;
    $countdown = \App\Support\SatExamSchedule::countdownSummary($targetExamDate, $targetScore, $latestScore !== null ? (int) $latestScore : null);
    $upcomingSatAll = $isStudentView ? \App\Support\SatExamSchedule::upcomingDates(null, 12) : [];
    $upcomingSatDates = array_slice($upcomingSatAll, 0, 4);
@endphp

<article class="p-card p-card--hero" aria-labelledby="latest-score-title">
    <div class="p-card--hero__main">
        <div class="p-card-header">
            <div>
                <x-ui.status-badge status="brand">Latest Assessment</x-ui.status-badge>
                <h2 id="latest-score-title" class="p-hero-title mt-2">
                    {{ $latestScore ?? '—' }}
                    <span class="p-hero-title__max">/ 1600</span>
                </h2>
            </div>
            @if($scoreDelta !== null)
                <x-ui.status-badge :status="$scoreDelta >= 0 ? 'success' : 'danger'">
                    {{ $scoreDelta >= 0 ? '+' : '' }}{{ $scoreDelta }} pts vs previous
                </x-ui.status-badge>
            @endif
        </div>

        @if($latestCompleted)
            <div class="p-hero-meta">
                <x-ui.icon name="file-text" class="w-3.5 h-3.5 text-slate-500" aria-hidden="true" />
                <span class="font-medium text-slate-700">{{ $latestCompleted->test?->title ?? 'Practice Test' }}</span>
                <span>&bull;</span>
                <span>{{ optional($latestCompleted->completed_at)->format('M j, Y') }}</span>
            </div>

            <!-- RW & Math Breakdowns -->
            <div class="p-hero-subscores">
                <div class="p-subscore-item">
                    <div class="flex items-center justify-between">
                        <span class="p-subscore-label">Reading & Writing</span>
                        <span class="text-sm text-slate-500 font-medium">200–800</span>
                    </div>
                    <strong class="p-subscore-val text-teal-600">{{ $rwScore ?? '—' }}</strong>
                    <div class="p-mini-bar" role="progressbar" aria-valuenow="{{ $rwScore ?? 0 }}" aria-valuemin="200" aria-valuemax="800">
                        <div class="p-mini-bar__fill bg-teal-600" style="transform: scaleX({{ $rwScore ? ($rwScore - 200) / 600 : 0 }});"></div>
                    </div>
                </div>
                <div class="p-subscore-item">
                    <div class="flex items-center justify-between">
                        <span class="p-subscore-label">Math</span>
                        <span class="text-sm text-slate-500 font-medium">200–800</span>
                    </div>
                    <strong class="p-subscore-val text-orange-600">{{ $mathScore ?? '—' }}</strong>
                    <div class="p-mini-bar" role="progressbar" aria-valuenow="{{ $mathScore ?? 0 }}" aria-valuemin="200" aria-valuemax="800">
                        <div class="p-mini-bar__fill bg-orange-600" style="transform: scaleX({{ $mathScore ? ($mathScore - 200) / 600 : 0 }});"></div>
                    </div>
                </div>
            </div>
        @else
            <p class="text-sm text-slate-500 mt-2">
                Complete a full-length practice test to unlock your estimated SAT score, section subscores, and historical trajectory.
            </p>
        @endif
    </div>

    <!-- Goal Tracker Component -->
    <div class="p-card--hero__goal"
        @if($isStudentView)
            x-data="progressGoal(@js([
                'endpoint' => route('student.progress.goal'),
                'csrf' => csrf_token(),
                'targetScore' => $targetScore,
                'latestScore' => $latestScore !== null ? (int) $latestScore : null,
                'examDate' => $targetExamDate?->toDateString() ?? '',
                'countdown' => $countdown,
            ]))"
        @endif>
        <div class="p-goal-box">
            <div>
                <div class="flex items-center justify-between gap-2 mb-2 flex-wrap">
                    <span class="text-sm font-bold uppercase tracking-wider text-slate-500">Target SAT Goal</span>
                    @if($isStudentView && $latestScore !== null)
                        <span class="text-sm font-semibold"
                            x-show="savedTarget !== null"
                            :class="goalReached ? 'text-emerald-600' : 'text-slate-600'"
                            x-text="goalGapText"
                            @if($targetScore === null) x-cloak @endif>
                            @if($targetScore !== null)
                                {{ $latestScore >= $targetScore ? 'Goal reached' : ($targetScore - $latestScore).' pts to go' }}
                            @endif
                        </span>
                    @elseif($targetScore && $latestScore)
                        <span class="text-sm font-semibold {{ $latestScore >= $targetScore ? 'text-emerald-600' : 'text-slate-600' }}">
                            {{ $latestScore >= $targetScore ? 'Goal reached' : ($targetScore - $latestScore).' pts to go' }}
                        </span>
                    @endif
                </div>

                @if($isStudentView)
                    <p class="exam-chip mb-3"
                        x-show="countdown !== null"
                        :class="countdown?.state === 'past' ? 'exam-chip--past' : ''"
                        x-text="countdownLabel"
                        @if(! $countdown) x-cloak @endif>
                        @if($countdown)
                            {{ $countdown['state'] === 'past' ? $countdown['text'].' · Update exam date' : $countdown['text'] }}
                        @endif
                    </p>
                @elseif($countdown)
                    <p class="exam-chip mb-3 {{ $countdown['state'] === 'past' ? 'exam-chip--past' : '' }}">
                        {{ $countdown['text'] }}
                    </p>
                @endif

                @if($isStudentView && $latestScore !== null)
                    <div class="p-mini-bar mb-3" role="progressbar"
                        x-show="savedTarget !== null"
                        :aria-valuenow="goalProgressPct"
                        aria-valuemin="0" aria-valuemax="100"
                        @if($targetScore === null) x-cloak @endif>
                        <div class="p-mini-bar__fill"
                            :class="goalReached ? 'bg-emerald-600' : 'bg-brand'"
                            :style="`transform: scaleX(${goalProgressPct / 100});`"
                            style="transform: scaleX({{ ($goalProgressPct ?? 0) / 100 }});"></div>
                    </div>
                @elseif($targetScore && $latestScore)
                    <div class="p-mini-bar mb-3" role="progressbar" aria-valuenow="{{ $goalProgressPct }}" aria-valuemin="0" aria-valuemax="100">
                        <div class="p-mini-bar__fill {{ $latestScore >= $targetScore ? 'bg-emerald-600' : 'bg-brand' }}" style="transform: scaleX({{ ($goalProgressPct ?? 0) / 100 }});"></div>
                    </div>
                @endif
            </div>

            @if($isStudentView)
                <div class="mt-auto space-y-3">
                    <div>
                        <label for="input-target-score" class="sr-only">Target SAT Score</label>
                        <div class="flex items-center gap-2">
                            <input id="input-target-score"
                                   type="number"
                                   step="10"
                                   min="400"
                                   max="1600"
                                   x-model="target"
                                   placeholder="e.g. 1450"
                                   :aria-invalid="scoreInvalid ? 'true' : 'false'"
                                   aria-describedby="progress-goal-hint progress-goal-error"
                                   class="p-input text-base font-bold w-32"
                                   @keydown.enter.prevent="saveScore" />
                            <x-ui.button variant="primary" size="sm" type="button" @click="saveScore" ::disabled="saving">
                                <span x-show="!saving && !saved">Set Goal</span>
                                <span x-show="saving" x-cloak>Saving…</span>
                                <span x-show="saved" x-cloak class="font-bold">Saved</span>
                            </x-ui.button>
                        </div>
                        <span id="progress-goal-hint" class="text-sm text-slate-500 mt-1.5 block">Target line is charted against your score trajectory.</span>
                    </div>

                    <div class="grid gap-2 pt-3 border-t border-[var(--ds-border-default)]">
                        <div class="flex items-center justify-between gap-2">
                            <label for="input-target-exam-date" class="text-sm font-semibold text-slate-700">Target SAT exam date</label>
                            <button type="button"
                                aria-label="Clear target SAT exam date"
                                class="text-sm font-semibold text-slate-500 underline-offset-2 hover:underline"
                                x-show="savedExamDate !== ''"
                                :disabled="saving"
                                @click="saveExamDate(null)"
                                @if(! $targetExamDate) x-cloak @endif>
                                Clear
                            </button>
                        </div>

                        <div class="flex flex-wrap gap-1.5" role="group" aria-label="Upcoming SAT dates">
                            @foreach($upcomingSatDates as $satDate)
                                <button type="button"
                                    class="p-date-chip"
                                    :aria-pressed="savedExamDate === '{{ $satDate['date'] }}' ? 'true' : 'false'"
                                    :disabled="saving"
                                    @click="saveExamDate('{{ $satDate['date'] }}')">
                                    {{ $satDate['short'] }}
                                </button>
                            @endforeach
                        </div>

                        <x-ui.date-picker
                            id="input-target-exam-date"
                            :value="$targetExamDate?->toDateString() ?? ''"
                            :min="now(\App\Support\SatExamSchedule::TIMEZONE)->toDateString()"
                            :max="now(\App\Support\SatExamSchedule::TIMEZONE)->addYears(2)->toDateString()"
                            placeholder="Choose custom exam date…"
                            :highlight-dates="array_column($upcomingSatAll, 'date')"
                            model="examDate"
                            on-select="saveExamDate($event.detail.value)"
                            disabled-expr="saving"
                            invalid-expr="dateInvalid"
                            described-by="progress-goal-error"
                            align="end" />
                    </div>

                    <p id="progress-goal-error" x-text="error" role="alert" class="text-sm text-rose-600 font-medium empty:hidden"></p>
                    <p x-text="status" role="status" aria-live="polite" class="text-sm text-emerald-700 font-medium empty:hidden"></p>
                </div>
            @else
                <div class="mt-auto">
                    <div class="text-2xl font-extrabold text-slate-800 tabular-nums">
                        {{ $targetScore ? $targetScore . ' pts' : 'Not set by student' }}
                    </div>
                    <span class="text-sm text-slate-500 mt-1 block">
                        {{ $targetExamDate ? 'Target SAT date: '.$targetExamDate->format('M j, Y') : 'Student target score reference.' }}
                    </span>
                </div>
            @endif
        </div>
    </div>
</article>
