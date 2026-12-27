<?php

namespace Database\Factories;

use App\Models\Publication;
use App\Models\PublicationChunk;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PublicationChunk>
 */
class PublicationChunkFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $text = fake()->sentence();

        return [
            'publication_id' => static fn (): int => Publication::create([
                'category' => 'book', 'title' => fake()->sentence(3),
            ])->id,
            'document_type' => 'word_file',
            'chunk_index' => 0,
            'text' => $text,
            'file_hash' => hash('sha256', $text),
        ];
    }
}
