<?php

namespace App\Jobs;

use App\Services\SystemHealthTelemetry;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SystemHealthHeartbeat implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(private string $worker, private int $dispatchedAt) {}

    public function handle(SystemHealthTelemetry $telemetry): void
    {
        if (now()->timestamp - $this->dispatchedAt < config('system-health.thresholds.heartbeat_minutes.critical') * 60) {
            $telemetry->save('worker-'.$this->worker, ['at' => now()->timestamp]);
        }
    }
}
