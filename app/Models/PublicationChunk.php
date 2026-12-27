<?php

namespace App\Models;

use Database\Factories\PublicationChunkFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['text', 'file_hash'])]
class PublicationChunk extends Model
{
    /** @use HasFactory<PublicationChunkFactory> */
    use HasFactory;

    public function publication(): BelongsTo
    {
        return $this->belongsTo(Publication::class);
    }

    protected function casts(): array
    {
        return ['chunk_index' => 'integer'];
    }
}
