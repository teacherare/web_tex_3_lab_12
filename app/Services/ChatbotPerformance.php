<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Log;

class ChatbotPerformance
{
    private ?float $acceptedAt = null;

    /** @var array<string, float|int|string|null> */
    private array $metrics = [];

    private ?int $geminiStarted = null;

    public function start(string $id, float $acceptedAt, float $dispatchedAt): void
    {
        if (! $this->enabled()) {
            return;
        }

        $this->acceptedAt = $acceptedAt;
        $this->metrics = [
            'request_id' => $id,
            'queue_wait_ms' => (microtime(true) - $dispatchedAt) * 1000,
            'ttft_ms' => null,
            'gemini_first_delta_ms' => null,
            'gemini_requests' => 0,
            'gemini_headers_ms' => 0,
            'gemini_attempts' => 0,
            'gemini_attempt_ms' => 0,
            'tools' => 0,
            'tools_ms' => 0,
            'rag_calls' => 0,
            'rag_ms' => 0,
            'sha256_checks' => 0,
            'sha256_ms' => 0,
            'sql_queries' => 0,
            'sql_ms' => 0,
        ];
    }

    public function accepted(string $id, float $startedAt): void
    {
        if ($this->enabled()) {
            Log::info('chatbot.accepted', ['request_id' => $id, 'http_ms' => round((microtime(true) - $startedAt) * 1000, 2)]);
        }
    }

    public function first(string $metric): void
    {
        if ($this->acceptedAt !== null) {
            $this->metrics[$metric] ??= $this->elapsed();
        }
    }

    public function measure(string $count, string $duration, Closure $callback): mixed
    {
        if ($this->acceptedAt === null) {
            return $callback();
        }

        $started = hrtime(true);
        try {
            return $callback();
        } finally {
            $this->record($count, $duration, (hrtime(true) - $started) / 1e6);
        }
    }

    public function record(string $count, string $duration, ?float $milliseconds): void
    {
        if ($this->acceptedAt !== null) {
            $this->metrics[$count]++;
            $this->metrics[$duration] += $milliseconds ?? 0;
        }
    }

    public function geminiSending(string $url): void
    {
        if ($this->acceptedAt !== null && $this->isGemini($url)) {
            $this->geminiStarted = hrtime(true);
        }
    }

    public function geminiReceived(?string $url = null): void
    {
        if ($this->geminiStarted !== null && ($url === null || $this->isGemini($url))) {
            $this->record('gemini_requests', 'gemini_headers_ms', (hrtime(true) - $this->geminiStarted) / 1e6);
            $this->geminiStarted = null;
        }
    }

    private function isGemini(string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) && (bool) preg_match('~(?:/interactions|:(?:streamGenerateContent|generateContent))$~', $path);
    }

    public function finish(string $outcome): void
    {
        if ($this->acceptedAt === null) {
            return;
        }

        $this->geminiReceived();
        $metrics = $this->metrics + ['outcome' => $outcome, 'total_ms' => $this->elapsed()];
        $this->acceptedAt = null;
        $this->metrics = [];

        Log::info('chatbot.performance', array_map(
            static fn (mixed $value): mixed => is_float($value) ? round($value, 2) : $value,
            $metrics,
        ));
    }

    private function enabled(): bool
    {
        return app()->environment('local', 'testing') && config('portfolio.chatbot.performance');
    }

    private function elapsed(): float
    {
        return (microtime(true) - $this->acceptedAt) * 1000;
    }
}
