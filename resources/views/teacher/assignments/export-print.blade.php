@php
    $assignedCount = (int) ($report['metrics']['assigned'] ?? 0);
    $completedCount = (int) ($report['metrics']['completed'] ?? 0);
    $inProgressCount = (int) ($report['metrics']['in_progress'] ?? 0);
    $completionRate = $assignedCount > 0 ? (int) round(($completedCount / $assignedCount) * 100) : 0;
    $notStartedCount = max(0, $assignedCount - $completedCount - $inProgressCount);

    $statusBadgeClass = $assignment->status === 'published'
        ? 'badge-positive'
        : ($assignment->status === 'closed' ? 'badge-alert' : 'badge-neutral');

    $metaHtml = 'Classroom: <strong>' . e($assignment->classroom->name) . '</strong>'
        . ' &nbsp;&bull;&nbsp; Test Form: <strong>' . e($assignment->test->title . $assignment->sectionSuffix()) . '</strong>'
        . ' &nbsp;&bull;&nbsp; Teacher: <strong>' . e($assignment->teacher?->name ?? 'Course Instructor') . '</strong>';

    $badgeHtml = '<span class="badge ' . $statusBadgeClass . '" style="margin-bottom: 3pt;">' . e(ucfirst((string) $assignment->status)) . '</span><br>'
        . 'Assignment <strong>#' . e((string) $assignment->id) . '</strong><br>'
        . 'Printed: <strong>' . e(now()->format('M j, Y · g:i A')) . '</strong>';

    $pdfOrientation = 'landscape';
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $assignment->title }} — Class Performance Report</title>
    <style>
        @include('pdf.partials.base-styles')

        .meta-strip-table {
            width: 100%;
            border-collapse: collapse;
        }

        .meta-strip-table td {
            vertical-align: top;
            padding: 0 9pt;
            border-right: 0.6pt solid #cbd5e1;
        }

        .meta-strip-table td:first-child {
            padding-left: 0;
        }

        .meta-strip-table td:last-child {
            border-right: none;
            padding-right: 0;
        }

        .meta-strip-val {
            font-size: 9pt;
            font-weight: 600;
            color: #10234a;
        }

        .instructions-strip {
            border-top: 0.6pt dashed #cbd5e1;
            margin-top: 7pt;
            padding-top: 6pt;
            font-size: 8.5pt;
            color: #10234a;
            line-height: 1.42;
        }

        .diag-summary-table {
            width: 100%;
            border-collapse: collapse;
        }

        .diag-summary-table td {
            vertical-align: middle;
            padding: 0 9pt;
            border-right: 0.6pt solid #cbd5e1;
        }

        .diag-summary-table td:first-child {
            padding-left: 0;
        }

        .diag-summary-table td:last-child {
            border-right: none;
            padding-right: 0;
        }

        .diag-metric-num {
            font-size: 15pt;
            font-weight: 700;
            line-height: 1.1;
            color: #10234a;
        }

        .stem-snippet {
            font-size: 8.2pt;
            line-height: 1.38;
            color: #10234a;
        }

        .missed-students {
            margin-top: 2.5pt;
            font-size: 7.5pt;
            color: #991b1b;
            line-height: 1.3;
        }
    </style>
