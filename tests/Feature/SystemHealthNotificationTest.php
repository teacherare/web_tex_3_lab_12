<?php

namespace Tests\Feature;

use App\Models\SystemHealthSnapshot;
use App\Notifications\SystemHealthNotification;
use App\Services\SystemHealthTelemetry;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class SystemHealthNotificationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const ADMIN_EMAIL = 'health@example.test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'system-health.thresholds.disk' => ['warning' => 101, 'critical' => 102],
            'system-health.worker_connections' => [],
            'system-health.notifications.enabled' => true,
            'system-health.notifications.email' => self::ADMIN_EMAIL,
            'system-health.notifications.locale' => 'en',
            'system-health.notifications.repeat_minutes' => 60,
        ]);
    }

    public function test_it_throttles_ongoing_incidents_and_sends_one_recovery_before_a_new_incident(): void
    {
        $this->isolateHealthStorage();
        Notification::fake();
        $this->freezeSecond();
        $started = now()->timestamp;

        $this->observeExternalService(null);
        $this->check();
        Notification::assertSentOnDemand(SystemHealthNotification::class,
            function (SystemHealthNotification $notification, array $channels, AnonymousNotifiable $recipient) use ($started): bool {
                $mail = $notification->toMail($recipient);
                $this->assertStringContainsString(config('app.name'), $mail->subject);
                $this->assertStringContainsString('Gemini', $mail->subject);
                $this->assertStringContainsString('outbound connectivity', implode(' ', $mail->introLines));
                $this->assertStringNotContainsString('private-token', implode(' ', $mail->introLines));
                $this->assertSame(route('admin.system-health.index'), $mail->actionUrl);

                return $recipient->routes['mail'] === self::ADMIN_EMAIL
                    && $channels === ['mail']
                    && $notification->detectedAt === $started;
            });

        $this->travel(59)->minutes();
        $this->observeExternalService(429);
        $this->check();
        $this->observeExternalService(null);
        $this->check();
        Notification::assertCount(1);

        $this->travel(1)->minute();
        $this->check();
        Notification::assertCount(2);

        $this->travel(5)->minutes();
        $this->observeExternalService(200);
        $this->check();
        $this->check();
        Notification::assertCount(3);
        Notification::assertSentOnDemand(SystemHealthNotification::class,
            function (SystemHealthNotification $notification, array $channels, AnonymousNotifiable $recipient) use ($started): bool {
                return $notification->recoveredAt === $started + 3900
                    && str_contains(implode(' ', $notification->toMail($recipient)->introLines), '3900 seconds');
            });

        $this->travel(5)->minutes();
        $this->observeExternalService(500);
        $this->check();
        Notification::assertCount(4);
        Notification::assertSentOnDemand(SystemHealthNotification::class,
            fn (SystemHealthNotification $notification): bool => $notification->detectedAt === now()->timestamp && $notification->recoveredAt === null);
    }

    public function test_a_critical_queue_is_reported_without_a_worker(): void
    {
        $this->isolateHealthStorage();
        Notification::fake();
        $this->freezeSecond();
        config([
            'queue.default' => 'broken',
            'queue.connections.broken' => ['driver' => 'database', 'connection' => 'missing', 'queue' => 'default', 'retry_after' => 90],
            'system-health.worker_connections' => ['default' => null],
        ]);

        $this->check();

        Notification::assertSentOnDemand(SystemHealthNotification::class,
            fn (SystemHealthNotification $notification): bool => $notification->service === 'queue_default');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_failed_delivery_does_not_stop_monitoring_or_suppress_retries(bool $throw): void
    {
        $this->isolateHealthStorage();
        $this->freezeSecond();
        Event::listen(MessageSending::class, static function () use ($throw): bool {
            if ($throw) {
                throw new RuntimeException('private SMTP error');
            }

            return false;
        });

        $this->observeExternalService(500);
        $this->check();
        $this->assertDatabaseCount('system_health_snapshots', 1);

        Notification::fake();
        $this->travel(5)->minutes();
        $this->check();

        Notification::assertSentOnDemand(SystemHealthNotification::class,
            fn (SystemHealthNotification $notification): bool => $notification->service === 'gemini' && $notification->recoveredAt === null);
    }

    public function test_unsent_recovery_is_retried_and_keeps_its_original_time(): void
    {
        $this->isolateHealthStorage();
        $this->freezeSecond();
        $this->observeExternalService(500);
        $this->check();

        Event::listen(MessageSending::class, static fn (): bool => false);
        $this->travel(5)->minutes();
        $recoveredAt = now()->timestamp;
        $this->observeExternalService(200);
        $this->check();

        Notification::fake();
        $this->travel(5)->minutes();
        $this->observeExternalService(500);
        $this->check();
        $this->check();

        Notification::assertCount(2);
        Notification::assertSentOnDemand(SystemHealthNotification::class,
            fn (SystemHealthNotification $notification): bool => $notification->recoveredAt === $recoveredAt);
        Notification::assertSentOnDemand(SystemHealthNotification::class,
            fn (SystemHealthNotification $notification): bool => $notification->detectedAt === now()->timestamp && $notification->recoveredAt === null);
    }

    public function test_the_sample_command_reports_notification_cancellation(): void
    {
        $this->isolateHealthStorage();
        Event::listen(NotificationSending::class, static fn (): bool => false);

        $this->artisan('system-health:test-notification')->assertFailed();

        Storage::disk('local')->assertDirectoryEmpty('');
    }

    public function test_sample_command_sends_localized_mail_without_writing_monitoring_data(): void
    {
        $this->isolateHealthStorage();
        Notification::fake();
        config(['system-health.notifications.locale' => 'uz']);
        $this->travelTo(new \DateTimeImmutable('2026-12-27 21:15:00 UTC'));

        $this->artisan('system-health:test-notification')->assertSuccessful();

        Notification::assertSentOnDemand(SystemHealthNotification::class,
            function (SystemHealthNotification $notification, array $channels, AnonymousNotifiable $recipient): bool {
                $mail = $notification->toMail($recipient);

                return $notification->sample && $notification->locale === 'uz'
                    && str_contains($mail->subject, 'Tizim holati sinovi')
                    && str_contains(implode(' ', $mail->introLines), '2026-12-28 02:15:00 +05:00')
                    && str_contains(implode(' ', $mail->introLines), 'namunaviy xabarnoma');
            });
        Storage::disk('local')->assertDirectoryEmpty('');
        $this->assertSame(0, SystemHealthSnapshot::query()->count());
    }

    #[TestWith([false, 'health@example.test'])]
    #[TestWith([true, 'invalid'])]
    public function test_disabled_or_unconfigured_notifications_do_not_send(bool $enabled, string $email): void
    {
        $this->isolateHealthStorage();
        Notification::fake();
        config([
            'system-health.notifications.enabled' => $enabled,
            'system-health.notifications.email' => $email,
        ]);

        $this->observeExternalService(500);
        $this->check();
        $this->artisan('system-health:test-notification')->assertFailed();

        Notification::assertNothingSent();
    }

    private function isolateHealthStorage(): void
    {
        config(['system-health.directory' => Storage::fake('local')->path('health')]);
    }

    private function observeExternalService(?int $status): void
    {
        app(SystemHealthTelemetry::class)->save('gemini', [
            'at' => now()->timestamp,
            'ms' => 25,
            'code' => $status,
            'body' => 'private-token',
        ]);
    }

    private function check(): void
    {
        $this->artisan('system-health:check --scheduled')->assertSuccessful();
    }
}
