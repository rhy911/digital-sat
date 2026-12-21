<?php

namespace App\Console\Commands;

use App\Models\QuestionReport;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class QueueHealthCommand extends Command
{
    public const HEARTBEAT_CACHE_KEY = 'sat:queue_health_heartbeat';

    protected $signature = 'sat:queue-health {--json : Emit a single JSON line instead of a table}';

    protected $description = 'Snapshot queue depth, oldest job age, recent failures and live submit locks.';

    /**
     * Four cheap COUNTs — safe to run every minute, including during an exam.
     *
     * Worker liveness is measured WITHOUT shelling out: the production host has
     * `shell_exec` disabled, so `pgrep` is not an option. `oldest_pending_age_s`
     * is the better signal anyway — if unreserved jobs are piling up and ageing,
     * nothing is consuming the queue, which is exactly the question worth asking.
     */
    public function handle(): int
    {
        $oldestPending = DB::table('jobs')->whereNull('reserved_at')->min('created_at');
        $lockTtl = (int) config('scoring.lock_ttl', 240);

        $snapshot = [
            'pending' => DB::table('jobs')->whereNull('reserved_at')->count(),
            'reserved' => DB::table('jobs')->whereNotNull('reserved_at')->count(),
            'oldest_pending_age_s' => $oldestPending ? max(0, time() - (int) $oldestPending) : 0,
            'failed_last_hour' => DB::table('failed_jobs')
                ->where('failed_at', '>=', now()->subHour())
                ->count(),
            'failed_last_24h' => DB::table('failed_jobs')
                ->where('failed_at', '>=', now()->subDay())
                ->count(),
            'submit_locks' => $this->submitLockCount(),
            'lock_ttl_s' => $lockTtl,
            'at' => now()->toIso8601String(),
        ];

        Cache::put(self::HEARTBEAT_CACHE_KEY, $snapshot, now()->addHours(24));

        if ($this->option('json')) {
            $this->line((string) json_encode($snapshot));
        } else {
            $this->table(array_keys($snapshot), [array_values($snapshot)]);
        }

        Log::channel('queue')->info('queue_health', $snapshot);

        // A backlog older than the lock TTL means invariant I2 is being violated
        // right now: locks are lapsing before their jobs run, which is how
        // duplicate jobs get dispatched. Non-zero exit makes this usable as an alarm.
        if ($snapshot['oldest_pending_age_s'] > $lockTtl) {
            $this->error("Oldest pending job is {$snapshot['oldest_pending_age_s']}s old, above lock_ttl {$lockTtl}s.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return list<array{label: string, value: string, level: 'ok'|'warning'|'danger', href: ?string}>
     */
    public static function healthStrip(): array
    {
        $cached = Cache::get(self::HEARTBEAT_CACHE_KEY);
        $snap = is_array($cached) && ! empty($cached['at']) ? $cached : [];
        $lockTtl = (int) config('scoring.lock_ttl', 240);

        if ($snap === []) {
            $heartbeatLevel = 'danger';
            $heartbeatValue = 'No heartbeat';
        } else {
            $ageSec = max(0, now()->timestamp - Carbon::parse((string) $snap['at'])->timestamp);
            $heartbeatLevel = $ageSec <= 300 ? 'ok' : ($ageSec <= 900 ? 'warning' : 'danger');
            $heartbeatValue = $ageSec < 60 ? 'Just now' : floor($ageSec / 60).'m ago';
        }

        $pending = isset($snap['pending'])
            ? (int) $snap['pending']
            : DB::table('jobs')->whereNull('reserved_at')->count();
        $oldestAge = isset($snap['oldest_pending_age_s'])
            ? (int) $snap['oldest_pending_age_s']
            : (($oldestCreated = DB::table('jobs')->whereNull('reserved_at')->min('created_at')) ? max(0, time() - (int) $oldestCreated) : 0);
        $queueLevel = $oldestAge <= 60 ? 'ok' : ($oldestAge <= $lockTtl ? 'warning' : 'danger');
        $queueValue = $pending.' pending'.($oldestAge > 0 ? " ({$oldestAge}s oldest)" : '');

        $failed24h = isset($snap['failed_last_24h'])
            ? (int) $snap['failed_last_24h']
            : DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count();
        $failedLevel = $failed24h === 0 ? 'ok' : ($failed24h <= 4 ? 'warning' : 'danger');

        $openReports = Schema::hasTable('question_reports')
            ? QuestionReport::where('status', 'open')->count()
            : 0;
        $reportsLevel = $openReports === 0 ? 'ok' : 'warning';

        return [
            ['label' => 'Cron', 'value' => $heartbeatValue, 'level' => $heartbeatLevel, 'href' => null],
            ['label' => 'Queue', 'value' => $queueValue, 'level' => $queueLevel, 'href' => null],
            ['label' => '24h failed', 'value' => (string) $failed24h, 'level' => $failedLevel, 'href' => null],
            [
                'label' => 'Open reports',
                'value' => (string) $openReports,
                'level' => $reportsLevel,
                'href' => route('home-dashboard.index').'#question-reports',
            ],
        ];
    }

    /**
     * Only meaningful on the database cache store; returns null elsewhere rather
     * than guessing.
     */
    private function submitLockCount(): ?int
    {
        if (config('cache.default') !== 'database') {
            return null;
        }

        $connectionName = config('cache.stores.database.lock_connection')
            ?? config('cache.stores.database.connection');
        $table = config('cache.stores.database.lock_table', 'cache_locks') ?: 'cache_locks';

        $connection = DB::connection($connectionName);
        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return null;
        }

        $prefix = (string) (config('cache.stores.database.prefix') ?? config('cache.prefix', ''));
        $pattern = $prefix.'module_submit_lock_%';

        return $connection->table($table)
            ->where('key', 'like', $pattern)
            ->where('expiration', '>', now()->timestamp)
            ->count();
    }
}