</head>
<body>
    @include('pdf.partials.masthead', [
        'eyebrow' => 'DFET SAT  ·  Class Performance Report',
        'title' => $assignment->title,
        'metaHtml' => $metaHtml,
        'badgeHtml' => $badgeHtml,
    ])

    {{-- Administrative Metadata Strip --}}
    <div class="pdf-band" style="padding: 8pt 10pt;">
        <table class="meta-strip-table">
            <tr>
                <td>
                    <div class="pdf-subsection-label">Available From</div>
                    <div class="meta-strip-val">{{ $assignment->available_at ? $assignment->available_at->format('M j, Y · g:i A') : 'Open immediately' }}</div>
                </td>
                <td>
                    <div class="pdf-subsection-label">Due Date</div>
                    <div class="meta-strip-val">{{ $assignment->due_at ? $assignment->due_at->format('M j, Y · g:i A') : 'No deadline' }}</div>
                </td>
                <td>
                    <div class="pdf-subsection-label">Timezone</div>
                    <div class="meta-strip-val">{{ config('app.timezone') }}</div>
                </td>
                <td>
                    <div class="pdf-subsection-label">Attempt Limit</div>
                    <div class="meta-strip-val">{{ $assignment->hasUnlimitedAttempts() ? 'Unlimited attempts' : $assignment->attempt_limit . ' ' . Str::plural('attempt', $assignment->attempt_limit) }}</div>
                </td>
                <td>
                    <div class="pdf-subsection-label">Clock Mode</div>
                    <div class="meta-strip-val">{{ $assignment->isTimedExam() ? 'Standard Timed' : 'Flexible Clock' }}</div>
                </td>
                <td>
                    <div class="pdf-subsection-label">Scope</div>
                    <div class="meta-strip-val">{{ $assignment->isSectionAssignment() ? $assignment->sectionLabel() . ' Only' : 'Full Practice Exam' }}</div>
                </td>
            </tr>
        </table>
        @if (filled($assignment->instructions))
            <div class="instructions-strip">
                <strong class="text-navy">Teacher Instructions:</strong> {{ $assignment->instructions }}
            </div>
        @endif
    </div>

    {{-- 4-KPI Summary Strip --}}
    <table class="pdf-kpi-table pdf-kpi-table--4">
        <tr>
            <td class="pdf-kpi-cell">
                <span class="pdf-kpi-val">{{ $assignedCount }}</span>
                <span class="pdf-kpi-lbl">Assigned Students</span>
                <span class="pdf-kpi-sub">Active class roster</span>
            </td>
            <td class="pdf-kpi-gap"></td>
            <td class="pdf-kpi-cell">
                <span class="pdf-kpi-val text-positive">{{ $completedCount }}</span>
                <span class="pdf-kpi-lbl">Completed Attempts</span>
                <span class="pdf-kpi-sub">{{ $completionRate }}% class completion rate</span>
            </td>
            <td class="pdf-kpi-gap"></td>
            <td class="pdf-kpi-cell">
                <span class="pdf-kpi-val text-rw">{{ $inProgressCount }}</span>
                <span class="pdf-kpi-lbl">In Progress</span>
                <span class="pdf-kpi-sub">{{ $notStartedCount }} not yet started</span>
            </td>
            <td class="pdf-kpi-gap"></td>
            <td class="pdf-kpi-cell">
                <span class="pdf-kpi-val">
                    @if ($assignment->assign_type === 'section')
                        {{ $assignment->section_type === 'reading_writing'
                            ? ($report['metrics']['average_rw'] ? $report['metrics']['average_rw'] . ' / 800' : '—')
                            : ($report['metrics']['average_math'] ? $report['metrics']['average_math'] . ' / 800' : '—') }}
                    @else
                        {{ $report['metrics']['average_score'] ? $report['metrics']['average_score'] . ' / 1600' : '—' }}
                    @endif
                </span>
                <span class="pdf-kpi-lbl">Class Average Score</span>
                <span class="pdf-kpi-sub">
                    @if ($assignment->assign_type === 'section')
                        {{ $assignment->sectionLabel() }} Section Average
                    @else
                        R&amp;W: {{ $report['metrics']['average_rw'] ?? '—' }} &bull; Math: {{ $report['metrics']['average_math'] ?? '—' }}
                    @endif
                </span>
            </td>
        </tr>
    </table>

    {{-- ===================================================================== --}}
    {{-- SECTION 1: STUDENT ROSTER & TEST RESULTS                              --}}
    {{-- ===================================================================== --}}
    <div class="pdf-section-title">Student Roster &amp; Test Results ({{ $assignedCount }} Students)</div>
    <table class="pdf-table">
        <thead>
            <tr>
                <th class="center" style="width: 4%;">#</th>
                <th style="width: 26%;">Student Name &amp; Email</th>
                <th class="center" style="width: 13%;">Attempt Status</th>
                <th class="num" style="width: 11%;">Attempts</th>
                <th style="width: 16%;">Completed At</th>
                <th class="num" style="width: 10%;">Best Score</th>
                @if ($assignment->assign_type !== 'section')
                    <th class="num" style="width: 10%;">R&amp;W (800)</th>
                    <th class="num" style="width: 10%;">Math (800)</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse ($report['rows'] as $row)
                @php
                    $isWithdrawn = $row['recipient']->status === 'withdrawn';
                    $statusText = $isWithdrawn
                        ? 'Withdrawn'
                        : ($row['in_progress'] ? 'In progress' : ($row['best'] ? ($row['late'] ? 'Completed late' : 'Completed') : 'Not started'));

                    $badgeClass = $isWithdrawn
                        ? 'badge-alert'
                        : ($row['in_progress'] ? 'badge-rw' : ($row['best'] ? ($row['late'] ? 'badge-caution' : 'badge-positive') : 'badge-neutral'));

                    $best = $row['best'];
                    $bestScore = $best
                        ? ($assignment->assign_type === 'section'
                            ? ($assignment->section_type === 'reading_writing' ? $best->score_reading_writing : $best->score_math)
                            : $best->total_score)
                        : null;
                    $maxAllowed = $row['recipient']->maxAllowedAttempts();
                @endphp
                <tr>
                    <td class="center text-muted small">{{ $loop->iteration }}</td>
                    <td>
                        <strong class="text-navy">{{ $row['recipient']->student->name }}</strong><br>
                        <span class="small text-muted">{{ $row['recipient']->student->email }}</span>
                    </td>
                    <td class="center"><span class="badge {{ $badgeClass }}">{{ $statusText }}</span></td>
                    <td class="num">
                        <strong>{{ $row['completed_count'] }}</strong> / {{ $maxAllowed ?? 'Unlimited' }}
                        @if ($maxAllowed !== null && $row['recipient']->extra_attempts > 0)
                            <br><span class="small text-positive semibold">(+{{ $row['recipient']->extra_attempts }} bonus)</span>
                        @endif
                    </td>
                    <td class="small text-muted">
                        {{ $best?->completed_at ? $best->completed_at->format('M j, Y · g:i A') : '—' }}
                    </td>
                    <td class="num">
                        @if ($bestScore)
                            <strong style="font-size: 9.5pt;">{{ $bestScore }}</strong>
                        @else
                            <span class="text-muted">—</span>
                        @endif
                    </td>
                    @if ($assignment->assign_type !== 'section')
                        <td class="num bold text-rw">{{ $best?->score_reading_writing ?? '—' }}</td>
                        <td class="num bold text-math">{{ $best?->score_math ?? '—' }}</td>
                    @endif
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $assignment->assign_type === 'section' ? 6 : 8 }}" class="center text-muted" style="padding: 14pt;">
                        No students assigned to this classroom assignment yet.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>

    {{-- ===================================================================== --}}
    {{-- SECTION 2: ITEM & QUESTION ANALYSIS (DEDICATED PAGE)                  --}}
    {{-- ===================================================================== --}}
    @if (! empty($report['questionAnalysis']))
        <div style="page-break-before: always;"></div>

        @php
            $analysisItems = collect($report['questionAnalysis']);
            $totalQuestions = $analysisItems->count();
            $highRiskCount = $analysisItems->where('incorrect_rate', '>=', 50)->count();
            $moderateRiskCount = $analysisItems->filter(fn ($i) => $i['incorrect_rate'] >= 25 && $i['incorrect_rate'] < 50)->count();
            $lowRiskCount = $analysisItems->where('incorrect_rate', '<', 25)->count();

            $domainBreakdown = $analysisItems
                ->groupBy(fn ($i) => $i['question']->skill_domain ?? 'General')
                ->map(fn ($group) => round($group->average('incorrect_rate')))
                ->sortDesc();
            $mostChallengingDomain = $domainBreakdown->keys()->first();
            $mostChallengingAvg = $domainBreakdown->first();
        @endphp

        <div class="pdf-section-title" style="margin-top: 0;">Item &amp; Question Analysis (Form Sequence &middot; {{ $totalQuestions }} {{ Str::plural('Item', $totalQuestions) }})</div>
        <div class="pdf-section-desc">Ordered by test form section and module so items align directly with classroom review.</div>

        {{-- Class Diagnostic Summary Banner --}}
        <div class="pdf-band" style="border-left: 3pt solid #2f5bea; padding: 8pt 10pt; margin-bottom: 10pt;">
            <table class="diag-summary-table">
                <tr>
                    <td style="width: 18%;">
                        <div class="diag-metric-num">{{ $totalQuestions }}</div>
                        <div class="pdf-subsection-label" style="margin-top: 2pt;">Questions Analyzed</div>
                    </td>
                    <td style="width: 19%;">
                        <div class="diag-metric-num text-alert">{{ $highRiskCount }}</div>
                        <div class="pdf-subsection-label" style="margin-top: 2pt;">High Error (&ge;50%)</div>
                    </td>
                    <td style="width: 19%;">
                        <div class="diag-metric-num text-caution">{{ $moderateRiskCount }}</div>
                        <div class="pdf-subsection-label" style="margin-top: 2pt;">Moderate (25&ndash;49%)</div>
                    </td>
                    <td style="width: 16%;">
                        <div class="diag-metric-num text-positive">{{ $lowRiskCount }}</div>
                        <div class="pdf-subsection-label" style="margin-top: 2pt;">Low Error (&lt;25%)</div>
                    </td>
                    <td style="width: 28%;">
                        <div class="pdf-subsection-label">Highest Error Domain</div>
                        <div class="bold text-navy" style="font-size: 9pt; line-height: 1.3;">
                            {{ $mostChallengingDomain ? \App\Support\SatTaxonomy::domainLabel((string) $mostChallengingDomain) : 'General' }}
                            @if ($mostChallengingAvg !== null)
                                <span class="text-alert small">({{ $mostChallengingAvg }}% avg)</span>
                            @endif
                        </div>
                    </td>
                </tr>
            </table>
        </div>

        <table class="pdf-table">
            <thead>
                <tr>
                    <th style="width: 14%;">Item / Section</th>
                    <th class="center" style="width: 6%;">Type</th>
                    <th style="width: 34%;">Question Prompt</th>
                    <th style="width: 16%;">Skill Domain</th>
                    <th class="center" style="width: 8%;">Difficulty</th>
                    <th class="center" style="width: 6%;">Key</th>
                    <th class="num" style="width: 16%;">Incorrect Rate</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report['questionAnalysis'] as $analysis)
                    @php
                        $q = $analysis['question'];
                        $rate = (float) $analysis['incorrect_rate'];
                        $isMathItem = ($analysis['section_type'] ?? '') === \App\Models\Section::TYPE_MATH
                            || ($analysis['section_label'] ?? '') === 'Math';
                        $isSpr = in_array($q->question_type ?? '', [\App\Models\Question::TYPE_SPR, 'spr'], true);
                        $diff = strtolower((string) ($q->difficulty ?? 'medium'));
                        $diffClass = $diff === 'easy' ? 'badge-positive' : ($diff === 'hard' ? 'badge-alert' : 'badge-caution');
                        $riskLabel = $rate >= 50 ? 'High' : ($rate >= 25 ? 'Mod' : 'Low');
                        $riskBadge = $rate >= 50 ? 'badge-alert' : ($rate >= 25 ? 'badge-caution' : 'badge-positive');
                        $riskText = $rate >= 50 ? 'text-alert' : ($rate >= 25 ? 'text-caution' : 'text-positive');
                        $meterClass = $rate >= 50 ? 'meter-alert' : ($rate >= 25 ? 'meter-caution' : 'meter-positive');
                        $domainName = ! empty($q->skill_domain)
                            ? \App\Support\SatTaxonomy::domainLabel((string) $q->skill_domain)
                            : 'General Domain';
                    @endphp
                    <tr>
                        <td>
                            <strong class="text-navy">Q{{ $analysis['position'] }}</strong>
                            <span class="badge {{ $isMathItem ? 'badge-math' : 'badge-rw' }}" style="margin-left: 2pt;">
                                {{ $isMathItem ? 'Math' : 'R&W' }}
                            </span><br>
                            <span class="small text-muted">{{ $analysis['module_label'] }}</span>
                        </td>
                        <td class="center">
                            <span class="badge {{ $isSpr ? 'badge-math' : 'badge-neutral' }}">{{ $isSpr ? 'SPR' : 'MCQ' }}</span>
                        </td>
                        <td>
                            <div class="stem-snippet">{!! \App\Support\PdfDocument::formatMathSnippet($q->stem, 160) !!}</div>
                        </td>
                        <td class="small">{{ $domainName }}</td>
                        <td class="center"><span class="badge {{ $diffClass }}">{{ ucfirst($diff) }}</span></td>
                        <td class="center bold text-positive" style="font-size: 9pt;">{{ $analysis['correct_answer'] }}</td>
                        <td class="num">
                            <div>
                                <span class="badge {{ $riskBadge }}" style="margin-right: 3pt;">{{ $riskLabel }}</span>
                                <span class="bold {{ $riskText }}">{{ round($rate) }}%</span>
                                <span class="small text-muted">({{ count($analysis['incorrect_students']) }}/{{ $analysis['total_presented'] }})</span>
                            </div>
                            <div class="meter-track">
                                <div class="meter-fill {{ $meterClass }}" style="width: {{ min(100, max(0, $rate)) }}%;"></div>
                            </div>
                            @if ($rate >= 50 && ! empty($analysis['incorrect_students']))
                                <div class="missed-students">
                                    Missed: {{ collect($analysis['incorrect_students'])->pluck('student.name')->take(4)->implode(', ') }}@if (count($analysis['incorrect_students']) > 4) +{{ count($analysis['incorrect_students']) - 4 }}@endif
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
