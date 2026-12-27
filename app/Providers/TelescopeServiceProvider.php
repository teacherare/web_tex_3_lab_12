<?php

namespace App\Providers;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeApplicationServiceProvider;

class TelescopeServiceProvider extends TelescopeApplicationServiceProvider
{
    public function register(): void
    {
        Telescope::filter(function (IncomingEntry $entry): bool {
            $content = $entry->content;

            $entry->content = match ($entry->type) {
                EntryType::REQUEST => Arr::only($content, ['method', 'response_status', 'duration', 'memory']) + [
                    'uri' => request()->route()?->uri() ?? '[unmatched route]',
                    'headers' => [],
                    'payload' => [],
                    'session' => [],
                    'response_headers' => [],
                    'response' => '[redacted]',
                ],
                EntryType::QUERY => Arr::only($content, ['driver', 'time', 'slow', 'line']) + [
                    'sql' => $this->queryOperation($content['sql']),
                    'bindings' => [],
                    'file' => basename($content['file']),
                    'hash' => $this->queryGroup('query', $content['hash'] ?? null),
                    'connection' => $this->queryGroup('connection', $content['connection'] ?? null),
                ],
                EntryType::EXCEPTION => Arr::only($content, ['class', 'line']) + [
                    'file' => basename($content['file']),
                    'message' => $content['class'],
                    'context' => [],
                    'trace' => [],
                    'line_preview' => [],
                ],
                EntryType::LOG => Arr::only($content, ['level']) + [
                    'message' => '[redacted]',
                    'context' => [],
                ],
                EntryType::JOB => Arr::only($content, ['name', 'status', 'tries', 'timeout']) + [
                    'data' => [],
                ],
                EntryType::CACHE => Arr::only($content, ['type', 'expiration']) + [
                    'key' => '[redacted]',
                ],
                default => [],
            };

            $entry->tags = [];
            $entry->user = null;
            $entry->withFamilyHash(null);

            return $entry->content !== [];
        });
    }

    private function queryGroup(string $scope, ?string $value): string
    {
        $key = config('app.key');

        if ($value === null || $value === '' || ! is_string($key) || $key === '') {
            return (string) Str::uuid();
        }

        return hash_hmac('sha256', "telescope:{$scope}:{$value}", $key);
    }

    private function queryOperation(string $sql): string
    {
        preg_match('/^\s*(select|insert|update|delete|replace|with|create|alter|drop|pragma)\b/i', $sql, $matches);

        return strtoupper($matches[1] ?? 'SQL');
    }
}
