<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Throwable;

class ProgressPdfChartService
{
    /**
     * Generate canonical SVG trend chart widgets for PDF reports from a dossier.
     *
     * @param  array<string, mixed>  $dossier
     * @return array{svgTotalTrend: string, svgSectionTrend: string}
     */
    public function forDossier(array $dossier, string $locale = 'en'): array
    {
        $history = $dossier['history'] ?? [];
        if ($history === []) {
            return [
                'svgTotalTrend' => '',
                'svgSectionTrend' => '',
            ];
        }

        $targetRaw = $dossier['score']['target'] ?? null;
        $targetScore = is_numeric($targetRaw) ? (int) $targetRaw : null;

        return [
            'svgTotalTrend' => $this->renderDossierLineChartSvg(
                $history,
                [
                    'total' => [
                        'label' => 'Total SAT',
                        'color' => '#10234A',
                        'values' => array_column($history, 'total'),
                        'dashed' => false,
                        'ring' => false,
                        'showValues' => true,
                    ],
                    'rolling' => [
                        'label' => '3-Test Avg',
                        'color' => '#2F5BEA',
                        'values' => array_column($history, 'rollingAverage'),
                        'dashed' => true,
                        'ring' => false,
                        'showValues' => false,
                    ],
                ],
                400,
                1600,
                320,
                142,
                $locale,
                $targetScore
            ),
            'svgSectionTrend' => $this->renderDossierLineChartSvg(
                $history,
                [
                    'rw' => [
                        'label' => 'RW Section',
                        'color' => '#2F5BEA',
                        'values' => array_column($history, 'rw'),
                        'dashed' => false,
                        'ring' => false,
                        'showValues' => false,
                    ],
                    'math' => [
                        'label' => 'Math Section',
                        'color' => '#9A3412',
                        'values' => array_column($history, 'math'),
                        'dashed' => false,
                        'ring' => true,
                        'showValues' => false,
                    ],
                ],
                200,
                800,
                320,
                142,
                $locale,
                null
            ),
        ];
    }

    /**
     * Compact multi-series line chart used by the longitudinal dossier.
     * Keep SVG <text> strictly ASCII digits/dates because DomPDF's php-svg-lib
     * only renders Base-14 AFM fonts inside SVG canvases.
     *
     * @param  list<array<string, mixed>>  $history
     * @param  array<string, array{label:string,color:string,values:list<int|float>,dashed?:bool,ring?:bool,showValues?:bool}>  $series
     */
    public function renderDossierLineChartSvg(
        array $history,
        array $series,
        int $min,
        int $max,
        int $width = 320,
        int $height = 142,
        string $locale = 'en',
        ?int $targetScore = null
    ): string {
        if ($history === [] || $series === []) {
            return $this->renderEmptyChartSvg($width, $height, 'No comparable score history available.');
        }

        $isCompact = $width < 360;
        $left = $isCompact ? 30 : 34;
        $right = $isCompact ? 14 : 16;
        $top = 14;
        $bottom = 20;
        $plotW = $width - $left - $right;
        $plotH = $height - $top - $bottom;
        $count = count($history);
        $range = max(1, $max - $min);
        $ticks = 4;

        $svg = [sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" width="%d" height="%d" style="font-family:Helvetica,Arial,sans-serif;">',
            $width,
            $height,
            $width,
            $height
        )];
        $svg[] = sprintf(
            '<rect x="0.5" y="0.5" width="%d" height="%d" rx="4" fill="#ffffff" stroke="#e2e8f0" stroke-width="1"/>',
            $width - 1,
            $height - 1
        );

        for ($i = 0; $i <= $ticks; $i++) {
            $value = $min + (($max - $min) * $i / $ticks);
            $y = $top + $plotH - (($value - $min) / $range * $plotH);
            $svg[] = sprintf(
                '<line x1="%d" y1="%.1f" x2="%d" y2="%.1f" stroke="#e2e8f0" stroke-width="0.9" stroke-dasharray="2,2"/>',
                $left,
                $y,
                $width - $right,
                $y
            );
            $svg[] = sprintf(
                '<text x="%d" y="%.1f" font-size="7.2" fill="#566175" text-anchor="end">%d</text>',
                $left - 4,
                $y + 2.5,
                (int) round($value)
            );
        }

        // Optional Target Goal reference line (pure ASCII digits inside SVG)
        if ($targetScore !== null && $targetScore >= $min && $targetScore <= $max) {
            $targetY = $top + $plotH - (($targetScore - $min) / $range * $plotH);
            $svg[] = sprintf(
                '<line x1="%d" y1="%.1f" x2="%d" y2="%.1f" stroke="#166534" stroke-width="1.2" stroke-dasharray="3,3"/>',
                $left,
                $targetY,
                $width - $right,
                $targetY
            );
            $labelY = max($top + 8.0, $targetY - 3.0);
            $svg[] = sprintf(
                '<rect x="%d" y="%.1f" width="24" height="9" rx="2" fill="#ffffff" fill-opacity="0.9"/>',
                $left + 2,
                $labelY - 7.5
            );
            $svg[] = sprintf(
                '<text x="%d" y="%.1f" font-size="6.8" font-weight="bold" fill="#166534" text-anchor="start">%d</text>',
                $left + 4,
                $labelY,
                $targetScore
            );
        }

