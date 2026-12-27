<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\GetScientificMetrics;
use App\Models\ScientificMetric;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

class GetScientificMetricsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_verified_profile_keeps_missing_metrics_null_and_measured_zeroes_intact(): void
    {
        ScientificMetric::factory()->create([
            'is_active' => true, 'verified_profile_identifier' => 'scopus:123', 'last_error' => 'Internal',
            'documents_count' => null, 'citations_count' => 0, 'h_index' => null, 'i10_index' => null,
            'yearly_citations' => [
                ['year' => 2025, 'citations_count' => null],
                ['year' => 2024, 'citations_count' => 0, 'secret' => 'Internal'],
            ],
        ]);

        $tool = app(GetScientificMetrics::class);
        $result = $tool->handle(new Request(['platform' => 'scopus']));

        $this->assertSame([[
            'platform' => 'scopus', 'documents_count' => null, 'citations_count' => 0,
            'h_index' => null, 'i10_index' => null, 'yearly_citations' => [['year' => 2024, 'citations_count' => 0]],
            'last_successful_at' => null,
        ]], json_decode($result, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame('[]', $tool->handle(new Request(['platform' => 'google_scholar'])));
    }

    public function test_excludes_disabled_and_mismatched_profiles(): void
    {
        ScientificMetric::factory()->create(['is_active' => false, 'verified_profile_identifier' => 'scopus:123']);
        ScientificMetric::factory()->create([
            'is_active' => true, 'platform' => 'google_scholar',
            'profile_url' => 'https://scholar.google.com/citations?user=example',
            'verified_profile_identifier' => 'google_scholar:previous',
        ]);

        $this->assertSame('[]', app(GetScientificMetrics::class)->handle(new Request));
    }
}
