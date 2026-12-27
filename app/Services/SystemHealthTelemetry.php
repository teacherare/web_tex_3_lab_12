<?php

namespace App\Services;

use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

class SystemHealthTelemetry
{
    /** @param array{requests?: int, duration_ms?: int, server_errors?: int, exceptions?: int, failed_jobs?: int} $increments */
    public function record(array $increments): void
    {
        if (! config('system-health.telemetry_enabled') || $increments === []) {
            return;
        }

        rescue(function () use ($increments): void {
            $bucket = self::bucket(now()->timestamp);
            $table = DB::table('system_health_buckets');
            $grammar = $table->getGrammar();
            $target = $grammar->wrapTable('system_health_buckets');
            $updates = [];

            foreach ($increments as $counter => $increment) {
                $column = $grammar->wrap($counter);
                $updates[$counter] = DB::raw($target.'.'.$column.' + '.(int) $increment);
            }

            $table->upsert(['bucket' => $bucket] + $increments, ['bucket'], $updates);
        }, report: false);
    }

    public static function bucket(int $timestamp): int
    {
        return intdiv($timestamp, 300) * 300;
    }

    public function observeHttp(callable $next): Closure
    {
        return function (RequestInterface $request, array $options) use ($next): PromiseInterface {
            if (! config('system-health.telemetry_enabled')) {
                return $next($request, $options);
            }

            $host = strtolower($request->getUri()->getHost());
            $geminiHost = parse_url((string) config('ai.providers.gemini.url'), PHP_URL_HOST);
            $service = match ($host) {
                'generativelanguage.googleapis.com', strtolower((string) $geminiHost) => 'gemini',
                'scholar.google.com' => 'scholar',
                default => 'external_web',
            };
            $started = hrtime(true);

            try {
                return $next($request, $options)->then(
                    function (ResponseInterface $response) use ($service, $started): ResponseInterface {
                        $this->outbound($service, $started, $response->getStatusCode());

                        return $response;
                    },
                    function (mixed $reason) use ($service, $started): PromiseInterface {
                        $this->outbound($service, $started, null);

                        return Create::rejectionFor($reason);
                    },
                );
            } catch (Throwable $exception) {
                $this->outbound($service, $started, null);

                throw $exception;
            }
        };
    }

    private function outbound(string $service, int $started, ?int $code): void
    {
        $this->save($service, [
            'at' => now()->timestamp,
            'ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            'code' => $code,
        ]);
    }

    public function ensureDirectory(): string
    {
        $directory = config('system-health.directory');
        File::ensureDirectoryExists($directory, 0700);

        return $directory;
    }

    public function load(string $key): ?array
    {
        return rescue(function () use ($key): ?array {
            $path = config('system-health.directory').'/'.$key.'.json';

            return is_file($path) ? json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR) : null;
        }, report: false);
    }

    public function save(string $key, array $payload): bool
    {
        return rescue(function () use ($key, $payload): bool {
            File::replace($this->ensureDirectory().'/'.$key.'.json', json_encode($payload, JSON_THROW_ON_ERROR), 0600);

            return true;
        }, false, report: false);
    }

    public function prune(int $before): void
    {
        rescue(function () use ($before): void {
            foreach (glob($this->ensureDirectory().'/*.json') ?: [] as $path) {
                if (basename($path) === SystemHealthNotifications::STATE_FILE.'.json') {
                    continue;
                }

                clearstatcache(true, $path);
                if (filemtime($path) < $before) {
                    File::delete($path);
                }
            }
        }, report: false);
    }
}
