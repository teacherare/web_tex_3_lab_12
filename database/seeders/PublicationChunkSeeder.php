<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

class PublicationChunkSeeder extends Seeder
{
    /**
     * Derive the index from authorized documents only.
     */
    public function run(): void
    {
        if (Artisan::call('publications:index') !== 0) {
            throw new RuntimeException('Publication index preparation failed.');
        }
    }
}
