<?php

namespace Tests\Feature;

use App\Models\Test;
use App\Models\User;
use App\Support\PdfDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ConsoleCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function test_queue_health_command(): void
    {
        $this->artisan('sat:queue-health')
            ->assertExitCode(0);

        $this->artisan('sat:queue-health', ['--json' => true])
            ->assertExitCode(0);
    }

    public function test_classify_full_tests_command(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $test = Test::create([
            'title' => 'Classify Test Target',
            'test_type' => Test::TYPE_FULL,
            'status' => 'active',
            'created_by' => $admin->id,
        ]);

        $this->artisan('sat:classify-full-tests')
            ->expectsOutputToContain('Dry run only.')
            ->assertExitCode(0);

        $this->artisan('sat:classify-full-tests', ['--apply' => true])
            ->expectsOutputToContain('Classification applied.')
            ->assertExitCode(0);
    }

    public function test_recycle_bin_purge_command_dry_run(): void
    {
        $this->artisan('recycle-bin:purge', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run: skipped standard recycle bin deletion.')
            ->assertExitCode(0);

        $this->artisan('recycle-bin:purge', ['--cleanup-superseded-versions' => true, '--dry-run' => true])
            ->assertExitCode(0);
    }

    public function test_public_trial_purge_command_dry_run_and_initialize(): void
    {
        $this->artisan('public-trial:purge', ['--dry-run' => true])
            ->expectsOutputToContain('Expired eligible attempts:')
            ->assertExitCode(0);

        $this->artisan('public-trial:purge', ['--initialize' => true, '--dry-run' => true])
            ->expectsOutputToContain('Legacy eligible attempts to initialize:')
            ->assertExitCode(0);
    }

    public function test_normalize_latex_command_dry_run(): void
    {
        $this->artisan('content:normalize-latex')
            ->assertExitCode(0);
    }

    public function test_audit_score_candidates_command(): void
    {
        $this->artisan('sat:scores-audit')
            ->assertExitCode(0);
    }

    public function test_audit_classroom_access_command(): void
    {
        $this->artisan('classrooms:audit-access')
            ->assertExitCode(0);
    }

    public function test_convert_paused_clocks_and_finalize_expired_commands_dry_run(): void
    {
        $this->artisan('assignments:convert-paused-clocks', ['--dry-run' => true])
            ->assertExitCode(0);

        $this->artisan('assignments:finalize-expired', ['--dry-run' => true])
            ->assertExitCode(0);
    }

    public function test_backfill_families_and_versions_command_dry_run(): void
    {
        $this->artisan('tests:backfill-families-and-versions', ['--dry-run' => true])
            ->assertExitCode(0);
    }

    public function test_audit_sat_form_command(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $test = Test::create([
            'title' => 'Form Audit Target',
            'test_type' => Test::TYPE_FULL,
            'status' => 'draft',
            'created_by' => $admin->id,
        ]);

        $this->artisan('sat:audit-form', ['test' => (string) $test->id, '--json' => true])
            ->assertExitCode(1);
    }

    public function test_rescore_generic_v1_command_dry_run(): void
    {
        $this->artisan('sat:rescore-generic-v1')
            ->assertExitCode(0);
    }

    public function test_backfill_merged_answer_times_command(): void
    {
        $this->artisan('sat:backfill-merged-answer-times')
            ->expectsOutputToContain('Would repair 0 answers across 0 merged attempts.')
            ->assertExitCode(0);

        $this->artisan('sat:backfill-merged-answer-times', ['--apply' => true])
            ->expectsOutputToContain('Repaired 0 answers across 0 merged attempts.')
            ->assertExitCode(0);
    }

    public function test_prepare_public_trial_content_handles_missing_source(): void
    {
        $this->artisan('public-trial:prepare-content')
            ->expectsOutputToContain('The configured active source test was not found.')
            ->assertExitCode(1);
    }

    public function test_pdf_prune_temp_command_prunes_expired_files_and_validates_minutes(): void
    {
        $tempDir = storage_path('app/temp/dompdf');
        File::ensureDirectoryExists($tempDir);
        PdfDocument::pruneStaleTempFiles(0, $tempDir);

        $oldFile = $tempDir.DIRECTORY_SEPARATOR.'cmd_prune_old.tmp';
        $freshFile = $tempDir.DIRECTORY_SEPARATOR.'cmd_prune_fresh.tmp';
        file_put_contents($oldFile, 'stale');
        file_put_contents($freshFile, 'fresh');
        touch($oldFile, time() - 7200);
        touch($freshFile, time());

        try {
            $this->artisan('pdf:prune-temp', ['--minutes' => 60])
                ->expectsOutputToContain('Pruned 1 stale temporary PDF export file(s).')
                ->assertExitCode(0);

            $this->assertFileDoesNotExist($oldFile);
            $this->assertFileExists($freshFile);

            $this->artisan('pdf:prune-temp', ['--minutes' => -1])
                ->assertExitCode(1);
        } finally {
            @unlink($oldFile);
            @unlink($freshFile);
        }
    }
}
