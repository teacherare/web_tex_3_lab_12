<?php

namespace App\Notifications;

use Illuminate\Mail\SentMessage;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use RuntimeException;

class SystemHealthNotification extends Notification
{
    public function __construct(
        public readonly string $service,
        public readonly int $detectedAt,
        public readonly ?int $recoveredAt = null,
        public readonly bool $sample = false,
    ) {}

    /** @return list<string> */
    public function via(AnonymousNotifiable $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(AnonymousNotifiable $notifiable): MailMessage
    {
        $locale = $this->locale;
        $service = __("system-health.{$this->service}", locale: $locale);
        $status = $this->recoveredAt === null ? 'critical' : 'recovered';
        $message = (new MailMessage)
            ->subject(__('system-health.notification.subject_'.($this->sample ? 'sample' : $status), [
                'app' => config('app.name'),
                'service' => $service,
            ], $locale))
            ->greeting(__('system-health.notification.greeting', locale: $locale))
            ->line(__('system-health.notification.detected_at', ['time' => $this->formatTime($this->detectedAt)], $locale));

        if ($this->sample) {
            $message->line(__('system-health.notification.sample', locale: $locale));
        }

        if ($this->recoveredAt === null) {
            $action = match ($this->service) {
                'database', 'cache', 'disk', 'scheduler' => $this->service,
                'queue_default', 'queue_chatbot' => 'queue',
                default => 'external',
            };
            $message
                ->error()
                ->line(__('system-health.notification.critical', ['service' => $service], $locale))
                ->line(__("system-health.notification.action_{$action}", locale: $locale));
        } else {
            $message
                ->success()
                ->line(__('system-health.notification.recovered', ['service' => $service], $locale))
                ->line(__('system-health.notification.recovered_at', ['time' => $this->formatTime($this->recoveredAt)], $locale))
                ->line(__('system-health.notification.duration', [
                    'seconds' => max(0, $this->recoveredAt - $this->detectedAt),
                ], $locale));
        }

        return $message->action(__('system-health.title', locale: $locale), route('admin.system-health.index'));
    }

    public function afterSending(AnonymousNotifiable $notifiable, string $channel, ?SentMessage $response): void
    {
        if ($response === null) {
            throw new RuntimeException('The mailer did not accept the system health notification.');
        }
    }

    private function formatTime(int $timestamp): string
    {
        return Carbon::createFromTimestamp($timestamp, config('app.display_timezone'))->format('Y-m-d H:i:s P');
    }
}
