<?php

namespace App\Services;

use App\Jobs\GenerateChatbotResponse;
use App\Jobs\IndexPublicationDocument;
use App\Jobs\RefreshScientificMetricJob;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Arr;
use Laravel\Nightwatch\Contracts\Ingest;

final class NightwatchPrivacyIngest implements Ingest
{
    private const COMMON_FIELDS = [
        'v', 't', 'timestamp', 'deploy', 'server', 'trace_id', 'execution_source',
        'execution_id', 'execution_stage', 'duration',
    ];

    private const TIMING_FIELDS = [
        'bootstrap', 'before_middleware', 'action', 'render', 'after_middleware',
        'sending', 'terminating', 'peak_memory_usage',
    ];

    private const COUNT_FIELDS = [
        'exceptions', 'queries', 'lazy_loads', 'jobs_queued', 'outgoing_requests',
        'files_read', 'files_written', 'cache_events', 'hydrated_models',
    ];

    private const HTTP_FIELDS = ['status_code', 'request_size', 'response_size'];

    private const HTTP_METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'CONNECT', 'TRACE'];

    private const JOBS = [
        GenerateChatbotResponse::class,
        IndexPublicationDocument::class,
        RefreshScientificMetricJob::class,
    ];

    private const API_HOSTS = [
        'generativelanguage.googleapis.com',
        'api.openai.com',
        'api.anthropic.com',
        'gateway.laravel.cloud',
        'scholar.google.com',
        'api.crossref.org',
        'api.openalex.org',
    ];

    public function __construct(
        private readonly Ingest $ingest,
        private readonly Application $app,
    ) {}

    public static function externalOrigin(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return 'https://'.(in_array($host, self::API_HOSTS, true) ? $host : 'external.invalid');
    }

    public static function sqlOperation(string $sql): string
    {
        preg_match('/^\s*(select|insert|update|delete|replace|with|create|alter|drop|pragma)\b/i', $sql, $matches);

        return strtoupper($matches[1] ?? 'SQL');
    }

    public function write(array $record): void
    {
        if (($safeRecord = $this->sanitize($record)) !== null) {
            $this->ingest->write($safeRecord);
        }
    }

    public function writeNow(array $record): void
    {
        if (($safeRecord = $this->sanitize($record)) !== null) {
            $this->ingest->writeNow($safeRecord);
        }
    }

    public function ping(): void
    {
        $this->ingest->ping();
    }

    public function shouldDigest(bool $bool = true): void
    {
        $this->shouldDigestWhenBufferIsFull($bool);
    }

    public function shouldDigestWhenBufferIsFull(bool $bool = true): void
    {
        $this->ingest->shouldDigestWhenBufferIsFull($bool);
    }

    public function digest(): void
    {
        if ($this->isTelescopeRequest()) {
            $this->flush();

            return;
        }

        $this->ingest->digest();
    }

    public function flush(): void
    {
        $this->ingest->flush();
    }

    private function isTelescopeRequest(): bool
    {
        $path = trim((string) $this->app['config']->get('telescope.path', 'telescope'), '/');

        return $path !== '' && $this->app->bound('request')
            && $this->app['request']->is($path, $path.'/*');
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>|null
     */
    private function sanitize(array $record): ?array
    {
        if ($this->isTelescopeRequest()) {
            return null;
        }

        // The SDK can add fields outside its public redaction callbacks, including child-event previews.
        $details = match ($record['t'] ?? null) {
            'request' => $this->requestDetails($record),
            'outgoing-request' => $this->outgoingDetails($record),
            'query' => Arr::only($record, ['connection_type', 'line']) + [
                'sql' => self::sqlOperation($record['sql']),
                'connection' => '',
                'file' => '',
            ],
            'exception' => $this->exceptionDetails($record),
            'cache-event' => Arr::only($record, ['type', 'ttl']) + ['key' => '[redacted]', 'store' => ''],
            'queued-job', 'job-attempt' => Arr::only($record, ['job_id', 'attempt_id', 'attempt', 'status', ...self::TIMING_FIELDS]) + [
                'name' => in_array($record['name'], self::JOBS, true) ? $record['name'] : '[job]',
                'queue' => '',
                'connection' => '',
            ],
            'scheduled-task' => Arr::only($record, ['cron', 'status', 'repeat_seconds', 'without_overlapping', 'on_one_server', 'run_in_background', 'even_in_maintenance_mode', ...self::TIMING_FIELDS]) + [
                'name' => match ($record['name']) {
                    'php artisan scientific-metrics:refresh' => 'scientific-metrics:refresh',
                    'php artisan telescope:prune --hours=48' => 'telescope:prune',
                    default => '[scheduled task]',
                },
                'timezone' => '',
            ],
            'command' => Arr::only($record, ['exit_code', ...self::TIMING_FIELDS]) + [
                'name' => '[command]',
                'class' => '',
                'command' => '[redacted]',
            ],
            default => null,
        };

        if ($details === null) {
            return null;
        }

        $group = $details['route_path'] ?? $details['host'] ?? $details['sql']
            ?? $details['class'] ?? $details['name'] ?? $details['type'] ?? '';

        return Arr::only($record, [...self::COMMON_FIELDS, ...self::COUNT_FIELDS]) + $details + [
            '_group' => hash('xxh128', $record['t'].','.$group.','.($details['line'] ?? '')),
        ] + array_intersect_key([
            'user' => '',
            'context' => '{}',
            'execution_preview' => '',
            'exception_preview' => '',
        ], $record);
    }

    /** @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function requestDetails(array $record): array
    {
        $route = $record['route_path'] ?: '/[unmatched]';

        return Arr::only($record, ['route_name', 'route_methods', ...self::HTTP_FIELDS, ...self::TIMING_FIELDS]) + [
            'method' => $this->httpMethod($record),
            'url' => $route,
            'route_path' => $route,
            'route_domain' => '',
            'route_action' => '',
            'ip' => '',
            'headers' => '{}',
            'payload' => '',
        ];
    }

    /** @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function outgoingDetails(array $record): array
    {
        $origin = self::externalOrigin($record['url']);

        return Arr::only($record, self::HTTP_FIELDS) + [
            'method' => $this->httpMethod($record),
            'url' => $origin,
            'host' => parse_url($origin, PHP_URL_HOST),
        ];
    }

    /** @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function exceptionDetails(array $record): array
    {
        $class = str_contains($record['class'], '@anonymous') ? 'Throwable' : $record['class'];

        return Arr::only($record, ['line', 'handled', 'php_version', 'laravel_version']) + [
            'class' => $class,
            'message' => '[redacted]',
            'file' => '',
            'code' => '',
            'trace' => '[]',
        ];
    }

    /** @param  array<string, mixed>  $record */
    private function httpMethod(array $record): string
    {
        $method = $record['method'] ?? '';

        return in_array($method, self::HTTP_METHODS, true) ? $method : 'OTHER';
    }
}
