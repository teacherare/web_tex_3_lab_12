<?php

namespace Database\Seeders;

use App\Models\SystemHealthSnapshot;
use Illuminate\Database\Seeder;

class SystemHealthSnapshotSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('testing')) {
            SystemHealthSnapshot::factory()->create();
        }
    }
}
