<?php

namespace App\Services;

use App\Notifications\SystemHealthNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

class SystemHealthNotifications
{
    public const STATE_FILE = 'notification-incidents';

    public function __construct(private SystemHealthTelemetry $telemetry) {}

    /**
     * Update incidents while the monitoring check holds its lock.
     *
     * @param  array<string, array{status: string}>  $services
     */
    public function reconcile(array $services, int $checkedAt): void
    {
        if ($this->recipient() === null) {
            return;
        }

        $state = $this->telemetry->load(self::STATE_FILE) ?? ['active' => [], 'recoveries' => []];

        foreach ($services as $service => $observation) {
            $incident = $state['active'][$service] ?? null;

            if ($observation['status'] === 'critical' && $incident === null) {
                $state['active'][$service] = ['detected_at' => $checkedAt, 'sent_at' => null];
            } elseif ($observation['status'] === 'healthy' && $incident !== null) {
                $state['recoveries'][] = [
                    'service' => $service,
                    'detected_at' => $incident['detected_at'],
                    'recovered_at' => $checkedAt,
                ];
                unset($state['active'][$service]);
            }
        }

        if (! $this->telemetry->save(self::STATE_FILE, $state)) {
            return;
        }

        foreach ($state['recoveries'] as $index => $incident) {
            if ($this->send(new SystemHealthNotification($incident['service'], $incident['detected_at'], $incident['recovered_at']))) {
                unset($state['recoveries'][$index]);
                if (! $this->telemetry->save(self::STATE_FILE, $state)) {
                    return;
                }
            }
        }

        $repeatSeconds = max(60, (int) config('system-health.notifications.repeat_minutes')) * 60;

        foreach ($state['active'] as $service => $incident) {
            if (($services[$service]['status'] ?? null) !== 'critical'
                || ($incident['sent_at'] !== null && $checkedAt < $incident['sent_at'] + $repeatSeconds)) {
                continue;
            }

            if ($this->send(new SystemHealthNotification($service, $incident['detected_at']))) {
                $state['active'][$service]['sent_at'] = now()->timestamp;
                if (! $this->telemetry->save(self::STATE_FILE, $state)) {
                    return;
                }
            }
        }
    }

    public function sendSample(): bool
    {
        return $this->send(new SystemHealthNotification('database', now()->timestamp, sample: true));
    }

    public function recipient(): ?string
    {
        $email = config('system-health.notifications.email');

        return config('system-health.notifications.enabled') && filter_var($email, FILTER_VALIDATE_EMAIL)
            ? $email
            : null;
    }

    private function send(SystemHealthNotification $notification): bool
    {
        $email = $this->recipient();

        if ($email === null) {
            return false;
        }

        $locale = config('system-health.notifications.locale') ?: config('app.locale');

        try {
            Notification::route('mail', $email)->notifyNow($notification->locale(in_array($locale, ['en', 'uz'], true) ? $locale : 'en'));

            return true;
        } catch (Throwable) {
            rescue(fn () => Log::warning('System health notification delivery failed.'), report: false);

            return false;
        }
    }
}
