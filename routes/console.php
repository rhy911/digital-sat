<?php

use App\Support\PdfDocument;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('commerce:process {--dry-run : Report pending work without contacting payOS or changing data}', function (): int {
    if (! config('commerce.enabled')) {
        $this->info('Commerce is disabled.');

        return 0;
    }
    $deliveries = \Illuminate\Support\Facades\DB::table('commerce_deliveries')->whereNull('delivered_at')->where('due_at', '<=', now())->orderBy('updated_at')->orderBy('due_at')->limit(100)->pluck('id');
    $orders = \App\Models\CommerceOrder::where('method', 'payos')->where('status', 'pending')->where('updated_at', '<=', now()->subMinute())->orderBy('updated_at')->limit(30)->get();
    $this->info('Due deliveries: '.$deliveries->count().'; pending payments: '.$orders->count());
    if ($this->option('dry-run')) {
        return 0;
    }
    $commerce = app(\App\Services\CommerceService::class);
    $failed = false;
    foreach ($deliveries as $id) {
        try {
            $commerce->deliver((int) $id);
        } catch (\Throwable $exception) {
            $failed = true;
            \Illuminate\Support\Facades\Log::warning('Commerce delivery failed.', ['delivery_id' => $id, 'exception' => $exception::class]);
        }
    }
    if (config('commerce.payments_enabled')) {
        foreach ($orders as $order) {
            try {
                $commerce->reconcile($order);
                \App\Models\CommerceOrder::whereKey($order->id)->where('status', 'pending')->update(['updated_at' => now()]);
            } catch (\Throwable $exception) {
                $failed = true;
                $order->touch();
                \Illuminate\Support\Facades\Log::warning('Commerce reconciliation failed.', ['order_id' => $order->id, 'exception' => $exception::class]);
            }
        }
    }

    return $failed ? 1 : 0;
})->purpose('Deliver scheduled practice tests and reconcile pending payments');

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
