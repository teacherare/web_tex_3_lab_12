<?php

namespace App\Services;

use Illuminate\Queue\Events\JobFailed;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\EntryUpdate;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\Watchers\JobWatcher;

class TelescopeJobWatcher extends JobWatcher
{
    public function recordFailedJob(JobFailed $event): void
    {
        if (! Telescope::isRecording()) {
            return;
        }

        $uuid = $event->job->payload()['telescope_uuid'] ?? null;

        if (! $uuid) {
            return;
        }

        Telescope::recordUpdate(EntryUpdate::make($uuid, EntryType::JOB, [
            'status' => 'failed',
            'exception' => [
                'message' => $event->exception::class,
                'line' => $event->exception->getLine(),
                'trace' => [],
                'line_preview' => [],
            ],
        ])->addTags(['failed']));
    }

    protected function defaultJobData($connection, $queue, array $payload, array $data): array
    {
        $command = $payload['data']['command'] ?? null;

        return [
            'name' => is_object($command) ? $command::class : '[job]',
            'tries' => $payload['maxTries'],
            'timeout' => $payload['timeout'],
            'data' => [],
        ];
    }

    protected function data(array $payload): array
    {
        return [];
    }

    protected function tags(array $payload): array
    {
        return [];
    }

    protected function updateBatch($payload): void
    {
        // Batch updates can include caller-provided names and options.
    }
}
