<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\GetPublicAchievements;
use App\Models\Other;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

class GetPublicAchievementsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_family_entries_and_images_are_excluded_even_without_a_filter(): void
    {
        Other::create(['category' => 'family', 'title' => 'Private']);
        Other::create(['category' => 'interest', 'title' => 'Chess', 'image' => 'photo.jpg']);
        Other::create(['category' => 'achievement', 'title' => 'Award', 'event_date' => '2024-05-02']);

        $tool = app(GetPublicAchievements::class);
        $all = $tool->handle(new Request);
        $filtered = $tool->handle(new Request(['category' => 'interest']));

        $this->assertSame(['Award', 'Chess'], array_column(json_decode($all, true, flags: JSON_THROW_ON_ERROR), 'title'));
        $this->assertSame([[
            'category' => 'interest', 'event_date' => null, 'title' => 'Chess', 'description' => null,
        ]], json_decode($filtered, true, flags: JSON_THROW_ON_ERROR));
    }
}
