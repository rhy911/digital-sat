@php
    $loc = ($locale ?? $pdfLocale ?? 'en') === 'vi' ? 'vi' : 'en';
    $tr = static fn (string $key, array $replace = []): string => (string) trans("pdf.progress.{$key}", $replace, $loc);

    $score = $dossier['score'] ?? [];
    $history = $dossier['history'] ?? [];
    $latest = $score['latest'] ?? null;
    $adm = $dossier['admissions'] ?? [];
    $ptLoss = $dossier['pointLoss'] ?? [];

    $fmt = static fn ($v): string => $v === null ? $tr('na') : number_format((int) $v);
    $toneClass = static fn ($v): string => $v === null ? 'text-muted' : ($v >= 80 ? 'text-positive' : ($v >= 60 ? 'text-caution' : 'text-alert'));
    $trendBadgeClass = static fn (string $v): string => match ($v) {
        'Rapid improvement', 'Improving' => 'badge-positive',
        'Declining' => 'badge-alert',
        'Stable', 'Baseline (need 3+ tests)' => 'badge-rw',
        default => 'badge-neutral',
    };
    $plateauBadgeClass = static fn (string $v): string => match ($v) {
        'Rapid growth', 'Improving' => 'badge-positive',
        'Growth (Recent Dip)', 'Stable' => 'badge-caution',
        'Declining' => 'badge-alert',
        default => 'badge-neutral',
    };
    $domainLabel = static function (string $name) use ($loc): string {
        $mapped = trans("pdf.progress.domains.{$name}", [], $loc);

        return is_string($mapped) && $mapped !== "pdf.progress.domains.{$name}" ? $mapped : $name;
    };
    $lookupMap = static function (string $group, string $key) use ($loc): string {
        $mapped = trans("pdf.progress.{$group}.{$key}", [], $loc);

        return is_string($mapped) && $mapped !== "pdf.progress.{$group}.{$key}" ? $mapped : $key;
    };

    $rwDomains = collect($dossier['domains'] ?? [])->where('section', 'reading_and_writing')->values();
    $mathDomains = collect($dossier['domains'] ?? [])->where('section', 'math')->values();
    $fullTestCount = (int) ($dossier['scoredFullTestCount'] ?? 0);
    $activityCount = (int) ($dossier['activityAttemptCount'] ?? 0);
    $hasAnyActivity = $fullTestCount > 0 || $activityCount > 0;

    $dateFormatted = $loc === 'vi' ? now()->format('d/m/Y') : now()->format('M j, Y');
    $metaParts = [
        e($tr('generated_on', ['date' => $dateFormatted])),
        '<strong>' . e($tr('full_tests_count', ['count' => $fullTestCount])) . '</strong>',
        '<strong>' . e($tr('activities_count', ['count' => $activityCount])) . '</strong>',
    ];
    $metaHtml = implode(' &nbsp;&bull;&nbsp; ', $metaParts);
    if (! empty($classroom)) {
        $instructor = e($teacher?->name ?? $tr('instructor_fallback'));
        $metaHtml .= '<br>' . e($tr('class_label')) . ': <strong>' . e($classroom->name) . '</strong> &nbsp;|&nbsp; ' . e($tr('teacher_label')) . ': <strong>' . $instructor . '</strong>';
    }

    if (! empty($score['target'])) {
        $goalStatus = '';
        if (($score['targetGap'] ?? null) !== null) {
            $goalStatus = (int) $score['targetGap'] === 0
                ? ' <span class="text-positive">(' . e($tr('goal_achieved')) . ')</span>'
                : ' (' . e($tr('goal_remaining', ['pts' => $score['targetGap']])) . ')';
        }
        $goalHtml = e($tr('goal_label')) . ': <strong>' . e((string) $score['target']) . '</strong>' . $goalStatus;
    } else {
        $goalHtml = e($tr('self_paced'));
    }
    $badgeHtml = '<strong>' . e($tr('badge_title')) . '</strong><br>' . $goalHtml;

    // Truthful benchmark status
    $rwMet = (bool) ($adm['benchmarks']['rw']['met'] ?? false);
    $mathMet = (bool) ($adm['benchmarks']['math']['met'] ?? false);
    $totalMet = (bool) ($adm['benchmarks']['total']['met'] ?? false);
    $rwMargin = (int) ($adm['benchmarks']['rw']['margin'] ?? 0);
    $mathMargin = (int) ($adm['benchmarks']['math']['margin'] ?? 0);
    $signed = static fn (int $n): string => ($n >= 0 ? '+' : '') . $n;

    if ($rwMet && $mathMet && $totalMet) {
        $benchmarkClass = 'badge-positive';
        $benchmarkHeadline = $tr('benchmark_meets');
    } elseif ($rwMet || $mathMet || $totalMet) {
        $benchmarkClass = 'badge-caution';
        $benchmarkHeadline = $tr('benchmark_partial');
    } else {
        $benchmarkClass = 'badge-alert';
        $benchmarkHeadline = $tr('benchmark_approaching');
    }

    // Localized dynamic narrative
    $prioritySkills = collect($dossier['skills'] ?? [])
        ->filter(fn (array $s): bool => ($s['evidenceLevel'] ?? '') !== 'Insufficient')
        ->sortByDesc('opportunityIndex')
        ->take(5)
        ->values();
    $bestDomain = collect($dossier['domains'] ?? [])->sortByDesc('accuracy')->first();
    $topPriority = $prioritySkills->first();

    if ($latest) {
        $narrativeParts = [
            $tr('narrative_score', ['total' => $latest['total'], 'rw' => $latest['rw'], 'math' => $latest['math']]),
        ];
        if (($score['growth'] ?? null) !== null) {
            $growthStr = ($score['growth'] >= 0 ? '+' : '') . $score['growth'];
            $narrativeParts[] = $tr('narrative_growth', ['growth' => $growthStr]);
        }
        if ($bestDomain) {
            $narrativeParts[] = $tr('narrative_best_domain', [
                'domain' => $domainLabel((string) $bestDomain['domain']),
                'accuracy' => $bestDomain['accuracy'],
            ]);
        }
        if ($topPriority) {
            $narrativeParts[] = $tr('narrative_priority', ['skill' => $topPriority['skill']]);
        }
        $narrativeText = implode(' ', $narrativeParts);
    } else {
        $narrativeText = $tr('narrative_empty');
    }

    // Difficulty tier helpers
    $diffVerdict = static function (int $total, int $acc) use ($tr): array {
        if ($total === 0) {
            return ['label' => $tr('difficulty_status.no_data'), 'badge' => 'badge-neutral', 'text' => 'text-muted', 'bar' => '#cbd5e1'];
        }
        if ($acc >= 85) {
            return ['label' => $tr('difficulty_status.mastered'), 'badge' => 'badge-positive', 'text' => 'text-positive', 'bar' => '#166534'];
        }
        if ($acc >= 70) {
            return ['label' => $tr('difficulty_status.strong'), 'badge' => 'badge-positive', 'text' => 'text-positive', 'bar' => '#166534'];
        }
        if ($acc >= 50) {
            return ['label' => $tr('difficulty_status.developing'), 'badge' => 'badge-caution', 'text' => 'text-caution', 'bar' => '#92400e'];
        }

        return ['label' => $tr('difficulty_status.needs_focus'), 'badge' => 'badge-alert', 'text' => 'text-alert', 'bar' => '#991b1b'];
    };

    $prescriptionTemplates = trans('pdf.progress.prescription_templates', [], $loc);
