<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\GetExperience;
use App\Models\Experience;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

class GetExperienceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_filters_roles_before_applying_the_limit(): void
    {
        foreach (['additional', 'main'] as $category) {
            Experience::create([
                'category' => $category, 'organization' => 'Institute', 'position' => 'Tutor',
                'is_current' => true, 'start_date' => '2022-04-01', 'description' => 'Teaching. More.',
            ]);
        }

        $result = app(GetExperience::class)->handle(new Request(['category' => 'additional', 'limit' => 1]));

        $this->assertSame([[
            'category' => 'additional', 'start_date' => '2022-04-01', 'end_date' => null,
            'is_current' => true, 'organization' => 'Institute', 'position' => 'Tutor', 'description' => 'Teaching.',
        ]], json_decode($result, true, flags: JSON_THROW_ON_ERROR));
    }
}
