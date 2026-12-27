<?php

namespace Tests\Feature;

use App\Jobs\GenerateChatbotResponse;
use App\Services\NightwatchPrivacyIngest;
use Illuminate\Http\Request;
use Laravel\Nightwatch\Contracts\Ingest;
use Laravel\Nightwatch\Core;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class NightwatchPrivacyTest extends TestCase
{
    public function test_nightwatch_is_disabled_during_tests_with_full_request_sampling_configured(): void
    {
        $this->assertFalse($this->app->make(Core::class)->enabled());
        $this->assertSame(1.0, config('nightwatch.sampling.requests'));
    }

    #[DataProvider('records')]
    public function test_retains_diagnostic_fields_and_removes_sensitive_record_data(array $record, array $expected): void
    {
        $record += [
            'duration' => 120,
            'user' => 'secret-example',
            'execution_preview' => '/private/secret-example',
            'exception_preview' => 'secret-example',
            'context' => '{"message":"secret-example"}',
            'unknown_field' => 'secret-example',
        ];

        $transport = $this->mock(Ingest::class);
        $transport->shouldReceive('write')->once()->withArgs(function (array $outgoing) use ($record, $expected): bool {
            $this->assertSame($record['t'], $outgoing['t']);
            $this->assertSame(120, $outgoing['duration']);
            $this->assertStringNotContainsString('secret-example', json_encode($outgoing, JSON_THROW_ON_ERROR));

            foreach ($expected as $key => $value) {
                $this->assertSame($value, $outgoing[$key]);
            }

            return true;
        });

        (new NightwatchPrivacyIngest($transport, $this->app))->write($record);
    }

    public static function records(): array
    {
        return [
            'public request and route template' => [
                [
                    't' => 'request', 'url' => 'http://private.test/students/secret-example?token=secret-example',
                    'route_path' => '/students/{student}', 'headers' => '{"Cookie":"secret-example"}',
                    'payload' => '{"message":"secret-example"}', 'ip' => 'secret-example', 'status_code' => 200,
                ],
                ['url' => '/students/{student}', 'headers' => '{}', 'payload' => '', 'ip' => '', 'status_code' => 200],
            ],
            'gemini query key' => [
                [
                    't' => 'outgoing-request',
                    'url' => 'https://generativelanguage.googleapis.com/v1beta/models/secret-example?key=secret-example',
                    'status_code' => 429,
                ],
                ['url' => 'https://generativelanguage.googleapis.com', 'host' => 'generativelanguage.googleapis.com', 'status_code' => 429],
            ],
            'untrusted remote host' => [
                ['t' => 'outgoing-request', 'url' => 'https://secret-example.test/file/secret-example', 'status_code' => 200],
                ['host' => 'external.invalid', 'status_code' => 200],
            ],
            'unbound SQL literal' => [
                ['t' => 'query', 'sql' => "select 'secret-example'", 'file' => '/private/secret-example'],
                ['sql' => 'SELECT', 'file' => ''],
            ],
            'cache' => [
                ['t' => 'cache-event', 'key' => 'chatbot:secret-example', 'value' => 'secret-example', 'type' => 'hit'],
                ['key' => '[redacted]', 'type' => 'hit'],
            ],
            'queued chatbot job' => [
                ['t' => 'queued-job', 'name' => GenerateChatbotResponse::class, 'queue' => 'secret-example'],
                ['name' => GenerateChatbotResponse::class, 'queue' => ''],
            ],
            'failed job attempt' => [
                ['t' => 'job-attempt', 'name' => GenerateChatbotResponse::class, 'status' => 'failed'],
                ['name' => GenerateChatbotResponse::class, 'status' => 'failed'],
            ],
            'scheduled task' => [
                ['t' => 'scheduled-task', 'name' => 'php artisan scientific-metrics:refresh', 'status' => 'processed'],
                ['name' => 'scientific-metrics:refresh', 'status' => 'processed'],
            ],
        ];
    }

    public function test_immediate_exception_transmission_keeps_only_safe_details(): void
    {
        $transport = $this->mock(Ingest::class);
        $transport->shouldReceive('writeNow')->once()->withArgs(function (array $record): bool {
            $this->assertSame(RuntimeException::class, $record['class']);
            $this->assertSame(42, $record['line']);
            $this->assertFalse($record['handled']);
            $this->assertStringNotContainsString('secret-example', json_encode($record, JSON_THROW_ON_ERROR));

            return true;
        });

        (new NightwatchPrivacyIngest($transport, $this->app))->writeNow([
            't' => 'exception', 'class' => RuntimeException::class, 'line' => 42, 'handled' => false,
            'message' => 'secret-example', 'file' => '/private/secret-example',
            'trace' => 'secret-example', 'code' => 'secret-example',
        ]);
    }

    public function test_drops_telescope_traces_and_unsupported_records_without_sending_them(): void
    {
        $transport = $this->mock(Ingest::class);
        $transport->shouldNotReceive('write', 'writeNow', 'digest');
        $transport->shouldReceive('flush')->once();
        $ingest = new NightwatchPrivacyIngest($transport, $this->app);

        $ingest->write(['t' => 'log', 'message' => 'private document']);
        $ingest->write(['t' => 'mail', 'subject' => 'one-time code']);
        $ingest->write(['t' => 'user', 'name' => 'private identity']);

        config(['telescope.path' => 'local-debug']);
        $this->app->instance('request', Request::create('/local-debug/telescope-api/requests'));
        $ingest->write(['t' => 'request']);
        $ingest->write(['t' => 'query']);
        $ingest->writeNow(['t' => 'exception']);
        $ingest->digest();
    }
}
