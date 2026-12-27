<?php

namespace App\Services;

use RuntimeException;

class ChatbotExecutionContext
{
    public ?string $owner = null;

    public ?string $rootUrl = null;

    public ?int $generationDeadline = null;

    /** @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function limitHttpOptions(array $options): array
    {
        if ($this->generationDeadline === null) {
            return $options;
        }

        $remaining = ($this->generationDeadline - hrtime(true)) / 1_000_000_000;
        if ($remaining < 0.001) {
            throw new RuntimeException('Chatbot generation reached its time limit.');
        }

        $timeout = min($remaining, (float) (($options['timeout'] ?? 0) ?: $remaining));
        $options['timeout'] = $timeout;
        $options['connect_timeout'] = min($timeout, (float) (($options['connect_timeout'] ?? 0) ?: $timeout));
        $options['read_timeout'] = min($timeout, (float) (($options['read_timeout'] ?? 0) ?: $timeout));

        return $options;
    }
}
