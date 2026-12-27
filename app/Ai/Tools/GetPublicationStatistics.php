<?php

namespace App\Ai\Tools;

use App\Models\Publication;
use App\Services\PublicPortfolioService;
use App\Traits\HandlesPortfolioToolRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class GetPublicationStatistics implements Tool
{
    use HandlesPortfolioToolRequests;

    public function __construct(private readonly PublicPortfolioService $portfolio) {}

    public function description(): string
    {
        return app()->isLocale('uz')
            ? 'Saytdagi nashrlar sonini jami, Scopus, yil, kategoriya va ilmiy baza bo‘yicha hisoblaydi. Muayyan bo‘lim uchun tab tanlang.'
            : 'Count portfolio publications overall, in Scopus, and by year, category and index. Optionally narrow the counts to a publication tab.';
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'tab' => $schema->string()->enum(array_keys(Publication::PUBLIC_TABS)),
        ];
    }

    public function handle(Request $request): string
    {
        $filters = $this->validated($request, [
            'tab' => ['string', Rule::in(array_keys(Publication::PUBLIC_TABS))],
        ]);

        return $this->result($this->portfolio->getPublicationStatistics($filters['tab'] ?? null));
    }
}
