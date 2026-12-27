<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\GetPublicationStatistics;
use App\Models\Publication;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

class GetPublicationStatisticsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_counts_only_publications_in_the_requested_scopus_section(): void
    {
        Publication::create(['title' => 'Paper', 'category' => 'international_journal', 'indexed_database' => 'Scopus', 'year' => 2024]);
        Publication::create(['title' => 'Other', 'category' => 'international_journal', 'year' => 2024]);
        Publication::create(['title' => 'Talk', 'category' => 'national_conference', 'indexed_database' => 'Scopus', 'year' => 2024]);

        $tool = app(GetPublicationStatistics::class);
        $stats = $tool->handle(new Request(['tab' => 'scopus_j']));

        $this->assertSame([
            'total' => 1, 'scopus' => 1, 'by_year' => [2024 => 1],
            'by_category' => ['international_journal' => 1], 'by_indexed_database' => ['Scopus' => 1],
        ], json_decode($stats, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(3, json_decode($tool->handle(new Request), true, flags: JSON_THROW_ON_ERROR)['total']);
    }
}
