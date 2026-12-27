<?php

namespace App\Ai\Tools;

use App\Services\PublicPortfolioService;
use App\Traits\HandlesPortfolioToolRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class GetPublicAchievements implements Tool
{
    use HandlesPortfolioToolRequests;

    public function __construct(private readonly PublicPortfolioService $portfolio) {}

    public function description(): string
    {
        return app()->isLocale('uz')
            ? 'Ommaviy yutuqlar yoki qiziqishlarni sana va qisqa tavsif bilan qaytaradi.'
            : 'List public achievements or interests with dates and short summaries.';
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'category' => $schema->string()->enum(PublicPortfolioService::ACHIEVEMENT_CATEGORIES),
            'limit' => $this->limitSchema($schema),
        ];
    }

    public function handle(Request $request): string
    {
        $filters = $this->validated($request, [
            'category' => ['string', Rule::in(PublicPortfolioService::ACHIEVEMENT_CATEGORIES)],
            'limit' => self::LIMIT_RULES,
        ]);

        return $this->result($this->portfolio->getPublicAchievements(
            $filters['category'] ?? null,
            $filters['limit'] ?? self::DEFAULT_LIMIT,
        ));
    }
}
