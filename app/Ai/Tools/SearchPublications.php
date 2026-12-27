<?php

namespace App\Ai\Tools;

use App\Services\PublicPortfolioService;
use App\Traits\HandlesPortfolioToolRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class SearchPublications implements Tool
{
    use HandlesPortfolioToolRequests;

    public function __construct(private readonly PublicPortfolioService $portfolio) {}

    public function description(): string
    {
        return app()->isLocale('uz')
            ? 'Ilmiy nashrlarni sarlavha, manba, yil, kategoriya va indeks bo‘yicha qidiradi. Har bir natijada nashr identifikatori va bibliografik ma’lumotlar bor.'
            : 'Search public scientific publications by title or source, year, category and index. Each result includes its publication ID.';
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'keyword' => $schema->string()->min(1)->max(150)
                ->description(app()->isLocale('uz') ? 'Sarlavha yoki manbadagi so‘zlar' : 'Title or source keywords'),
            'year' => $schema->integer()->min(1901)->max(2155),
            'category' => $schema->string()->enum($this->portfolio->publicationCategories()),
            'indexed_database' => $schema->string()->min(1)->max(100)
                ->description(app()->isLocale('uz') ? 'Scopus, Web of Science yoki boshqa baza' : 'Scopus, Web of Science or another index'),
            'limit' => $this->limitSchema($schema),
        ];
    }

    public function handle(Request $request): string
    {
        $filters = $this->validated($request, [
            'keyword' => self::KEYWORD_RULES,
            'year' => self::YEAR_RULES,
            'category' => ['string', Rule::in($this->portfolio->publicationCategories())],
            'indexed_database' => [...self::SEARCH_TEXT_RULES, 'max:100'],
            'limit' => self::LIMIT_RULES,
        ]);

        $results = $this->portfolio->searchPublications(
            term: $filters['keyword'] ?? '',
            year: $filters['year'] ?? null,
            indexedDatabase: $filters['indexed_database'] ?? null,
            limit: $filters['limit'] ?? self::DEFAULT_LIMIT,
            category: $filters['category'] ?? null,
        );

        return $this->result($results);
    }
}
