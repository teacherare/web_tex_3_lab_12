<?php

namespace App\Services;

use App\Jobs\SystemHealthHeartbeat;
use App\Models\SystemHealthSnapshot;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class SystemHealthService
{
    private const EXTERNAL_SERVICES = ['gemini', 'scholar', 'external_web'];

    public function __construct(
        private SystemHealthTelemetry $telemetry,
        private SystemHealthNotifications $notifications,
    ) {}

    /** @return bool|null True on persistence, false on failure, null when already running. */
    public function run(bool $scheduled): ?bool
    {
        $lock = fopen($this->telemetry->ensureDirectory().'/checks.lock', 'c');

        if ($lock === false) {
            return false;
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return null;
            }

            $now = now()->timestamp;
            $before = now()->subDays(config('system-health.retention_days'))->timestamp;
            $this->telemetry->prune($before);

            if ($scheduled) {
                $this->telemetry->save('scheduler', ['at' => $now]);
            }

            $traffic = rescue($this->traffic(...), report: false)
                ?? ($this->latestSnapshot()['traffic'] ?? null);

            $snapshot = [
                'checked_at' => $now,
                'services' => [
                    'database' => $this->probe(fn () => DB::selectFromWriteConnection('select 1')),
                    'cache' => $this->probe($this->checkCache(...)),
                    'disk' => $this->disk(),
                ],
                'traffic' => ($traffic['at'] ?? 0) >= $before ? $traffic : null,
            ];

            foreach (config('system-health.worker_connections') as $worker => $connection) {
                $snapshot['services']['queue_'.$worker] = $this->dispatchHeartbeat($worker, $connection, $now);
            }

            $local = $this->telemetry->save('snapshot', $snapshot);
            $database = rescue(function () use ($before, $now, $snapshot): bool {
                SystemHealthSnapshot::query()->where('checked_at', '<', $before)->delete();
                DB::table('system_health_buckets')->where('bucket', '<', $before)->delete();
                SystemHealthSnapshot::query()->create(['checked_at' => $now, 'payload' => $snapshot]);

                return true;
            }, false, report: false);

            if (config('system-health.notifications.enabled')) {
                $this->notifications->reconcile($this->serviceStatuses($snapshot, false), $now);
            }

            return $local || $database;
        } finally {
            fclose($lock);
        }
    }

    public function dashboard(): array
    {
        $snapshot = $this->latestSnapshot();
        $stale = $this->olderThan($snapshot['checked_at'] ?? null, config('system-health.stale_minutes'));
        $traffic = $snapshot['traffic'] ?? null;
        $trafficStatus = $traffic === null || $traffic['requests'] === 0 || $this->olderThan($traffic['at'], config('system-health.stale_minutes'))
            ? 'unknown'
            : $this->highest(
                $this->threshold($traffic['average_ms'], 'response_ms'),
                $this->threshold($traffic['error_percent'], 'error_percent'),
            );

        return [
            'checked_at' => $snapshot['checked_at'] ?? null,
            'stale' => $stale,
            'services' => $this->serviceStatuses($snapshot, $stale),
            'traffic' => $traffic,
            'traffic_status' => $trafficStatus,
        ];
    }

    private function serviceStatuses(?array $snapshot, bool $stale): array
    {
        $services = [];

        foreach (['database', 'cache', 'disk'] as $key) {
            $services[$key] = $snapshot['services'][$key] ?? ['status' => 'unknown'];
            if ($stale) {
                $services[$key]['status'] = 'unknown';
            }
        }

        foreach (config('system-health.worker_connections') as $worker => $connection) {
            $key = 'queue_'.$worker;
            $heartbeat = $this->heartbeat('worker-'.$worker, 'first-'.$worker);
            $latestDispatch = $snapshot['services'][$key]['status'] ?? 'unknown';
            if ($latestDispatch === 'critical' && ! $stale) {
                $heartbeat['status'] = 'critical';
            } elseif ($latestDispatch === 'unknown') {
                $heartbeat['status'] = 'unknown';
            }

            $services[$key] = $heartbeat;
        }

        $services['scheduler'] = $this->heartbeat('scheduler');

        foreach (self::EXTERNAL_SERVICES as $service) {
            $services[$service] = $this->external($service);
        }

        return $services;
    }

    private function latestSnapshot(): ?array
    {
        $local = $this->telemetry->load('snapshot');

        if (! $this->olderThan($local['checked_at'] ?? null, config('system-health.stale_minutes'))) {
            return $local;
        }

        $database = rescue(fn () => SystemHealthSnapshot::query()->latest('checked_at')->latest('id')->first()?->payload, report: false);

        return ($database['checked_at'] ?? 0) > ($local['checked_at'] ?? 0) ? $database : $local;
    }

    private function probe(callable $check): array
    {
        $started = hrtime(true);
        $status = 'healthy';

        try {
            $check();
        } catch (Throwable) {
            $status = 'critical';
        }

        return ['status' => $status, 'ms' => (int) round((hrtime(true) - $started) / 1_000_000)];
    }

    private function checkCache(): void
    {
        $key = 'system-health:'.Str::uuid();
        $value = Str::random();

        try {
            throw_unless(Cache::put($key, $value, 60) && Cache::get($key) === $value, \RuntimeException::class);
        } finally {
            Cache::forget($key);
        }
    }

    private function disk(): array
    {
        $path = config('system-health.disk_path');
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);

        if ($total === false || $total <= 0 || $free === false) {
            return ['status' => 'unknown'];
        }

        $percent = round(100 * max(0, $total - $free) / $total, 1);

        return ['status' => $this->threshold($percent, 'disk'), 'percent' => $percent];
    }

    private function dispatchHeartbeat(string $worker, ?string $connection, int $now): array
    {
        $connection ??= config('queue.default');

        if (! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis', 'sqs', 'beanstalkd'], true)) {
            return ['status' => 'unknown'];
        }

        return $this->probe(function () use ($worker, $connection, $now): void {
            Bus::dispatch((new SystemHealthHeartbeat($worker, $now))->onConnection($connection));

            if ($this->telemetry->load('first-'.$worker) === null) {
                $this->telemetry->save('first-'.$worker, ['at' => $now]);
            }
        });
    }

    private function heartbeat(string $key, ?string $firstKey = null): array
    {
        $at = $this->telemetry->load($key)['at'] ?? null;
        $first = $firstKey === null ? null : ($this->telemetry->load($firstKey)['at'] ?? null);
        $age = $at ?? $first;
        $status = $age === null ? 'unknown' : $this->threshold((now()->timestamp - $age) / 60, 'heartbeat_minutes');

        return ['status' => $at === null && $status === 'healthy' ? 'unknown' : $status, 'at' => $at];
    }

    private function external(string $service): array
    {
        $signal = $this->telemetry->load($service);

        if ($this->olderThan($signal['at'] ?? null, config('system-health.api_stale_minutes'))) {
            return [...($signal ?? []), 'status' => 'unknown'];
        }

        $code = $signal['code'];
        $status = match (true) {
            $code === null, $code >= 400 && $code !== 429 => 'critical',
            $code === 429, $code >= 300 => 'warning',
            default => $this->threshold($signal['ms'], 'external_ms'),
        };

        return [...$signal, 'status' => $status];
    }

    private function traffic(): array
    {
        $now = now()->timestamp;
        $end = SystemHealthTelemetry::bucket($now);
        $begin = $end - (287 * 300);
        $rows = DB::table('system_health_buckets')->whereBetween('bucket', [$begin, $end])->get();
        $points = array_fill(0, 24, ['requests' => 0, 'duration_ms' => 0, 'errors' => 0, 'exceptions' => 0]);

        foreach ($rows as $row) {
            $index = intdiv($row->bucket - $begin, 3600);
            $points[$index]['requests'] += $row->requests;
            $points[$index]['duration_ms'] += $row->duration_ms;
            $points[$index]['errors'] += $row->server_errors;
            $points[$index]['exceptions'] += $row->exceptions;
        }

        $count = (int) $rows->sum('requests');

        return [
            'at' => $now,
            'requests' => $count,
            'average_ms' => $count ? round($rows->sum('duration_ms') / $count, 1) : null,
            'error_percent' => $count ? round(100 * $rows->sum('server_errors') / $count, 2) : null,
            'exceptions' => (int) $rows->sum('exceptions'),
            'failed_jobs' => (int) $rows->sum('failed_jobs'),
            'points' => array_map(static fn (array $point, int $index): array => [
                'at' => $begin + ($index * 3600),
                'ms' => $point['requests'] ? round($point['duration_ms'] / $point['requests'], 1) : null,
                'errors' => $point['errors'],
                'exceptions' => $point['exceptions'],
            ], $points, array_keys($points)),
        ];
    }

    private function threshold(float $value, string $metric): string
    {
        $limits = config('system-health.thresholds.'.$metric);

        return match (true) {
            $value >= $limits['critical'] => 'critical',
            $value >= $limits['warning'] => 'warning',
            default => 'healthy',
        };
    }

    private function highest(string $first, string $second): string
    {
        $severity = ['healthy' => 0, 'warning' => 1, 'critical' => 2];

        return $severity[$first] >= $severity[$second] ? $first : $second;
    }

    private function olderThan(?int $at, int $minutes): bool
    {
        return $at === null || $at <= now()->timestamp - ($minutes * 60);
    }
}
