<?php

namespace App\Jobs;

use App\Services\PublicationIndexService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class IndexPublicationDocument implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 1;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly int $publicationId,
        public readonly string $field,
        public readonly string $fileHash,
    ) {}

    public function uniqueId(): string
    {
        return $this->publicationId.':'.$this->field.':'.$this->fileHash;
    }

    public function handle(PublicationIndexService $index): void
    {
        $index->index($this->publicationId, $this->field, $this->fileHash);
    }
}
