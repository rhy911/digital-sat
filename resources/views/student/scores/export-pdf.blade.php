<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Practice Score Report — {{ $userTest->test->title }}</title>
    <style>
        @include('pdf.partials.base-styles')

        .score-hero-card {
            background: #ffffff;
            border: 0.75pt solid #cbd5e1;
            border-radius: 5pt;
            padding: 6pt 9pt;
            text-align: center;
        }

        .score-hero-value {
            font-size: 25pt;
            font-weight: 700;
            line-height: 1.05;
            color: #10234a;
        }

        .score-hero-max {
            font-size: 11pt;
            font-weight: 500;
            color: #566175;
        }

        .score-hero-caption {
            font-size: 7.5pt;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.45pt;
            color: #566175;
            margin-top: 4pt;
        }

        .score-band-pill {
            display: inline-block;
            margin-top: 5pt;
            padding: 2pt 6pt;
            border-radius: 3pt;
            background: #eff6ff;
            border: 0.6pt solid #bfdbfe;
            color: #1e40af;
            font-size: 7.5pt;
            font-weight: 700;
        }

        .section-score-tile {
            background: #ffffff;
            border: 0.75pt solid #cbd5e1;
            border-radius: 5pt;
            padding: 7pt 9pt;
        }

        .section-score-tile--rw {
            border-left: 3pt solid #2f5bea;
        }

        .section-score-tile--math {
            border-left: 3pt solid #9a3412;
        }

        .section-tile-label {
            font-size: 7.5pt;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4pt;
        }

        .section-tile-val {
            font-size: 16pt;
            font-weight: 700;
            line-height: 1.1;
            color: #10234a;
            margin-top: 2pt;
        }

        .section-tile-range {
            font-size: 7.5pt;
            color: #566175;
            margin-top: 2pt;
        }

        .disclosure-strip {
            border-top: 0.6pt solid #cbd5e1;
            margin-top: 5pt;
            padding-top: 4pt;
            font-size: 7.7pt;
            color: #566175;
            line-height: 1.35;
        }

        .score-compact .pdf-masthead {
            margin-bottom: 6pt;
        }

        .score-compact .pdf-masthead-top {
            margin-bottom: 4pt;
        }

        .score-compact .pdf-band {
            padding: 6pt 9pt;
            margin-bottom: 5.5pt;
        }

        .score-compact .pdf-kpi-table {
            margin-bottom: 5.5pt;
        }

        .score-compact .pdf-kpi-cell {
            padding: 4.5pt 5pt;
        }

        .score-compact .pdf-section-title {
            margin-top: 5.5pt;
            margin-bottom: 2.5pt;
        }

        .score-compact .pdf-section-desc {
            margin-bottom: 3pt;
        }

        .score-compact table.pdf-table {
            margin-bottom: 5.5pt;
        }

        .score-compact table.pdf-table th {
            padding: 3.2pt 6pt;
        }

        .score-compact table.pdf-table td {
            padding: 2.6pt 6pt;
            font-size: 8pt;
        }
    </style>