@endphp
<!doctype html>
<html lang="{{ $loc }}">
<head>
    <meta charset="utf-8">
    <title>DFET SAT — {{ $tr('doc_title') }}</title>
    <style>
        @include('pdf.partials.base-styles')

        .progress-hero-score {
            font-size: 28pt;
            font-weight: 700;
            line-height: 1.05;
            color: #10234a;
            margin: 3pt 0;
        }

        .progress-hero-max {
            font-size: 10.5pt;
            font-weight: 500;
            color: #566175;
        }

        .progress-snapshot-card {
            background: #f6f8fc;
            border: 0.75pt solid #cbd5e1;
            border-radius: 5pt;
            padding: 6.5pt 9pt;
        }

        .progress-snapshot-val {
            font-size: 14pt;
            font-weight: 700;
            line-height: 1.15;
            color: #10234a;
        }

        .chart-card {
            background: #ffffff;
            border: 0.75pt solid #cbd5e1;
            border-radius: 5pt;
            padding: 7pt 8pt;
            page-break-inside: avoid;
        }

        .chart-title {
            font-size: 8.5pt;
            font-weight: 700;
            color: #10234a;
            margin-bottom: 3pt;
        }

        .chart-legend {
            font-size: 7pt;
            color: #566175;
            margin-bottom: 5pt;
            line-height: 1.3;
        }

        .legend-item {
            display: inline-block;
            margin-right: 8pt;
        }

        .legend-line-solid {
            display: inline-block;
            width: 10pt;
            height: 0;
            border-top: 2pt solid #10234a;
            vertical-align: middle;
            margin-right: 3pt;
        }

        .legend-line-dashed {
            display: inline-block;
            width: 10pt;
            height: 0;
            border-top: 1.5pt dashed #2f5bea;
            vertical-align: middle;
            margin-right: 3pt;
        }

        .legend-line-target {
            display: inline-block;
            width: 10pt;
            height: 0;
            border-top: 1.5pt dashed #166534;
            vertical-align: middle;
            margin-right: 3pt;
        }

        .legend-dot-rw {
            display: inline-block;
            width: 6pt;
            height: 6pt;
            border-radius: 3pt;
            background: #2f5bea;
            vertical-align: middle;
            margin-right: 3pt;
        }

        .legend-ring-math {
            display: inline-block;
            width: 5pt;
            height: 5pt;
            border-radius: 3pt;
            background: #ffffff;
            border: 1.5pt solid #9a3412;
            vertical-align: middle;
            margin-right: 3pt;
        }

        .chart-empty-box {
            background: #f6f8fc;
            border: 0.75pt dashed #cbd5e1;
            border-radius: 4pt;
            padding: 30pt 12pt;
            text-align: center;
            font-size: 8pt;
            color: #566175;
        }

        .difficulty-card {
            background: #ffffff;
            border: 0.75pt solid #cbd5e1;
            border-radius: 5pt;
            padding: 8pt 9pt;
            text-align: center;
            page-break-inside: avoid;
        }

        .error-card {
            background: #f6f8fc;
            border: 0.75pt solid #cbd5e1;
            border-radius: 5pt;
            padding: 7pt 9pt;
            page-break-inside: avoid;
        }

        .action-card {
            background: #ffffff;
            border: 0.75pt solid #cbd5e1;
            border-left: 3pt solid #2f5bea;
            border-radius: 5pt;
            padding: 7pt 10pt;
            margin-bottom: 7pt;
            page-break-inside: avoid;
        }
    </style>
