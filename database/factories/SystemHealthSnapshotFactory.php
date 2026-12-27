<?php

namespace Database\Factories;

use App\Models\SystemHealthSnapshot;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SystemHealthSnapshot> */
class SystemHealthSnapshotFactory extends Factory
{
    public function definition(): array
    {
        return [
            'checked_at' => now()->timestamp,
            'payload' => ['services' => ['database' => ['status' => 'unknown']]],
        ];
    }
}
