<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\ProgressPdfChartService;
use App\Support\PdfDocument;
use Tests\TestCase;

class PdfDocumentTest extends TestCase
{
    public function test_display_email_hides_guest_and_blank_emails(): void
    {
        $guest = new User(['name' => 'Guest Candidate', 'email' => 'guest_abc@guest.local', 'is_guest' => true]);
        $blank = new User(['name' => 'No Email', 'email' => '', 'is_guest' => false]);
        $regular = new User(['name' => 'Regular Student', 'email' => 'student@example.com', 'is_guest' => false]);

        $this->assertNull(PdfDocument::displayEmail(null));
        $this->assertNull(PdfDocument::displayEmail($guest));
        $this->assertNull(PdfDocument::displayEmail($blank));
        $this->assertSame('student@example.com', PdfDocument::displayEmail($regular));
    }

    public function test_format_math_snippet_converts_latex_and_wraps_only_unsupported_glyphs(): void
    {
        $formatted = PdfDocument::formatMathSnippet(
            '<p>If \\sqrt{x^2 + 9} = 5 and \\sin(\\theta) \\leq \\frac{3}{5}, find 2\\pi &lt; 7.</p>'
        );

        $this->assertStringContainsString('√(x² + 9) = 5', $formatted);
        $this->assertStringContainsString('sin(<span class="pdf-math-glyph">θ</span>)', $formatted);
        $this->assertStringContainsString('≤ 3/5', $formatted);
        $this->assertStringContainsString('2π &lt; 7.', $formatted);
        // Supported glyphs must not be wrapped in fallback spans
        $this->assertStringNotContainsString('<span class="pdf-math-glyph">√</span>', $formatted);
        $this->assertStringNotContainsString('<span class="pdf-math-glyph">≤</span>', $formatted);
        $this->assertSame('—', PdfDocument::formatMathSnippet('   '));
    }

    public function test_progress_pdf_chart_service_renders_target_line_vi_ascii_dates_and_empty_state(): void
    {
        $service = new ProgressPdfChartService;

        $emptyCharts = $service->forDossier(['history' => [], 'score' => ['target' => 1400]], 'vi');
        $this->assertSame('', $emptyCharts['svgTotalTrend']);
        $this->assertSame('', $emptyCharts['svgSectionTrend']);

        $emptyImg = $service->renderDossierLineChartSvg([], [], 400, 1600);
        $this->assertStringStartsWith('<img src="data:image/svg+xml;base64,', $emptyImg);

        $charts = $service->forDossier([
            'history' => [
                ['index' => 1, 'date' => 'Nov 5, 2026', 'shortDate' => 'Nov 5', 'total' => 1220, 'rw' => 600, 'math' => 620, 'rollingAverage' => 1220],
                ['index' => 2, 'date' => 'Nov 19, 2026', 'shortDate' => 'Nov 19', 'total' => 1360, 'rw' => 670, 'math' => 690, 'rollingAverage' => 1290],
            ],
            'score' => ['target' => 1450],
        ], 'vi');

        $this->assertStringStartsWith('<img src="data:image/svg+xml;base64,', $charts['svgTotalTrend']);
        $this->assertStringStartsWith('<img src="data:image/svg+xml;base64,', $charts['svgSectionTrend']);

        preg_match('/base64,([^"]+)"/', $charts['svgTotalTrend'], $totalMatches);
        $totalSvg = base64_decode($totalMatches[1] ?? '', true);
        $this->assertIsString($totalSvg);
        $this->assertStringContainsString('#166534', $totalSvg);
        $this->assertStringContainsString('1450', $totalSvg);
        $this->assertStringContainsString('05/11', $totalSvg);
        $this->assertStringContainsString('19/11', $totalSvg);
    }

    public function test_render_uses_writable_storage_temp_dir_and_falls_back_when_configured_temp_dir_is_invalid(): void
    {
        $expectedTempDir = storage_path('app/temp/dompdf');
        $this->assertSame($expectedTempDir, config('dompdf.options.temp_dir'));

        $originalTempDir = config('dompdf.options.temp_dir');
        // A path beneath an existing file cannot be created as a directory on Windows or Linux.
        config(['dompdf.options.temp_dir' => __FILE__.DIRECTORY_SEPARATOR.'nonexistent_dompdf_tmp_dir']);

        try {
            $pdf = PdfDocument::render('pdf.progress-report', [
                'student' => new User(['name' => 'Temp Dir Student', 'email' => 'student@example.com']),
                'dossier' => [],
                'svgTotalTrend' => '',
                'svgSectionTrend' => '',
                'locale' => 'en',
            ]);

            $this->assertSame($expectedTempDir, $pdf->getDomPDF()->getOptions()->getTempDir());

            $bytes = $pdf->output();
            $this->assertStringStartsWith('%PDF-', $bytes);
            $this->assertStringContainsString('PlusJakartaSans', $bytes);
        } finally {
            config(['dompdf.options.temp_dir' => $originalTempDir]);
        }
    }

    public function test_prune_stale_temp_files_deletes_only_expired_files_inside_storage(): void
    {
        $tempDir = storage_path('app/temp/dompdf-prune-test-'.uniqid('', true));
        mkdir($tempDir, 0755, true);

        $oldFile = $tempDir.DIRECTORY_SEPARATOR.'cpdf_subset_old.tmp';
        $freshFile = $tempDir.DIRECTORY_SEPARATOR.'cpdf_subset_fresh.tmp';
        $gitignore = $tempDir.DIRECTORY_SEPARATOR.'.gitignore';

        file_put_contents($oldFile, 'stale');
        file_put_contents($freshFile, 'fresh');
        file_put_contents($gitignore, "*\n!.gitignore\n");

        touch($oldFile, time() - 7200);
        touch($freshFile, time());
        touch($gitignore, time() - 7200);

        try {
            $deleted = PdfDocument::pruneStaleTempFiles(60, $tempDir);

            $this->assertSame(1, $deleted);
            $this->assertFileDoesNotExist($oldFile);
            $this->assertFileExists($freshFile);
            $this->assertFileExists($gitignore);

            $this->assertSame(0, PdfDocument::pruneStaleTempFiles(0, base_path('bootstrap')));
            $this->assertSame(0, PdfDocument::pruneStaleTempFiles(0, storage_path('fonts')));
        } finally {
            @unlink($oldFile);
            @unlink($freshFile);
            @unlink($gitignore);
            @rmdir($tempDir);
        }
    }
}