        // Draw secondary / dashed series first so primary Total / RW remain sharp on top
        foreach ($series as $seriesData) {
            $isDashed = (bool) ($seriesData['dashed'] ?? false);
            $isRing = (bool) ($seriesData['ring'] ?? false);
            $showValues = (bool) ($seriesData['showValues'] ?? false);
            $lineWidth = $isDashed ? '1.6' : '2.1';
            $dashAttr = $isDashed ? ' stroke-dasharray="4,3"' : '';
            $points = [];

            foreach ($seriesData['values'] as $index => $value) {
                $x = $count === 1 ? $left + ($plotW / 2) : $left + ($index / ($count - 1) * $plotW);
                $y = $top + $plotH - (($value - $min) / $range * $plotH);
                $points[] = [$x, $y, (int) round($value)];
            }

            if (count($points) > 1) {
                $pointCoords = implode(' ', array_map(fn (array $p): string => sprintf('%.1f,%.1f', $p[0], $p[1]), $points));
                $svg[] = sprintf(
                    '<polyline points="%s" fill="none" stroke="%s" stroke-width="%s"%s stroke-linecap="round" stroke-linejoin="round"/>',
                    $pointCoords,
                    $seriesData['color'],
                    $lineWidth,
                    $dashAttr
                );
            }

            foreach ($points as [$x, $y, $val]) {
                if ($isRing) {
                    $svg[] = sprintf(
                        '<circle cx="%.1f" cy="%.1f" r="2.6" fill="#ffffff" stroke="%s" stroke-width="1.6"/>',
                        $x,
                        $y,
                        $seriesData['color']
                    );
                } else {
                    $radius = $isDashed ? '2.0' : '2.7';
                    $svg[] = sprintf(
                        '<circle cx="%.1f" cy="%.1f" r="%s" fill="%s" stroke="#ffffff" stroke-width="1"/>',
                        $x,
                        $y,
                        $radius,
                        $seriesData['color']
                    );
                }

                if ($showValues && $count <= 6) {
                    $textY = max($top + 8.0, $y - 5.5);
                    $svg[] = sprintf(
                        '<text x="%.1f" y="%.1f" font-size="7" font-weight="bold" fill="#10234A" text-anchor="middle">%d</text>',
                        $x,
                        $textY,
                        $val
                    );
                }
            }
        }

        // X-axis date labels with decimation to avoid overlapping
        $maxLabels = $isCompact ? 4 : 6;
        $step = $count > $maxLabels ? (int) ceil($count / $maxLabels) : 1;
        $renderedIndices = [];
        for ($i = 0; $i < $count; $i += $step) {
            $renderedIndices[] = $i;
        }
        if (! in_array($count - 1, $renderedIndices, true)) {
            if (($count - 1 - end($renderedIndices)) < max(1.0, $step / 2)) {
                array_pop($renderedIndices);
            }
            $renderedIndices[] = $count - 1;
        }

        foreach ($renderedIndices as $index) {
            if (! isset($history[$index])) {
                continue;
            }
            $item = $history[$index];
            $x = $count === 1 ? $left + ($plotW / 2) : $left + ($index / ($count - 1) * $plotW);
            $label = $this->formatAxisDate($item, $locale);
            $svg[] = sprintf(
                '<text x="%.1f" y="%d" font-size="7" fill="#566175" text-anchor="middle">%s</text>',
                $x,
                $height - 5,
                htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
            );
        }

        $svg[] = '</svg>';

        return $this->wrapSvgImage($svg, $width, $height, 'Score trend chart');
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function formatAxisDate(array $item, string $locale): string
    {
        if ($locale === 'vi' && ! empty($item['date']) && $item['date'] !== 'Undated') {
            try {
                return CarbonImmutable::parse((string) $item['date'])->format('d/m');
            } catch (Throwable) {
                // Fall back to sanitized shortDate below.
            }
        }

        $raw = (string) ($item['shortDate'] ?? ('#'.($item['index'] ?? 1)));

        return preg_replace('/[^\x20-\x7E]/', '', $raw) ?: '#';
    }

    private function renderEmptyChartSvg(int $width, int $height, string $message): string
    {
        $svg = [
            sprintf(
                '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" width="%d" height="%d" style="font-family:Helvetica,Arial,sans-serif;">',
                $width,
                $height,
                $width,
                $height
            ),
            sprintf(
                '<rect x="0.5" y="0.5" width="%d" height="%d" rx="4" fill="#f6f8fc" stroke="#cbd5e1" stroke-width="1"/>',
                $width - 1,
                $height - 1
            ),
            sprintf(
                '<text x="%.1f" y="%.1f" font-size="8.5" fill="#566175" text-anchor="middle" font-style="italic">%s</text>',
                $width / 2,
                $height / 2,
                htmlspecialchars($message, ENT_QUOTES, 'UTF-8')
            ),
            '</svg>',
        ];

        return $this->wrapSvgImage($svg, $width, $height, 'Empty score chart');
    }

    /**
     * @param  list<string>  $svgLines
     */
    private function wrapSvgImage(array $svgLines, int $width, int $height, string $alt): string
    {
        return sprintf(
            '<img src="data:image/svg+xml;base64,%s" width="%d" height="%d" style="display:block;width:100%%;height:auto;" alt="%s">',
            base64_encode(implode("\n", $svgLines)),
            $width,
            $height,
            htmlspecialchars($alt, ENT_QUOTES, 'UTF-8')
        );
    }
}
