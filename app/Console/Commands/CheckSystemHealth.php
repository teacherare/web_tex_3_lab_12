<?php

namespace App\Console\Commands;

use App\Services\SystemHealthService;
use Illuminate\Console\Command;

class CheckSystemHealth extends Command
{
    protected $signature = 'system-health:check {--scheduled : Record a scheduler heartbeat}';

    protected $description = 'Check infrastructure and aggregate system health metrics';

    public function handle(SystemHealthService $health): int
    {
        $result = rescue(fn () => $health->run((bool) $this->option('scheduled')), false, report: false);

        if ($result === false) {
            $this->error('System health results could not be saved.');

            return self::FAILURE;
        }

        $this->info($result === null ? 'A check is already running.' : 'System health results saved.');

        return self::SUCCESS;
    }
}
