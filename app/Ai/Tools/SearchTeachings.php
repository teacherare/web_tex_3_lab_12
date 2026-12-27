<?php

namespace App\Ai\Tools;

use App\Services\PublicPortfolioService;
use App\Traits\HandlesPortfolioToolRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class SearchTeachings implements Tool
{
    use HandlesPortfolioToolRequests;

    public function __construct(private readonly PublicPortfolioService $portfolio) {}

    public function description(): string
    {
        return app()->isLocale('uz')
            ? 'O‘qitiladigan asosiy va qo‘shimcha fanlarni nomi yoki qisqa tavsifi bo‘yicha qidiradi.'
            : 'Search courses taught by subject name or short description. Filter by main or additional courses.';
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'keyword' => $schema->string()->min(1)->max(150),
            'category' => $schema->string()->enum(PublicPortfolioService::ACTIVITY_CATEGORIES),
            'limit' => $this->limitSchema($schema),
        ];
    }

    public function handle(Request $request): string
    {
        $filters = $this->validated($request, [
            'keyword' => self::KEYWORD_RULES,
            'category' => ['string', Rule::in(PublicPortfolioService::ACTIVITY_CATEGORIES)],
            'limit' => self::LIMIT_RULES,
        ]);

        return $this->result($this->portfolio->searchTeachings(
            $filters['keyword'] ?? '',
            $filters['category'] ?? null,
            $filters['limit'] ?? self::DEFAULT_LIMIT,
        ));
    }
}