</head>
<body>
    @include('pdf.partials.masthead', [
        'eyebrow' => $tr('eyebrow'),
        'title' => $student->name,
        'metaHtml' => $metaHtml,
        'badgeHtml' => $badgeHtml,
    ])

    @if (! $hasAnyActivity)
        <div class="pdf-band" style="padding: 18pt 16pt; text-align: center;">
            <div style="font-size: 11.5pt; font-weight: 700; color: #10234a; margin-bottom: 5pt;">
                {{ $tr('empty_title') }}
            </div>
            <p style="font-size: 9pt; color: #566175; line-height: 1.5; max-width: 400pt; margin: 0 auto;">
                {{ $tr('empty_body') }}
            </p>
        </div>
    @else
        {{-- ================================================================ --}}
        {{-- PAGE 1: EXECUTIVE OVERVIEW                                       --}}
        {{-- ================================================================ --}}
        <table class="layout" style="margin-bottom: 9pt;">
            <tr>
                <td style="width: 49%; padding-right: 5pt; vertical-align: middle;">
                    <div class="pdf-band" style="margin-bottom: 0; padding: 10pt 12pt;">
                        <div class="pdf-subsection-label">{{ $tr('latest_score_label') }}</div>
                        <div class="progress-hero-score">
                            {{ $fmt($latest['total'] ?? null) }}
                            @if ($latest !== null)
                                <span class="progress-hero-max">/ 1600</span>
                            @endif
                        </div>
                        <div style="font-size: 8.5pt; color: #10234a; margin-bottom: 6pt;">
                            {{ $tr('rw_label') }}: <strong class="text-rw">{{ $latest['rw'] ?? '—' }}</strong>
                            &nbsp;|&nbsp;
                            {{ $tr('math_label') }}: <strong class="text-math">{{ $latest['math'] ?? '—' }}</strong>
                        </div>
                        @if (! empty($adm['hasData']))
                            <div style="border-top: 0.6pt solid #cbd5e1; padding-top: 6pt;">
                                <span class="badge {{ $benchmarkClass }}">{{ $benchmarkHeadline }}</span>
                                <div class="small text-muted" style="margin-top: 3pt;">
                                    {{ $tr('benchmark_detail', ['rw' => $signed($rwMargin), 'math' => $signed($mathMargin)]) }}
                                </div>
                            </div>
                        @endif
                    </div>
                </td>
                <td style="width: 51%; padding-left: 5pt; vertical-align: middle;">
                    <table class="layout">
                        <tr>
                            <td style="padding-bottom: 5pt;">
                                <div class="progress-snapshot-card">
                                    <table class="layout">
                                        <tr>
                                            <td>
                                                <div class="pdf-subsection-label" style="margin-bottom: 1pt;">{{ $tr('kpi_best') }}</div>
                                                <div class="progress-snapshot-val">{{ $fmt($score['best'] ?? null) }}</div>
                                            </td>
                                            <td class="num" style="vertical-align: middle;">
                                                <span class="badge badge-positive">{{ $tr('kpi_best_badge') }}</span>
                                            </td>
                                        </tr>
                                    </table>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <td style="padding-bottom: 5pt;">
                                <div class="progress-snapshot-card">
                                    <table class="layout">
                                        <tr>
                                            <td>
                                                <div class="pdf-subsection-label" style="margin-bottom: 1pt;">{{ $tr('kpi_growth') }}</div>
                                                @php
                                                    $growthVal = $score['growth'] ?? null;
                                                    $growthColor = $growthVal === null ? 'text-muted' : ($growthVal >= 0 ? 'text-positive' : 'text-alert');
                                                    $growthDisplay = $growthVal === null ? $tr('na') : $tr('pts_unit', ['val' => $signed((int) $growthVal)]);
                                                @endphp
                                                <div class="progress-snapshot-val {{ $growthColor }}">{{ $growthDisplay }}</div>
                                            </td>
                                            <td class="num" style="vertical-align: middle;">
                                                @php $plateauRaw = (string) ($score['plateau'] ?? 'Insufficient data'); @endphp
                                                <span class="badge {{ $plateauBadgeClass($plateauRaw) }}">{{ $lookupMap('plateau', $plateauRaw) }}</span>
                                            </td>
                                        </tr>
                                    </table>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <td>
                                <div class="progress-snapshot-card">
                                    <table class="layout">
                                        <tr>
                                            <td>
                                                <div class="pdf-subsection-label" style="margin-bottom: 1pt;">{{ $tr('kpi_recent') }}</div>
                                                <div class="progress-snapshot-val text-rw">{{ $fmt($score['recentAverage'] ?? null) }}</div>
                                            </td>
                                            <td class="num" style="vertical-align: middle;">
                                                <span class="badge badge-rw">{{ $tr('kpi_recent_badge', ['count' => max(1, min(3, $fullTestCount))]) }}</span>
                                            </td>
                                        </tr>
                                    </table>
                                </div>
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>

        {{-- Dual Score Trend Charts --}}
        <div class="pdf-section-title" style="margin-top: 6pt;">{{ $tr('section_overview_trends') }}</div>
        <table class="layout" style="margin-bottom: 9pt;">
            <tr>
                <td style="width: 50%; padding-right: 5pt;">
                    <div class="chart-card">
                        <div class="chart-title">{{ $tr('chart_total_title') }}</div>
                        <div class="chart-legend">
                            <span class="legend-item"><span class="legend-line-solid"></span>{{ $tr('legend_total') }}</span>
                            <span class="legend-item"><span class="legend-line-dashed"></span>{{ $tr('legend_rolling') }}</span>
                            @if (! empty($score['target']) && (int) $score['target'] >= 400 && (int) $score['target'] <= 1600)
                                <span class="legend-item"><span class="legend-line-target"></span>{{ $tr('legend_target', ['score' => $score['target']]) }}</span>
                            @endif
                        </div>
                        @if (! empty($svgTotalTrend))
                            {!! $svgTotalTrend !!}
                        @else
                            <div class="chart-empty-box">{{ $tr('chart_empty') }}</div>
                        @endif
                    </div>
                </td>
                <td style="width: 50%; padding-left: 5pt;">
                    <div class="chart-card">
                        <div class="chart-title">{{ $tr('chart_section_title') }}</div>
                        <div class="chart-legend">
                            <span class="legend-item"><span class="legend-dot-rw"></span>{{ $tr('legend_rw') }}</span>
                            <span class="legend-item"><span class="legend-ring-math"></span>{{ $tr('legend_math') }}</span>
                        </div>
                        @if (! empty($svgSectionTrend))
                            {!! $svgSectionTrend !!}
                        @else
                            <div class="chart-empty-box">{{ $tr('chart_empty') }}</div>
                        @endif
                    </div>
                </td>
            </tr>
        </table>

        {{-- Narrative Summary --}}
        <div class="pdf-section-title" style="margin-top: 6pt;">{{ $tr('section_narrative') }}</div>
        <div class="pdf-callout" style="margin-bottom: 0;">
            {{ $narrativeText }}
        </div>

        {{-- Structured Page 1 break; everything below flows naturally --}}
        <div style="page-break-after: always;"></div>

        {{-- ================================================================ --}}
        {{-- SECTION 2: SCORE CONSISTENCY & TEST HISTORY                      --}}
        {{-- ================================================================ --}}
        <div class="pdf-section-title" style="margin-top: 0;">{{ $tr('section_consistency_history') }}</div>
        @if (count($history) <= 5)
            <table class="layout" style="margin-bottom: 8pt;">
                <tr>
                    <td style="width: 37%; padding-right: 6pt;">
                        <div class="pdf-subsection-label">{{ $tr('consistency_title') }}</div>
                        <table class="pdf-table">
                            <thead>
                                <tr>
                                    <th style="width: 60%;">{{ $tr('metric_col') }}</th>
                                    <th class="num" style="width: 40%;">{{ $tr('value_col') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td>{{ $tr('metric_median') }}</td>
                                    <td class="num bold">{{ $fmt($score['median'] ?? null) }}</td>
                                </tr>
                                <tr>
                                    <td>{{ $tr('metric_range') }}</td>
                                    <td class="num bold">{{ ($score['range'] ?? null) === null ? $tr('na') : $tr('pts_unit', ['val' => $score['range']]) }}</td>
                                </tr>
                                <tr>
                                    <td>{{ count($history) <= 3 ? $tr('metric_three_avg') : $tr('metric_best_three') }}</td>
                                    <td class="num bold">{{ $fmt($score['bestThreeAverage'] ?? null) }}</td>
                                </tr>
                                <tr>
                                    <td>{{ $tr('metric_velocity') }}</td>
                                    <td class="num bold">
                                        @if (($score['velocity'] ?? null) === null)
                                            {{ $tr('na') }}
                                        @else
                                            {{ $tr('pts_per_test', ['val' => ($score['velocity'] >= 0 ? '+' : '') . $score['velocity']]) }}
                                        @endif
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </td>
                    <td style="width: 63%; padding-left: 6pt;">
                        <div class="pdf-subsection-label">{{ $tr('history_title') }}</div>
                        <table class="pdf-table">
                            <thead>
                                <tr>
                                    <th style="width: 19%;">{{ $tr('history_col_date') }}</th>
                                    <th style="width: 45%;">{{ $tr('history_col_test') }}</th>
                                    <th class="num" style="width: 12%;">{{ $tr('history_col_rw') }}</th>
                                    <th class="num" style="width: 12%;">{{ $tr('history_col_math') }}</th>
                                    <th class="num" style="width: 12%;">{{ $tr('history_col_total') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($history as $item)
                                    <tr>
                                        <td>{{ $loc === 'vi' && $item['date'] !== 'Undated' ? rescue(fn () => \Carbon\CarbonImmutable::parse($item['date'])->format('d/m/Y'), $item['date'], false) : $item['date'] }}</td>
                                        <td class="semibold">{{ $item['title'] }}</td>
                                        <td class="num bold text-rw">{{ $item['rw'] }}</td>
                                        <td class="num bold text-math">{{ $item['math'] }}</td>
                                        <td class="num bold">{{ $item['total'] }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="center text-muted" style="padding: 12pt;">{{ $tr('history_empty') }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </td>
                </tr>
            </table>
        @else
            <table class="pdf-kpi-table pdf-kpi-table--4" style="margin-bottom: 8pt;">
                <tr>
                    <td class="pdf-kpi-cell">
                        <span class="pdf-kpi-val">{{ $fmt($score['median'] ?? null) }}</span>
                        <span class="pdf-kpi-lbl">{{ $tr('metric_median') }}</span>
                    </td>
                    <td class="pdf-kpi-gap"></td>
                    <td class="pdf-kpi-cell">
                        <span class="pdf-kpi-val">{{ ($score['range'] ?? null) === null ? $tr('na') : $tr('pts_unit', ['val' => $score['range']]) }}</span>
                        <span class="pdf-kpi-lbl">{{ $tr('metric_range') }}</span>
                    </td>
                    <td class="pdf-kpi-gap"></td>
                    <td class="pdf-kpi-cell">
                        <span class="pdf-kpi-val">{{ $fmt($score['bestThreeAverage'] ?? null) }}</span>
                        <span class="pdf-kpi-lbl">{{ $tr('metric_best_three') }}</span>
                    </td>
                    <td class="pdf-kpi-gap"></td>
                    <td class="pdf-kpi-cell">
                        <span class="pdf-kpi-val">
                            @if (($score['velocity'] ?? null) === null)
                                {{ $tr('na') }}
                            @else
                                {{ $tr('pts_per_test', ['val' => ($score['velocity'] >= 0 ? '+' : '') . $score['velocity']]) }}
                            @endif
                        </span>
                        <span class="pdf-kpi-lbl">{{ $tr('metric_velocity') }}</span>
                    </td>
                </tr>
            </table>

            <div class="pdf-subsection-label">{{ $tr('history_all_title', ['count' => count($history)]) }}</div>
            <table class="pdf-table">
                <thead>
                    <tr>
                        <th class="center" style="width: 7%;">{{ $tr('history_col_num') }}</th>
                        <th style="width: 19%;">{{ $tr('history_col_date') }}</th>
                        <th style="width: 41%;">{{ $tr('history_col_test') }}</th>
                        <th class="num" style="width: 11%;">{{ $tr('history_col_rw') }}</th>
                        <th class="num" style="width: 11%;">{{ $tr('history_col_math') }}</th>
                        <th class="num" style="width: 11%;">{{ $tr('history_col_total') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($history as $item)
                        <tr>
                            <td class="center text-muted">{{ $item['index'] }}</td>
                            <td>{{ $loc === 'vi' && $item['date'] !== 'Undated' ? rescue(fn () => \Carbon\CarbonImmutable::parse($item['date'])->format('d/m/Y'), $item['date'], false) : $item['date'] }}</td>
                            <td class="semibold">{{ $item['title'] }}</td>
                            <td class="num bold text-rw">{{ $item['rw'] }}</td>
                            <td class="num bold text-math">{{ $item['math'] }}</td>
                            <td class="num bold">{{ $item['total'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div class="pdf-callout small text-muted">{{ $tr('history_note') }}</div>
        @endif

        {{-- ================================================================ --}}
        {{-- SECTION 3: DOMAIN MASTERY & QUESTION DIFFICULTY                  --}}
        {{-- ================================================================ --}}
        <div class="pdf-section-title">{{ $tr('section_domain_mastery') }}</div>
        <table class="layout" style="margin-bottom: 8pt;">
            <tr>
                <td style="width: 50%; padding-right: 5pt;">
                    <div class="pdf-card" style="margin-bottom: 0;">
                        <div class="pdf-subsection-label text-rw" style="margin-bottom: 5pt;">{{ $tr('rw_label') }}</div>
                        @if ($rwDomains->isNotEmpty())
                            <table class="layout">
                                @foreach ($rwDomains as $d)
                                    <tr>
                                        <td style="padding: 3pt 0; font-size: 8pt; width: 52%;">{{ $domainLabel((string) $d['domain']) }}</td>
                                        <td style="padding: 3pt 6pt 3pt 0; width: 28%; vertical-align: middle;">
                                            <div class="meter-track" style="margin-top: 0;">
                                                <div class="meter-fill meter-rw" style="width: {{ min(100, max(0, (int) $d['accuracy'])) }}%;"></div>
                                            </div>
                                        </td>
                                        <td class="num bold text-rw" style="padding: 3pt 0; font-size: 8pt; width: 20%;">
                                            {{ $d['accuracy'] }}% <span class="small text-muted" style="font-weight: 400;">({{ $d['correct'] }}/{{ $d['total'] }})</span>
                                        </td>
                                    </tr>
                                @endforeach
                            </table>
                        @else
                            <div class="small text-muted">{{ $tr('domain_no_data') }}</div>
                        @endif
                    </div>
                </td>
                <td style="width: 50%; padding-left: 5pt;">
                    <div class="pdf-card" style="margin-bottom: 0;">
                        <div class="pdf-subsection-label text-math" style="margin-bottom: 5pt;">{{ $tr('math_label') }}</div>
                        @if ($mathDomains->isNotEmpty())
                            <table class="layout">
                                @foreach ($mathDomains as $d)
                                    <tr>
                                        <td style="padding: 3pt 0; font-size: 8pt; width: 52%;">{{ $domainLabel((string) $d['domain']) }}</td>
                                        <td style="padding: 3pt 6pt 3pt 0; width: 28%; vertical-align: middle;">
                                            <div class="meter-track" style="margin-top: 0;">
                                                <div class="meter-fill meter-math" style="width: {{ min(100, max(0, (int) $d['accuracy'])) }}%;"></div>
                                            </div>
                                        </td>
                                        <td class="num bold text-math" style="padding: 3pt 0; font-size: 8pt; width: 20%;">
                                            {{ $d['accuracy'] }}% <span class="small text-muted" style="font-weight: 400;">({{ $d['correct'] }}/{{ $d['total'] }})</span>
                                        </td>
                                    </tr>
                                @endforeach
                            </table>
                        @else
                            <div class="small text-muted">{{ $tr('domain_no_data') }}</div>
                        @endif
                    </div>
                </td>
            </tr>
        </table>

        @php
            $diffCollection = collect($dossier['difficulty'] ?? []);
            $tierCards = [];
            foreach (['easy', 'medium', 'hard'] as $tierKey) {
                $tierItems = $diffCollection->pluck("tiers.{$tierKey}");
                $tTotal = (int) $tierItems->sum('total');
                $tCorrect = (int) $tierItems->sum('correct');
                $tAcc = $tTotal > 0 ? (int) round(($tCorrect / $tTotal) * 100) : 0;
                $tierCards[$tierKey] = [
                    'total' => $tTotal,
                    'correct' => $tCorrect,
                    'acc' => $tAcc,
                    'verdict' => $diffVerdict($tTotal, $tAcc),
                ];
            }
        @endphp
        <table class="layout" style="margin-bottom: 8pt;">
            <tr>
                @foreach (['easy' => 'difficulty_easy', 'medium' => 'difficulty_medium', 'hard' => 'difficulty_hard'] as $tierKey => $labelKey)
                    @php
                        $tc = $tierCards[$tierKey];
                        $padLeft = $tierKey === 'easy' ? '0' : ($tierKey === 'medium' ? '3pt' : '6pt');
                        $padRight = $tierKey === 'hard' ? '0' : ($tierKey === 'medium' ? '3pt' : '6pt');
                    @endphp
                    <td style="width: 33.33%; padding-left: {{ $padLeft }}; padding-right: {{ $padRight }};">
                        <div class="difficulty-card" style="border-top: 2.5pt solid {{ $tc['verdict']['bar'] }};">
                            <div class="pdf-subsection-label">{{ $tr($labelKey) }}</div>
                            <div style="font-size: 16pt; font-weight: 700; margin: 2pt 0;" class="{{ $tc['verdict']['text'] }}">
                                {{ $tc['total'] > 0 ? $tc['acc'] . '%' : '—' }}
                            </div>
                            <div style="margin-bottom: 3pt;">
                                <span class="badge {{ $tc['verdict']['badge'] }}">{{ $tc['verdict']['label'] }}</span>
                            </div>
                            <div class="small text-navy semibold">{{ $tr('difficulty_correct_count', ['correct' => $tc['correct'], 'total' => $tc['total']]) }}</div>
                            <div class="small text-muted" style="margin-top: 1pt;">{{ $tr('difficulty_desc_' . $tierKey) }}</div>
                        </div>
                    </td>
                @endforeach
            </tr>
        </table>

        {{-- ================================================================ --}}
        {{-- SECTION 4: TOP 5 FOCUS SKILLS                                    --}}
        {{-- ================================================================ --}}
        <div style="page-break-inside: avoid;">
            <div class="pdf-section-title">{{ $tr('section_focus_skills') }}</div>
            <table class="pdf-table">
                <thead>
                    <tr>
                        <th style="width: 31%;">{{ $tr('skill_col') }}</th>
                        <th style="width: 14%;">{{ $tr('section_col') }}</th>
                        <th class="num" style="width: 11%;">{{ $tr('accuracy_col') }}</th>
                        <th class="num" style="width: 15%;">{{ $tr('practiced_col') }}</th>
                        <th class="num" style="width: 15%;">{{ $tr('mastery_col') }}</th>
                        <th class="center" style="width: 14%;">{{ $tr('trend_col') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($prioritySkills as $s)
                        @php $isMathSkill = ($s['section'] ?? '') === 'math'; @endphp
                        <tr>
                            <td>
                                <span class="bold">{{ $s['skill'] }}</span><br>
                                <span class="small text-muted">{{ $domainLabel((string) $s['domain']) }}</span>
                            </td>
                            <td>
                                <span class="badge {{ $isMathSkill ? 'badge-math' : 'badge-rw' }}">
                                    {{ $isMathSkill ? $tr('math_label') : $tr('rw_short') }}
                                </span>
                            </td>
                            <td class="num bold {{ $toneClass($s['accuracy']) }}">{{ $s['accuracy'] }}%</td>
                            <td class="num">
                                {{ $s['correct'] }}/{{ $s['total'] }}
                                <span class="small text-muted">({{ $lookupMap('evidence', (string) $s['evidenceLevel']) }})</span>
                            </td>
                            <td class="num {{ $toneClass($s['masteryIndex']) }}">
                                <span class="bold">{{ $s['masteryIndex'] }}</span>
                                <span class="small text-muted">({{ $lookupMap('mastery_band', (string) $s['masteryBand']) }})</span>
                            </td>
                            <td class="center">
                                <span class="badge {{ $trendBadgeClass((string) $s['trend']) }}">{{ $lookupMap('trend', (string) $s['trend']) }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="center text-muted" style="padding: 10pt;">{{ $tr('focus_skills_empty') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
            <div class="pdf-callout small">
                <strong>{{ $tr('mastery_note_label') }}</strong> {{ $tr('mastery_note_body') }}
            </div>
        </div>

        {{-- ================================================================ --}}
        {{-- SECTION 5: SCORE POTENTIAL & REAL PACING HABITS                  --}}
        {{-- ================================================================ --}}
        <div class="pdf-section-title">{{ $tr('section_potential_pacing') }}</div>

        @if (! empty($ptLoss['avoidablePoints']))
            <div class="pdf-band" style="border-left: 3pt solid #166534; padding: 8pt 10pt; margin-bottom: 8pt;">
                <table class="layout">
                    <tr>
                        <td style="width: 25%; text-align: center; border-right: 0.6pt solid #cbd5e1; padding: 2pt 6pt;">
                            <div class="pdf-subsection-label">{{ $tr('bridge_current') }}</div>
                            <div style="font-size: 14pt; font-weight: 700; color: #10234a;">{{ $latest['total'] ?? '—' }}</div>
                        </td>
                        <td style="width: 25%; text-align: center; border-right: 0.6pt solid #cbd5e1; padding: 2pt 6pt;">
                            <div class="pdf-subsection-label text-positive">{{ $tr('bridge_recoverable') }}</div>
                            <div style="font-size: 14pt; font-weight: 700;" class="text-positive">+{{ $ptLoss['avoidablePoints'] }}</div>
                        </td>
                        <td style="width: 25%; text-align: center; border-right: 0.6pt solid #cbd5e1; padding: 2pt 6pt;">
                            <div class="pdf-subsection-label text-rw">{{ $tr('bridge_immediate') }}</div>
                            <div style="font-size: 14pt; font-weight: 700;" class="text-rw">{{ $ptLoss['immediateAttainable'] }}</div>
                        </td>
                        <td style="width: 25%; text-align: center; padding: 2pt 6pt;">
                            <div class="pdf-subsection-label">{{ $tr('bridge_target') }}</div>
                            <div style="font-size: 14pt; font-weight: 700; color: #10234a;">{{ $ptLoss['targetDisplay'] ?? '—' }}</div>
                        </td>
                    </tr>
                </table>
                <div class="small text-positive center semibold" style="margin-top: 5pt;">
                    {{ $tr('bridge_note', ['pts' => $ptLoss['avoidablePoints']]) }}
                </div>
            </div>
        @endif

        @php
            $cats = collect($ptLoss['categories'] ?? []);
            $careless = $cats->firstWhere('type', 'Careless / Rushing Errors');
            $timetrap = $cats->firstWhere('type', 'Time Trap Over-Investment');
            $omitted = $cats->firstWhere('type', 'Unforced Omissions');
        @endphp
        <table class="layout" style="margin-bottom: 8pt;">
            <tr>
                <td style="width: 33.33%; padding-right: 5pt;">
                    <div class="error-card" style="border-left: 3pt solid #991b1b;">
                        <div class="small bold text-navy">{{ $tr('error_careless_title') }}</div>
                        <div style="font-size: 13pt; font-weight: 700; margin: 2pt 0;" class="text-alert">
                            {{ $tr('error_pts_lost', ['pts' => $careless['pointsLost'] ?? 0]) }}
                        </div>
                        <div class="small semibold text-muted">{{ $tr('error_missed_stat', ['count' => $careless['count'] ?? 0, 'per' => $careless['perTest'] ?? 0]) }}</div>
                        <div class="small text-muted" style="margin-top: 2pt;">{{ $tr('error_careless_desc') }}</div>
                    </div>
                </td>
                <td style="width: 33.33%; padding-left: 2.5pt; padding-right: 2.5pt;">
                    <div class="error-card" style="border-left: 3pt solid #92400e;">
                        <div class="small bold text-navy">{{ $tr('error_timetrap_title') }}</div>
                        <div style="font-size: 13pt; font-weight: 700; margin: 2pt 0;" class="text-caution">
                            {{ $tr('error_pts_lost', ['pts' => $timetrap['pointsLost'] ?? 0]) }}
                        </div>
                        <div class="small semibold text-muted">{{ $tr('error_missed_stat', ['count' => $timetrap['count'] ?? 0, 'per' => $timetrap['perTest'] ?? 0]) }}</div>
                        <div class="small text-muted" style="margin-top: 2pt;">{{ $tr('error_timetrap_desc') }}</div>
                    </div>
                </td>
                <td style="width: 33.33%; padding-left: 5pt;">
                    <div class="error-card" style="border-left: 3pt solid #566175;">
                        <div class="small bold text-navy">{{ $tr('error_omitted_title') }}</div>
                        <div style="font-size: 13pt; font-weight: 700; margin: 2pt 0;" class="text-muted">
                            {{ $tr('error_pts_lost', ['pts' => $omitted['pointsLost'] ?? 0]) }}
                        </div>
                        <div class="small semibold text-muted">{{ $tr('error_missed_stat', ['count' => $omitted['count'] ?? 0, 'per' => $omitted['perTest'] ?? 0]) }}</div>
                        <div class="small text-muted" style="margin-top: 2pt;">{{ $tr('error_omitted_desc') }}</div>
                    </div>
                </td>
            </tr>
        </table>

        {{-- Real Pacing & Habits (from $dossier['pacingSummaries'], $dossier['timeMatrix'], habit counts) --}}
        @php
            $pacingRows = $dossier['pacingSummaries'] ?? [];
            $timeMatrix = $dossier['timeMatrix'] ?? [];
            $rwCorrectAvg = (int) ($timeMatrix['reading_and_writing']['correctAvg'] ?? 0);
            $rwIncorrectAvg = (int) ($timeMatrix['reading_and_writing']['incorrectAvg'] ?? 0);
            $mathCorrectAvg = (int) ($timeMatrix['math']['correctAvg'] ?? 0);
            $mathIncorrectAvg = (int) ($timeMatrix['math']['incorrectAvg'] ?? 0);
        @endphp
        <table class="layout" style="margin-bottom: 8pt;">
            <tr>
                <td style="width: 50%; padding-right: 5pt;">
                    <div class="pdf-card" style="margin-bottom: 0;">
                        <div class="pdf-subsection-label" style="margin-bottom: 5pt;">{{ $tr('pacing_by_difficulty_title') }}</div>
                        @if (count($pacingRows) > 0)
                            <table class="pdf-table" style="margin-bottom: 0;">
                                <thead>
                                    <tr>
                                        <th style="width: 30%;">{{ $tr('pacing_col_difficulty') }}</th>
                                        <th class="num" style="width: 22%;">{{ $tr('pacing_col_avg') }}</th>
                                        <th class="num" style="width: 22%;">{{ $tr('pacing_col_expected') }}</th>
                                        <th class="center" style="width: 26%;">{{ $tr('pacing_col_status') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($pacingRows as $p)
                                        @php
                                            $paceVal = (string) ($p['pace'] ?? 'On pace');
                                            $paceBadge = $paceVal === 'Slow' ? 'badge-alert' : ($paceVal === 'Fast' ? 'badge-caution' : 'badge-positive');
                                            $diffKey = (string) ($p['difficulty'] ?? 'unknown');
                                        @endphp
                                        <tr>
                                            <td class="semibold">{{ $lookupMap('difficulty_short', $diffKey) }}</td>
                                            <td class="num bold">{{ $p['avgTimeSpent'] }}s</td>
                                            <td class="num text-muted">{{ $p['avgExpectedTime'] }}s</td>
                                            <td class="center"><span class="badge {{ $paceBadge }}">{{ $lookupMap('pace', $paceVal) }}</span></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @else
                            <div class="small text-muted">{{ $tr('pacing_no_data') }}</div>
                        @endif
                    </div>
                </td>
                <td style="width: 50%; padding-left: 5pt;">
                    <div class="pdf-card" style="margin-bottom: 0;">
                        <div class="pdf-subsection-label" style="margin-bottom: 5pt;">{{ $tr('time_matrix_title') }}</div>
                        <table class="pdf-table" style="margin-bottom: 7pt;">
                            <thead>
                                <tr>
                                    <th style="width: 44%;">{{ $tr('section_col') }}</th>
                                    <th class="num" style="width: 28%;">{{ $tr('time_matrix_correct') }}</th>
                                    <th class="num" style="width: 28%;">{{ $tr('time_matrix_incorrect') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td class="semibold text-rw">{{ $tr('rw_label') }}</td>
                                    <td class="num bold">{{ $rwCorrectAvg > 0 ? $rwCorrectAvg . 's' : '—' }}</td>
                                    <td class="num bold">{{ $rwIncorrectAvg > 0 ? $rwIncorrectAvg . 's' : '—' }}</td>
                                </tr>
                                <tr>
                                    <td class="semibold text-math">{{ $tr('math_label') }}</td>
                                    <td class="num bold">{{ $mathCorrectAvg > 0 ? $mathCorrectAvg . 's' : '—' }}</td>
                                    <td class="num bold">{{ $mathIncorrectAvg > 0 ? $mathIncorrectAvg . 's' : '—' }}</td>
                                </tr>
                            </tbody>
                        </table>

                        <table class="layout">
                            <tr>
                                <td style="width: 33.33%; padding-right: 3pt;">
                                    <div class="pdf-card-soft center" style="padding: 5pt 4pt;">
                                        <div style="font-size: 11.5pt; font-weight: 700; color: #10234a;">{{ (int) ($dossier['skippedCount'] ?? 0) }}</div>
                                        <div class="small text-muted">{{ $tr('habit_skipped') }}</div>
                                    </div>
                                </td>
                                <td style="width: 33.33%; padding-left: 1.5pt; padding-right: 1.5pt;">
                                    <div class="pdf-card-soft center" style="padding: 5pt 4pt;">
                                        <div style="font-size: 11.5pt; font-weight: 700;" class="text-caution">{{ (int) ($dossier['stuckCount'] ?? 0) }}</div>
                                        <div class="small text-muted">{{ $tr('habit_stuck') }}</div>
                                    </div>
                                </td>
                                <td style="width: 33.33%; padding-left: 3pt;">
                                    <div class="pdf-card-soft center" style="padding: 5pt 4pt;">
                                        <div style="font-size: 11.5pt; font-weight: 700;" class="text-rw">{{ (int) ($dossier['rushedCount'] ?? 0) }}</div>
                                        <div class="small text-muted">{{ $tr('habit_rushed') }}</div>
                                    </div>
                                </td>
                            </tr>
                        </table>
                    </div>
                </td>
            </tr>
        </table>

        {{-- ================================================================ --}}
        {{-- SECTION 6: ACTION PLAN & NEXT STEPS                              --}}
        {{-- ================================================================ --}}
        <div class="pdf-section-title">{{ $tr('section_action_plan') }}</div>
        @forelse (array_slice($dossier['prescriptions'] ?? [], 0, 3) as $r)
            @php
                $skillKey = (string) ($r['skillKey'] ?? '');
                $isMathRx = ($r['section'] ?? '') === 'math';
                $rx = is_array($prescriptionTemplates[$skillKey] ?? null)
                    ? $prescriptionTemplates[$skillKey]
                    : ($isMathRx ? $prescriptionTemplates['default_math'] : $prescriptionTemplates['default_rw']);
            @endphp
            <div class="action-card" style="border-left-color: {{ $isMathRx ? '#9a3412' : '#2f5bea' }};">
                <div style="margin-bottom: 3pt;">
                    <span class="bold text-navy" style="font-size: 9pt;">{{ $r['skill'] }}</span>
                    &nbsp;&bull;&nbsp;
                    <span class="bold {{ $toneClass($r['accuracy']) }}">{{ $tr('action_accuracy_meta', ['accuracy' => $r['accuracy'], 'total' => $r['total']]) }}</span>
                </div>
                <div style="font-size: 8.2pt; color: #10234a; line-height: 1.45;">
                    <strong class="text-rw">{{ $tr('action_objective') }}</strong> {{ $rx['objective'] }}<br>
                    <strong class="text-caution">{{ $tr('action_practice') }}</strong> {{ $rx['practice'] }}
                    &nbsp;|&nbsp;
                    <strong class="text-positive">{{ $tr('action_target') }}</strong> {{ $rx['success'] }}
                </div>
            </div>
        @empty
            <div class="pdf-callout text-muted center">{{ $tr('action_empty') }}</div>
        @endforelse
    @endif
</body>
</html>
