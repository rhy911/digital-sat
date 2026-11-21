<?php

namespace App\Support;

use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdfDocument;
use Carbon\CarbonInterface;
use DirectoryIterator;
use Dompdf\Canvas;
use Dompdf\FontMetrics;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class PdfDocument
{
    private static ?string $cachedLogoDataUri = null;

    /** @var array<string, string>|null */
    private static ?array $cachedFontUris = null;

    /**
     * Shared brand logo, font file:// URIs, and layout parameters for PDF views.
     * Safe fallback when Blade views are rendered directly in unit/feature tests.
     *
     * @return array{
     *     pdfOrientation: 'portrait'|'landscape',
     *     pdfLocale: 'en'|'vi',
     *     pdfLogoDataUri: string|null,
     *     pdfFonts: array<string, string>
     * }
     */
    public static function sharedViewData(string $orientation = 'portrait', string $locale = 'en'): array
    {
        return [
            'pdfOrientation' => $orientation === 'landscape' ? 'landscape' : 'portrait',
            'pdfLocale' => $locale === 'vi' ? 'vi' : 'en',
            'pdfLogoDataUri' => self::logoDataUri(),
            'pdfFonts' => self::fontUris(),
        ];
    }

    /**
     * Render a Blade view as a branded A4 DomPDF document with dynamic running headers and footers.
     *
     * @param  array<string, mixed>  $data
     */
    public static function render(
        string $view,
        array $data,
        string $orientation = 'portrait',
        string $docTitle = 'DFET SAT Report',
        string $docSubject = '',
        string $locale = 'en',
        ?CarbonInterface $generatedAt = null
    ): DomPdfDocument {
        $fontDir = (string) config('dompdf.options.font_dir', storage_path('fonts'));
        File::ensureDirectoryExists($fontDir);

        $configuredTempDir = (string) config('dompdf.options.temp_dir', storage_path('app/temp/dompdf'));
        $tempDir = self::resolveWritableTempDir($configuredTempDir);
        self::pruneStaleTempFiles(null, $tempDir);

        $normalizedOrientation = $orientation === 'landscape' ? 'landscape' : 'portrait';
        $normalizedLocale = $locale === 'vi' ? 'vi' : 'en';
        $timestamp = $generatedAt ?? now();

        $merged = array_merge(
            self::sharedViewData($normalizedOrientation, $normalizedLocale),
            $data
        );

        $pdf = Pdf::loadView($view, $merged);
        if ($tempDir !== $configuredTempDir) {
            $pdf->setOptions(['temp_dir' => $tempDir], true);
        }
        $pdf->setPaper('a4', $normalizedOrientation);
        $pdf->render();

        $dateLabel = $normalizedLocale === 'vi'
            ? $timestamp->format('d/m/Y')
            : $timestamp->format('M j, Y');

        $cleanTitle = trim($docTitle) !== '' ? trim($docTitle) : 'DFET SAT';
        $cleanSubject = trim($docSubject);

        $pdf->getDomPDF()->getCanvas()->page_script(
            function (int $pageNumber, int $pageCount, Canvas $canvas, FontMetrics $fontMetrics) use (
                $cleanTitle,
                $cleanSubject,
                $dateLabel,
                $normalizedLocale
            ): void {
                $width = (float) $canvas->get_width();
                $height = (float) $canvas->get_height();
                $marginX = 32.0;
                $size = 7.5;

                $regularFont = $fontMetrics->getFont('Plus Jakarta Sans', 'normal')
                    ?: $fontMetrics->getFont('DejaVu Sans', 'normal')
                    ?: 'Helvetica';
                $boldFont = $fontMetrics->getFont('Plus Jakarta Sans', 'bold')
                    ?: $fontMetrics->getFont('DejaVu Sans', 'bold')
                    ?: $regularFont;

                $navy = [0.063, 0.137, 0.290];   // #10234A
                $slate = [0.337, 0.380, 0.459];  // #566175
                $rule = [0.796, 0.835, 0.882];   // #CBD5E1

                // Running footer on every page
                $footerLineY = $height - 32.0;
                $footerTextY = $height - 24.0;
                $canvas->line($marginX, $footerLineY, $width - $marginX, $footerLineY, $rule, 0.6);

                $footerLeft = "DFET SAT  ·  {$cleanTitle}";
                $canvas->text($marginX, $footerTextY, $footerLeft, $regularFont, $size, $slate);

                $footerRight = $normalizedLocale === 'vi'
                    ? "Xuất ngày {$dateLabel}  ·  Trang {$pageNumber} / {$pageCount}"
                    : "Generated {$dateLabel}  ·  Page {$pageNumber} of {$pageCount}";
                $rightWidth = (float) $canvas->get_text_width($footerRight, $regularFont, $size);
                $canvas->text($width - $marginX - $rightWidth, $footerTextY, $footerRight, $regularFont, $size, $slate);

                // Subtle 1-line continuation header on pages 2+
                if ($pageNumber > 1) {
                    $headerTextY = 17.0;
                    $headerLineY = 29.0;

                    $brand = 'DFET SAT';
                    $canvas->text($marginX, $headerTextY, $brand, $boldFont, $size, $navy);
                    $brandWidth = (float) $canvas->get_text_width($brand, $boldFont, $size);

                    $titleSuffix = "  ·  {$cleanTitle}";
                    $canvas->text($marginX + $brandWidth, $headerTextY, $titleSuffix, $regularFont, $size, $slate);
                    $leftWidth = $brandWidth + (float) $canvas->get_text_width($titleSuffix, $regularFont, $size);

                    if ($cleanSubject !== '') {
                        $maxSubjectWidth = max(60.0, ($width - ($marginX * 2.0)) - $leftWidth - 20.0);
                        $subjectText = self::fitTextWidth($cleanSubject, $canvas, $regularFont, $size, $maxSubjectWidth);
                        $subjectWidth = (float) $canvas->get_text_width($subjectText, $regularFont, $size);
                        $canvas->text($width - $marginX - $subjectWidth, $headerTextY, $subjectText, $regularFont, $size, $slate);
                    }

                    $canvas->line($marginX, $headerLineY, $width - $marginX, $headerLineY, $rule, 0.6);
                }
            }
        );

        return $pdf;
    }

    /**
     * Delete stale temporary PDF export scratch files older than the configured TTL.
     * Refuses to touch any directory outside storage_path() or the DomPDF font cache.
     */
    public static function pruneStaleTempFiles(?int $olderThanMinutes = null, ?string $directory = null): int
    {
        $ttlMinutes = $olderThanMinutes !== null
            ? max(0, $olderThanMinutes)
            : max(1, (int) config('dompdf.temp_ttl_minutes', 60));

        $target = $directory ?? (string) config('dompdf.options.temp_dir', storage_path('app/temp/dompdf'));
        $realStorage = realpath(storage_path());
        $realTarget = realpath($target);
        if ($realStorage === false || $realTarget === false || ! is_dir($realTarget)) {
            return 0;
        }

        $storagePrefix = rtrim($realStorage, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        if (! str_starts_with($realTarget, $storagePrefix)) {
            return 0;
        }

        $protectedDirs = array_filter([
            realpath((string) config('dompdf.options.font_dir', storage_path('fonts'))),
            realpath((string) config('dompdf.options.font_cache', storage_path('fonts'))),
        ]);
        if (in_array($realTarget, $protectedDirs, true)) {
            return 0;
        }

        $cutoff = time() - ($ttlMinutes * 60);
        $deleted = 0;

        foreach (new DirectoryIterator($realTarget) as $entry) {
            if (! $entry->isFile() || $entry->isLink() || $entry->getFilename() === '.gitignore') {
                continue;
            }

            if ($entry->getMTime() <= $cutoff && @unlink($entry->getPathname())) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Suppress synthetic or blank guest emails in exported PDF metadata.
     */
    public static function displayEmail(?User $user): ?string
    {
        if ($user === null || $user->is_guest || blank($user->email)) {
            return null;
        }

        return (string) $user->email;
    }

    /**
     * Clean a question stem for print tables and wrap glyphs absent from Plus Jakarta Sans in DejaVu Sans.
     */
    public static function formatMathSnippet(?string $raw, int $limit = 160): string
    {
        if (blank($raw)) {
            return '—';
        }

        $text = strip_tags((string) $raw);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $replacements = [
            '/\\\\frac\{([^}]+)\}\{([^}]+)\}/' => '$1/$2',
            '/\\\\sqrt\{([^}]+)\}/' => '√($1)',
            '/\\\\sqrt/' => '√',
            '/\\\\cdot/' => '·',
            '/\\\\times/' => '×',
            '/\\\\leq/' => '≤',
            '/\\\\geq/' => '≥',
            '/\\\\le/' => '≤',
            '/\\\\ge/' => '≥',
            '/\\\\neq/' => '≠',
            '/\\\\approx/' => '≈',
            '/\\\\pm/' => '±',
            '/\\\\pi/' => 'π',
            '/\\\\theta/' => 'θ',
            '/\\\\alpha/' => 'α',
            '/\\\\beta/' => 'β',
            '/\\\\Delta/' => 'Δ',
            '/\\\\angle/' => '∠',
            '/\\\\perp/' => '⊥',
            '/\\\\parallel/' => '∥',
            '/\\\\degree/' => '°',
            '/\\\\(sin|cos|tan|sec|csc|cot|log|ln)\b/' => '$1',
            '/\^2/' => '²',
            '/\^3/' => '³',
            '/\^0/' => '⁰',
            '/\^1/' => '¹',
            '/\$\$(.*?)\$\$/s' => '$1',
            '/\$([^\$]+)\$/' => '$1',
            '/\\\\\((.*?)\\\\\)/s' => '$1',
            '/\\\\\[(.*?)\\\\\]/s' => '$1',
            '/\s+/' => ' ',
        ];

        $cleaned = preg_replace(array_keys($replacements), array_values($replacements), $text);
        $normalized = trim($cleaned ?? '');
        if ($normalized === '') {
            return '—';
        }

        $limited = Str::limit($normalized, $limit);
        $escaped = e($limited);

        return preg_replace('/[θαβ∠⊥∥]/u', '<span class="pdf-math-glyph">$0</span>', $escaped) ?? $escaped;
    }

    private static function fitTextWidth(
        string $text,
        Canvas $canvas,
        string $font,
        float $size,
        float $maxWidth
    ): string {
        if ((float) $canvas->get_text_width($text, $font, $size) <= $maxWidth) {
            return $text;
        }

        $trimmed = $text;
        while (mb_strlen($trimmed) > 4) {
            $trimmed = mb_substr($trimmed, 0, mb_strlen($trimmed) - 1);
            $candidate = rtrim($trimmed).'…';
            if ((float) $canvas->get_text_width($candidate, $font, $size) <= $maxWidth) {
                return $candidate;
            }
        }

        return '…';
    }

    private static function logoDataUri(): ?string
    {
        if (self::$cachedLogoDataUri !== null) {
            return self::$cachedLogoDataUri !== '' ? self::$cachedLogoDataUri : null;
        }

        $logoPath = public_path('brand/logo-horizontal.png');
        if (! is_file($logoPath)) {
            self::$cachedLogoDataUri = '';

            return null;
        }

        $contents = file_get_contents($logoPath);
        if ($contents === false) {
            self::$cachedLogoDataUri = '';

            return null;
        }

        return self::$cachedLogoDataUri = 'data:image/png;base64,'.base64_encode($contents);
    }

    /**
     * @return array<string, string>
     */
    private static function fontUris(): array
    {
        if (self::$cachedFontUris !== null) {
            return self::$cachedFontUris;
        }

        $files = [
            'regular' => 'PlusJakartaSans-Regular.ttf',
            'medium' => 'PlusJakartaSans-Medium.ttf',
            'semibold' => 'PlusJakartaSans-SemiBold.ttf',
            'bold' => 'PlusJakartaSans-Bold.ttf',
            'italic' => 'PlusJakartaSans-Italic.ttf',
        ];

        $uris = [];
        foreach ($files as $weight => $filename) {
            $path = resource_path("fonts/plus-jakarta-sans/{$filename}");
            if (is_file($path)) {
                $real = realpath($path) ?: $path;
                $uris[$weight] = 'file://'.str_replace('\\', '/', $real);
            }
        }

        return self::$cachedFontUris = $uris;
    }

    private static function resolveWritableTempDir(string $configured): string
    {
        $fallback = storage_path('app/temp/dompdf');

        foreach (array_unique(array_filter([$configured, $fallback])) as $candidate) {
            if (self::isWritableTempDir($candidate)) {
                return $candidate;
            }
        }

        File::ensureDirectoryExists($fallback);

        return $fallback;
    }

    private static function isWritableTempDir(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        if (! is_dir($path) && ! @mkdir($path, 0755, true) && ! is_dir($path)) {
            return false;
        }

        $probe = @tempnam($path, 'pdf_');
        if ($probe === false) {
            return false;
        }

        // tempnam() silently falls back to the OS temp dir if $path is not writable; verify it wrote inside $path.
        $realDir = realpath($path);
        $realProbeDir = realpath(dirname($probe));
        @unlink($probe);

        return $realDir !== false && $realProbeDir === $realDir;
    }
}
