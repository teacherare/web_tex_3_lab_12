<?php

namespace Tests\Feature;

use App\Models\User;
use App\Providers\TelescopeServiceProvider;
use App\Services\TelescopeJobWatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\IncomingExceptionEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeServiceProvider as PackageServiceProvider;
use Laravel\Telescope\Watchers\QueryWatcher;
use RuntimeException;
use Tests\TestCase;

class TelescopePrivacyTest extends TestCase
{
    public function test_telescope_provider_and_routes_are_absent_in_testing(): void
    {
        $this->assertFalse($this->app->providerIsLoaded(PackageServiceProvider::class));
        $this->assertFalse($this->app->providerIsLoaded(TelescopeServiceProvider::class));
        $this->assertFalse($this->app['router']->has('telescope'));
    }

    public function test_watchers_keep_diagnostic_metadata_without_sensitive_content(): void
    {
        $secret = 'sensitive-example@example.test';
        $filters = Telescope::$filterUsing;
        $this->actingAs(User::factory()->make(['id' => 42, 'email' => $secret]));

        try {
            (new TelescopeServiceProvider($this->app))->register();
            Telescope::startRecording(false);

            Telescope::recordRequest(IncomingEntry::make([
                'uri' => '/chatbot/message?token='.$secret,
                'method' => 'POST',
                'response_status' => 202,
                'payload' => ['message' => $secret],
                'response' => $secret,
                'session' => ['token' => $secret],
                'headers' => ['cookie' => $secret],
            ]));
            Telescope::recordQuery(IncomingEntry::make([
                'sql' => "SELECT '$secret'",
                'file' => __FILE__,
                'time' => '10.00',
            ]));
            Telescope::recordException(IncomingExceptionEntry::make(new RuntimeException($secret), [
                'class' => RuntimeException::class,
                'file' => __FILE__,
                'line' => __LINE__,
                'message' => $secret,
            ]));
            Telescope::recordLog(IncomingEntry::make(['level' => 'error', 'message' => $secret]));
            Telescope::recordJob(IncomingEntry::make(['status' => 'pending', 'data' => ['message' => $secret]]));
            Telescope::recordCache(IncomingEntry::make(['type' => 'set', 'key' => $secret, 'value' => $secret]));

            $entries = collect(Telescope::$entriesQueue)->keyBy('type');
            $this->assertCount(6, $entries);
            $this->assertSame(202, $entries['request']->content['response_status']);
            $this->assertSame('SELECT', $entries['query']->content['sql']);
            $this->assertSame(RuntimeException::class, $entries['exception']->content['message']);
            $this->assertSame('error', $entries['log']->content['level']);
            $this->assertSame('pending', $entries['job']->content['status']);
            $this->assertSame('set', $entries['cache']->content['type']);

            foreach ($entries as $entry) {
                $this->assertStringNotContainsString($secret, json_encode($entry->content, JSON_THROW_ON_ERROR));
                $this->assertArrayNotHasKey('user', $entry->content);
                $this->assertSame([], $entry->tags);
            }
        } finally {
            Telescope::stopRecording();
            Telescope::flushEntries();
            Telescope::$filterUsing = $filters;
        }
    }

    public function test_failed_job_updates_keep_the_status_without_the_exception_message(): void
    {
        $id = (string) Str::uuid();
        $job = $this->mock(Job::class);
        $job->shouldReceive('payload')->once()->andReturn(['telescope_uuid' => $id]);

        try {
            Telescope::startRecording(false);
            (new TelescopeJobWatcher)->recordFailedJob(new JobFailed('sync', $job, new RuntimeException('private document contents')));

            $update = collect(Telescope::$updatesQueue)->sole();
            $this->assertSame($id, $update->uuid);
            $this->assertSame('failed', $update->changes['status']);
            $this->assertSame(RuntimeException::class, $update->changes['exception']['message']);
            $this->assertSame([], $update->changes['exception']['trace']);
        } finally {
            Telescope::stopRecording();
            Telescope::$updatesQueue = [];
        }
    }

    public function test_query_groups_distinguish_templates_and_connections_without_exposing_them(): void
    {
        $filters = Telescope::$filterUsing;
        config(['database.connections.private_connection' => config('database.connections.sqlite')]);
        $template = 'SELECT ? AS example';

        try {
            (new TelescopeServiceProvider($this->app))->register();
            (new QueryWatcher)->register($this->app);
            Telescope::startRecording(false);

            DB::select($template, ['private-first-binding']);
            DB::select($template, ['private-second-binding']);
            DB::select('SELECT ? AS different_example', ['private-first-binding']);
            DB::connection('private_connection')->select($template, ['private-first-binding']);

            $queries = collect(Telescope::$entriesQueue)->pluck('content');
            $this->assertCount(4, $queries);
            $this->assertSame($queries[0]['hash'], $queries[1]['hash']);
            $this->assertSame($queries[0]['hash'], $queries[3]['hash']);
            $this->assertNotSame($queries[0]['hash'], $queries[2]['hash']);
            $this->assertNotSame(md5($template), $queries[0]['hash']);
            $this->assertSame($queries[0]['connection'], $queries[2]['connection']);
            $this->assertNotSame($queries[0]['connection'], $queries[3]['connection']);
            $this->assertCount(3, $queries->groupBy(fn (array $query): string => $query['hash'].'-'.$query['connection']));
            $this->assertSame(['SELECT', 'SELECT', 'SELECT', 'SELECT'], $queries->pluck('sql')->all());
            $this->assertSame([[], [], [], []], $queries->pluck('bindings')->all());
            $this->assertStringNotContainsString('private', $queries->toJson());
        } finally {
            Telescope::stopRecording();
            Telescope::flushEntries();
            Telescope::$filterUsing = $filters;
        }
    }
}