</head>
<body class="score-compact">
    @php
        $totalSeconds = collect($allAnswers)->sum('timeSpent');
        $totalMinutes = intdiv((int) $totalSeconds, 60);
        $remSeconds = (int) $totalSeconds % 60;
        $totalTimeFormatted = $totalMinutes > 0 ? "{$totalMinutes}m {$remSeconds}s" : "{$remSeconds}s";
        $avgSeconds = count($allAnswers) > 0 ? (int) round($totalSeconds / count($allAnswers)) : 0;

        $displayEmail = \App\Support\PdfDocument::displayEmail($userTest->user);
        $studentDisplay = e($userTest->user?->name ?? 'Student');
        $emailHtml = $displayEmail ? ' <span class="text-muted">(' . e($displayEmail) . ')</span>' : '';
        $completedHtml = $userTest->completed_at ? e($userTest->completed_at->format('M j, Y · g:i A')) : 'In progress';

        if ($userTest->assignment) {
            $contextHtml = 'Class: <strong>' . e($userTest->assignment->classroom?->name ?: ($userTest->assignment->title ?: 'Assignment')) . '</strong>';
        } elseif ($userTest->examSession) {
            $contextHtml = 'Session: <strong>' . e($userTest->examSession->title ?: 'Exam Session') . '</strong>';
        } else {
            $contextHtml = 'Mode: <strong>Self-Paced Practice</strong>';
        }

        $metaHtml = "Student: <strong>{$studentDisplay}</strong>{$emailHtml} &nbsp;&bull;&nbsp; Completed: <strong>{$completedHtml}</strong> &nbsp;&bull;&nbsp; {$contextHtml}";
        $badgeHtml = '<strong>' . e($scorePresentation['basisLabel']) . '</strong><br>Form ID: <strong>' . e((string) ($userTest->test?->id ?? '—')) . '</strong>';

        $showSectionTiles = $scorePresentation['isScaledSatResult']
            && ($scorePresentation['rwScore'] !== null || $scorePresentation['mathScore'] !== null);

        $diffAll = collect($difficultyBySection['all'] ?? $difficultySummaries)->keyBy('difficulty');
        $diffRw = collect($difficultyBySection['rw'] ?? [])->keyBy('difficulty');
        $diffMath = collect($difficultyBySection['math'] ?? [])->keyBy('difficulty');
        $hasSplitDifficulty = $diffRw->isNotEmpty() && $diffMath->isNotEmpty();
    @endphp

    @include('pdf.partials.masthead', [
        'eyebrow' => 'DFET SAT  ·  Practice Score Report',
        'title' => $userTest->test->title ?? 'Practice Test',
        'metaHtml' => $metaHtml,
        'badgeHtml' => $badgeHtml,
    ])

    {{-- Hero Score Band --}}
    <div class="pdf-band">
        <table class="layout">
            <tr>
                <td style="width: {{ $showSectionTiles ? '34%' : '100%' }}; vertical-align: middle;">
                    <div class="score-hero-card">
                        <div class="score-hero-value">
                            {{ $scorePresentation['score'] ?? '—' }}
                            <span class="score-hero-max">/ {{ $scorePresentation['maxScore'] }}</span>
                        </div>
                        <div class="score-hero-caption">
                            {{ $scorePresentation['contextLabel'] ?? $scorePresentation['sectionLabel'] }}
                        </div>
                        @if ($scorePresentation['hasRange'] && ! empty($scorePresentation['rangeFormatted']))
                            <div class="score-band-pill">Range: {{ $scorePresentation['rangeFormatted'] }}</div>
                        @endif
                    </div>
                </td>
                @if ($showSectionTiles)
                    <td style="width: 66%; padding-left: 10pt; vertical-align: middle;">
                        <table class="layout">
                            <tr>
                                @if ($scorePresentation['rwScore'] !== null)
                                    <td style="width: {{ $scorePresentation['mathScore'] !== null ? '50%' : '100%' }}; padding-right: {{ $scorePresentation['mathScore'] !== null ? '4pt' : '0' }};">
                                        <div class="section-score-tile section-score-tile--rw">
                                            <div class="section-tile-label text-rw">Reading &amp; Writing</div>
                                            <div class="section-tile-val">
                                                {{ $scorePresentation['rwScore'] }}
                                                <span style="font-size: 9pt; font-weight: 500; color: #566175;">/ 800</span>
                                            </div>
                                            <div class="section-tile-range">
                                                {{ $scorePresentation['rwRange'] ? 'Range: ' . $scorePresentation['rwRange'] : 'Section scaled score' }}
                                            </div>
                                        </div>
                                    </td>
                                @endif
                                @if ($scorePresentation['mathScore'] !== null)
                                    <td style="width: {{ $scorePresentation['rwScore'] !== null ? '50%' : '100%' }}; padding-left: {{ $scorePresentation['rwScore'] !== null ? '4pt' : '0' }};">
                                        <div class="section-score-tile section-score-tile--math">
                                            <div class="section-tile-label text-math">Math</div>
                                            <div class="section-tile-val">
                                                {{ $scorePresentation['mathScore'] }}
                                                <span style="font-size: 9pt; font-weight: 500; color: #566175;">/ 800</span>
                                            </div>
                                            <div class="section-tile-range">
                                                {{ $scorePresentation['mathRange'] ? 'Range: ' . $scorePresentation['mathRange'] : 'Section scaled score' }}
                                            </div>
                                        </div>
                                    </td>
                                @endif
                            </tr>
                        </table>
                    </td>
                @endif
            </tr>
        </table>

        <div class="disclosure-strip">
            <strong class="text-navy">{{ $scorePresentation['basisLabel'] }}:</strong>
            @if (! empty($scorePresentation['scoreDisclosure']))
                {{ $scorePresentation['scoreDisclosure'] }}
            @endif
            {{ $scorePresentation['calculationDisclosure'] }}
            <div style="margin-top: 3pt; font-style: italic;">{{ $scorePresentation['unofficialNotice'] }}</div>
        </div>
    </div>

    {{-- 5-KPI Strip --}}
    <table class="pdf-kpi-table pdf-kpi-table--5">
        <tr>
            <td class="pdf-kpi-cell">
                <span class="pdf-kpi-val">{{ $totalQ }}</span>
                <span class="pdf-kpi-lbl">Questions</span>
                <span class="pdf-kpi-sub">{{ $unscored }} unscored</span>
            </td>
            <td class="pdf-kpi-gap"></td>
            <td class="pdf-kpi-cell">
                <span class="pdf-kpi-val text-positive">{{ $correct }}</span>
                <span class="pdf-kpi-lbl">Correct</span>
                <span class="pdf-kpi-sub">{{ $accuracyPercent }}% overall</span>
            </td>
            <td class="pdf-kpi-gap"></td>
            <td class="pdf-kpi-cell">
                <span class="pdf-kpi-val text-alert">{{ $wrong }}</span>
                <span class="pdf-kpi-lbl">Incorrect</span>
                <span class="pdf-kpi-sub">Missed items</span>
            </td>
            <td class="pdf-kpi-gap"></td>
            <td class="pdf-kpi-cell">
                <span class="pdf-kpi-val text-muted">{{ $omitted }}</span>
                <span class="pdf-kpi-lbl">Omitted</span>
                <span class="pdf-kpi-sub">Unanswered</span>
            </td>
            <td class="pdf-kpi-gap"></td>
            <td class="pdf-kpi-cell">
                <span class="pdf-kpi-val text-rw">{{ $totalTimeFormatted }}</span>
                <span class="pdf-kpi-lbl">Time Tracked</span>
                <span class="pdf-kpi-sub">{{ $avgSeconds }}s / question</span>
            </td>
        </tr>
    </table>

    {{-- Knowledge & Skill Performance --}}
    <div class="pdf-section-title">Knowledge &amp; Skill Performance</div>
    <div class="pdf-section-desc">Observed accuracy across measured SAT domains. Diagnostic counts include unscored pretest items.</div>

    @if (count($domainSummaries))
        <table class="pdf-table">
            <thead>
                <tr>
                    <th style="width: 14%;">Section</th>
                    <th style="width: 44%;">Content Domain</th>
                    <th class="num" style="width: 18%;">Correct / Total</th>
                    <th class="num" style="width: 24%;">Observed Accuracy</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($domainSummaries as $domain)
                    @php
                        $isMath = ($domain['sectionKey'] ?? '') === 'math' || $domain['section'] === 'Math';
                        $pct = (int) $domain['percentCorrect'];
                    @endphp
                    <tr>
                        <td>
                            <span class="badge {{ $isMath ? 'badge-math' : 'badge-rw' }}">
                                {{ $isMath ? 'Math' : 'R&W' }}
                            </span>
                        </td>
                        <td class="semibold">{{ $domain['domain'] }}</td>
                        <td class="num bold">{{ $domain['correct'] }} / {{ $domain['total'] }}</td>
                        <td class="num">
                            <span class="bold {{ $isMath ? 'text-math' : 'text-rw' }}">{{ $pct }}%</span>
                            <div class="meter-track">
                                <div class="meter-fill {{ $isMath ? 'meter-math' : 'meter-rw' }}" style="width: {{ min(100, max(0, $pct)) }}%;"></div>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <div class="pdf-callout text-muted">No domain breakdown available for this attempt.</div>
    @endif

    {{-- Difficulty Breakdown by Section --}}
    <div class="pdf-section-title">Difficulty Breakdown{{ $hasSplitDifficulty ? ' by Section' : '' }}</div>
    @if ($diffAll->isNotEmpty())
        <table class="pdf-table">
            <thead>
                <tr>
                    <th style="width: {{ $hasSplitDifficulty ? '22%' : '40%' }};">Difficulty Tier</th>
                    @if ($hasSplitDifficulty)
                        <th class="num" style="width: 26%;">Reading &amp; Writing</th>
                        <th class="num" style="width: 26%;">Math</th>
                        <th class="num" style="width: 26%;">Overall</th>
                    @else
                        <th class="num" style="width: 20%;">Questions</th>
                        <th class="num" style="width: 20%;">Correct</th>
                        <th class="num" style="width: 20%;">Accuracy</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach ($diffAll as $key => $row)
                    @php
                        $tierBadge = $key === 'easy' ? 'badge-positive' : ($key === 'hard' ? 'badge-alert' : ($key === 'medium' ? 'badge-caution' : 'badge-neutral'));
                        $rwRow = $diffRw->get($key);
                        $mathRow = $diffMath->get($key);
                    @endphp
                    <tr>
                        <td><span class="badge {{ $tierBadge }}">{{ $row['label'] }}</span></td>
                        @if ($hasSplitDifficulty)
                            <td class="num">
                                @if ($rwRow)
                                    <span class="bold text-rw">{{ $rwRow['percentCorrect'] }}%</span>
                                    <span class="small text-muted">({{ $rwRow['correct'] }}/{{ $rwRow['total'] }})</span>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td class="num">
                                @if ($mathRow)
                                    <span class="bold text-math">{{ $mathRow['percentCorrect'] }}%</span>
                                    <span class="small text-muted">({{ $mathRow['correct'] }}/{{ $mathRow['total'] }})</span>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td class="num">
                                <span class="bold">{{ $row['percentCorrect'] }}%</span>
                                <span class="small text-muted">({{ $row['correct'] }}/{{ $row['total'] }})</span>
                            </td>
                        @else
                            <td class="num">{{ $row['total'] }}</td>
                            <td class="num">{{ $row['correct'] }}</td>
                            <td class="num bold">{{ $row['percentCorrect'] }}%</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <div class="pdf-callout text-muted">No difficulty data recorded for this attempt.</div>
    @endif
</body>
</html>
