<?php

namespace Tests\Feature;

use App\Jobs\SystemHealthHeartbeat;
use App\Models\SystemHealthSnapshot;
use App\Models\User;
use App\Services\SystemHealthService;
use App\Services\SystemHealthTelemetry;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class SystemHealthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'system-health.directory' => Storage::disk('local')->path('health'),
            'system-health.telemetry_enabled' => true,
        ]);
    }

    public function test_guests_cannot_access_the_page_or_refresh(): void
    {
        $this->get('/admin/system-health')->assertRedirectToRoute('login');
        $this->get('/admin/system-health/data')->assertRedirectToRoute('login');
    }

    #[TestWith(['standard_user', true, 403])]
    #[TestWith(['admin', false, 302])]
    public function test_access_requires_an_active_administrator(string $role, bool $active, int $status): void
    {
        $user = User::factory()->create(['role' => $role, 'is_active' => $active]);

        $this->actingAs($user)->get('/admin/system-health')->assertStatus($status);
        $this->actingAs($user)->get('/admin/system-health/data')->assertStatus($status);
    }

    public function test_active_admin_can_view_and_refresh_saved_results(): void
    {
        $this->travelTo(new \DateTimeImmutable('2026-12-27 21:15:00 UTC'));
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $this->actingAs($admin)->get('/admin/system-health')->assertOk()->assertSee(__('system-health.title'));
        $this->artisan('system-health:check --scheduled')->assertSuccessful();
        $this->get('/admin/system-health/data')->assertOk()
            ->assertSee(__('system-health.response_time'))
            ->assertSee('2026-12-28 02:15:00 +05:00');

        $this->assertDatabaseCount('system_health_snapshots', 1);
        $this->assertDatabaseCount('system_health_buckets', 0);
        $this->assertSame('healthy', $this->health()['services']['scheduler']['status']);
        $this->assertSame('unknown', $this->health()['services']['queue_default']['status']);
    }

    public function test_saved_traffic_excludes_admin_and_telescope_and_counts_rendered_errors(): void
    {
        $this->app->instance(ExceptionHandler::class, Exceptions::getFacadeRoot()->handler());

        Route::get('/health-test-public', static fn () => 'ok')->name('home');
        Route::get('/health-test-error', static fn () => throw new RuntimeException('private exception text'))->name('pub');
        Route::get('/telescope/health-test', static fn () => 'ok')->name('telescope.health-test');

        $this->get('/health-test-public')->assertOk();
        $this->get('/health-test-error')->assertServerError();
        $this->get('/telescope/health-test')->assertOk();
        $this->get('/admin/system-health')->assertRedirectToRoute('login');

        $job = $this->createStub(Job::class);
        $job->method('resolveName')->willReturn('application-job');
        event(new JobFailed('database', $job, new RuntimeException('private job text')));

        $this->artisan('system-health:check')->assertSuccessful();
        $traffic = $this->health()['traffic'];

        $this->assertSame(2, $traffic['requests']);
        $this->assertEquals(50, $traffic['error_percent']);
        $this->assertSame(1, $traffic['exceptions']);
        $this->assertSame(1, $traffic['failed_jobs']);
        $this->assertSame('critical', $this->health()['traffic_status']);
        $this->assertStringNotContainsString('private', json_encode($this->health()));
    }

    public function test_outbound_results_capture_status_and_latency_without_request_content(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['private body'], 429),
            'scholar.google.com/*' => Http::failedConnection(),
            'example.test/*' => Http::response([], 200),
        ]);

        Http::withToken('private-token')->get('https://generativelanguage.googleapis.com/v1beta/test?key=private-key');
        rescue(fn () => Http::get('https://scholar.google.com/citations?user=private-id'), report: false);
        Http::get('https://example.test/private-file');

        $services = $this->health()['services'];
        $this->assertSame('warning', $services['gemini']['status']);
        $this->assertSame(429, $services['gemini']['code']);
        $this->assertGreaterThanOrEqual(0, $services['gemini']['ms']);
        $this->assertSame('critical', $services['scholar']['status']);
        $this->assertNull($services['scholar']['code']);
        $this->assertSame('healthy', $services['external_web']['status']);
        $this->assertStringNotContainsString('private', json_encode($services));

        $this->travel(2)->days();
        $this->assertSame('unknown', $this->health()['services']['gemini']['status']);
        Http::assertSentCount(3);
    }

    public function test_new_and_existing_intervals_accumulate_counters_with_one_query_each(): void
    {
        $this->freezeSecond();
        $telemetry = app(SystemHealthTelemetry::class);
        $connection = DB::connection();
        $connection->enableQueryLog();

        try {
            $telemetry->record(['requests' => 1, 'duration_ms' => 12, 'server_errors' => 0]);
            $telemetry->record(['requests' => 2, 'duration_ms' => 40, 'server_errors' => 1]);
            $telemetry->record(['exceptions' => 1, 'failed_jobs' => 2]);
            $this->assertCount(3, $connection->getQueryLog());
        } finally {
            $connection->disableQueryLog();
        }

        $this->assertDatabaseHas('system_health_buckets', [
            'bucket' => SystemHealthTelemetry::bucket(now()->timestamp),
            'requests' => 3,
            'duration_ms' => 52,
            'server_errors' => 1,
            'exceptions' => 1,
            'failed_jobs' => 2,
        ]);
        $this->assertDatabaseCount('system_health_buckets', 1);
    }

    public function test_queue_requires_the_worker_to_process_a_probe_and_ages_old_heartbeats(): void
    {
        config(['queue.default' => 'database']);
        $this->artisan('system-health:check --scheduled')->assertSuccessful();
        $this->assertSame('unknown', $this->health()['services']['queue_default']['status']);
        $this->assertDatabaseHas('jobs', ['queue' => 'chatbot']);

        $this->assertDatabaseHas('jobs', ['queue' => 'default']);
        $this->artisan('queue:work database --once --queue=default --sleep=0 --force')->assertSuccessful();
        $this->assertDatabaseMissing('jobs', ['queue' => 'default']);
        $this->assertSame('healthy', $this->health()['services']['queue_default']['status']);

        $this->travel(13)->minutes();
        $this->assertSame('warning', $this->health()['services']['queue_default']['status']);
        $this->travel(20)->minutes();
        $this->assertSame('critical', $this->health()['services']['queue_default']['status']);
        $this->assertSame('critical', $this->health()['services']['scheduler']['status']);
        $this->assertSame('unknown', $this->health()['services']['database']['status']);
    }

    public function test_local_snapshot_survives_database_and_cache_failure(): void
    {
        $this->artisan('system-health:check')->assertSuccessful();

        config(['database.default' => 'missing', 'cache.default' => 'missing']);
        try {
            $this->travel(16)->minutes();
            $this->assertSame('unknown', $this->health()['services']['database']['status']);
            $this->assertNotNull($this->health()['checked_at']);

            $this->artisan('system-health:check')->assertSuccessful();
            $health = $this->health();
            $this->assertSame('critical', $health['services']['database']['status']);
            $this->assertSame('critical', $health['services']['cache']['status']);
            $this->assertNotNull($health['traffic']);
            $this->assertSame('unknown', $health['traffic_status']);
        } finally {
            config(['database.default' => 'sqlite', 'cache.default' => 'array']);
        }
    }

    public function test_checks_skip_a_held_lock_and_prune_only_old_records(): void
    {
        Bus::fake([SystemHealthHeartbeat::class]);
        $old = now()->subDays(31)->timestamp;
        SystemHealthSnapshot::factory()->create(['checked_at' => $old]);
        SystemHealthSnapshot::factory()->create(['checked_at' => now()->subDay()->timestamp]);
        DB::table('system_health_buckets')->insert(['bucket' => $old]);

        $directory = config('system-health.directory');
        mkdir($directory);
        $lock = fopen($directory.'/checks.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            $this->artisan('system-health:check')->expectsOutput('A check is already running.')->assertSuccessful();
            $this->assertDatabaseCount('system_health_snapshots', 2);
        } finally {
            fclose($lock);
        }

        $this->artisan('system-health:check')->assertSuccessful();
        $this->assertDatabaseMissing('system_health_snapshots', ['checked_at' => $old]);
        $this->assertDatabaseCount('system_health_snapshots', 2);
        $this->assertDatabaseCount('system_health_buckets', 0);
    }

    private function health(): array
    {
        return app(SystemHealthService::class)->dashboard();
    }
}
