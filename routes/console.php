<?php

use App\Support\PdfDocument;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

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
