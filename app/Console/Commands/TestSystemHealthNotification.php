<?php

namespace App\Console\Commands;

use App\Services\SystemHealthNotifications;
use Illuminate\Console\Command;

class TestSystemHealthNotification extends Command
{
    protected $signature = 'system-health:test-notification';

    protected $description = 'Send a sample System Health notification to the configured administrator';

    public function handle(SystemHealthNotifications $notifications): int
    {
        if ($notifications->recipient() === null) {
            $this->error(__('system-health.notification.unconfigured'));

            return self::FAILURE;
        }

        if (! $notifications->sendSample()) {
            $this->error(__('system-health.notification.send_failed'));

            return self::FAILURE;
        }

        $this->info(__('system-health.notification.sample_sent'));

        return self::SUCCESS;
    }
}
