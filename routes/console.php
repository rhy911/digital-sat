<?php

use App\Support\PdfDocument;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('blog-media:prune {--dry-run : Count eligible files without deleting them}', function (): int {
    $result = \App\Models\BlogMedia::prune((bool) $this->option('dry-run'));
    $label = $this->option('dry-run') ? 'Eligible' : 'Deleted';
    $this->info("{$label}: {$result['deleted']}; failed: {$result['failed']}.");

    return $result['failed'] > 0 ? 1 : 0;
})->purpose('Remove expired uploads and detached Blog images');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('pdf:prune-temp {--minutes= : Delete temporary PDF export files older than this many minutes}', function (): int {
    $minutesOption = $this->option('minutes');
    $minutes = null;

    if ($minutesOption !== null && $minutesOption !== '') {
        if (! is_numeric($minutesOption) || (int) $minutesOption < 0) {
            $this->error('The --minutes option must be a non-negative integer.');

            return 1;
        }

        $minutes = (int) $minutesOption;
    }

    $deleted = PdfDocument::pruneStaleTempFiles($minutes);
    $this->info("Pruned {$deleted} stale temporary PDF export file(s).");

    return 0;
})->purpose('Delete stale temporary PDF export files past their retention window');
