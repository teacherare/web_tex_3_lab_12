<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\GetPublicStatistics;
use App\Models\PageView;
use Database\Factories\Lab7MessageFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

class GetPublicStatisticsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_returns_site_counters_without_message_text_or_author_even_with_consent(): void
    {
        config(['portfolio.site_launch_date' => '2025-02-01', 'session.driver' => 'array']);
        PageView::query()->whereKey(1)->update(['views' => 21]);
        Lab7MessageFactory::new()->create(['show_author' => true, 'ism' => 'Private', 'xabar' => 'Secret']);

        $result = app(GetPublicStatistics::class)->handle(new Request);

        $this->assertSame([
            'last_update_date' => null, 'message_count' => 1, 'site_launch_date' => '2025-02-01',
            'total_views' => 21, 'online_users' => 0,
        ], json_decode($result, true, flags: JSON_THROW_ON_ERROR));
    }
}
