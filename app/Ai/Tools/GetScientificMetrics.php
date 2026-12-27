<?php

namespace App\Ai\Tools;

use App\Models\ScientificMetric;
use App\Services\PublicPortfolioService;
use App\Traits\HandlesPortfolioToolRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class GetScientificMetrics implements Tool
{
    use HandlesPortfolioToolRequests;

    public function __construct(private readonly PublicPortfolioService $portfolio) {}

    public function description(): string
    {
        return app()->isLocale('uz')
            ? 'Tasdiqlangan ilmiy profillardagi hujjatlar, iqtiboslar, h-indeks, i10-indeks va yillik iqtiboslarni oladi. null qiymat ma’lumot yo‘qligini bildiradi.'
            : 'Get verified researcher metrics by platform, including documents, citations, h-index, i10-index and yearly citations. Null means unavailable.';
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'platform' => $schema->string()->enum(ScientificMetric::PLATFORMS),
        ];
    }

    public function handle(Request $request): string
    {
        $filters = $this->validated($request, [
            'platform' => ['string', Rule::in(ScientificMetric::PLATFORMS)],
        ]);

        return $this->result($this->portfolio->getScientificMetrics($filters['platform'] ?? null));
    }
}
