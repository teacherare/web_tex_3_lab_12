<?php

namespace App\Ai\Tools;

use App\Services\PublicPortfolioService;
use App\Traits\HandlesPortfolioToolRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class SearchOnlineBooks implements Tool
{
    use HandlesPortfolioToolRequests;

    public function __construct(private readonly PublicPortfolioService $portfolio) {}

    public function description(): string
    {
        return app()->isLocale('uz')
            ? 'Faol onlayn kitoblarni sarlavha, do‘kon yoki qisqa tavsif bo‘yicha qidiradi.'
            : 'Search the active online bookstore listings by book title, store or description.';
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'keyword' => $schema->string()->min(1)->max(150),
            'limit' => $this->limitSchema($schema),
        ];
    }

    public function handle(Request $request): string
    {
        $filters = $this->validated($request, [
            'keyword' => self::KEYWORD_RULES,
            'limit' => self::LIMIT_RULES,
        ]);

        return $this->result($this->portfolio->searchOnlineBooks(
            $filters['keyword'] ?? '',
            $filters['limit'] ?? self::DEFAULT_LIMIT,
        ));
    }
}
