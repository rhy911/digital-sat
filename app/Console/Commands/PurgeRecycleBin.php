<?php

namespace App\Console\Commands;

use App\Services\RecycleBinService;
use Illuminate\Console\Command;

class PurgeRecycleBin extends Command
{
    protected $signature = 'recycle-bin:purge
                            {--cleanup-superseded-versions : Also purge superseded versions older than 7 days}
                            {--skip-superseded-versions : Skip purging superseded versions}
                            {--dry-run : Report what would be purged without deleting}
                            {--limit=50 : Maximum number of superseded versions to evaluate}';

    protected $description = 'Permanently delete soft-deleted content older than the recycle-bin retention period';

    public function handle(RecycleBinService $recycleBin): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun) {
            $result = $recycleBin->purgeExpired();
            $this->info(sprintf(
                'Purged %d recycle-bin item(s); skipped %d item(s) still referenced or blocked.',
                $result['purged'],
                $result['skipped'],
            ));
        } else {
            $this->info('Dry run: skipped standard recycle bin deletion.');
        }

        $shouldCleanupVersions = $this->option('cleanup-superseded-versions')
            || (! $this->option('skip-superseded-versions') && (bool) config('recycle_bin.cleanup_superseded_versions', true));

        if ($shouldCleanupVersions) {
            $versionResult = $recycleBin->cleanupSupersededVersions($dryRun, (int) $this->option('limit'));
            $this->info(sprintf(
                '%s %d superseded version(s); skipped %d version(s) still protected.',
                $dryRun ? 'Would purge' : 'Purged',
                $versionResult['purged'],
                $versionResult['skipped'],
            ));

            if (! empty($versionResult['skipped_reasons'])) {
                foreach ($versionResult['skipped_reasons'] as $item) {
                    $this->line(sprintf('  - Test #%d (%s v%s): %s', $item['test_id'], $item['title'], $item['version'], $item['reason']));
                }
            }
        }

        return self::SUCCESS;
    }
}
