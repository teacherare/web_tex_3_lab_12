<?php

namespace App\Ai\Tools;

use App\Services\PublicPortfolioService;
use App\Traits\HandlesPortfolioToolRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class GetExperience implements Tool
{
    use HandlesPortfolioToolRequests;

    public function __construct(private readonly PublicPortfolioService $portfolio) {}

    public function description(): string
    {
        return app()->isLocale('uz')
            ? 'Asosiy yoki qo‘shimcha ish joylari, lavozimlar va faoliyat davrlarini qaytaradi.'
            : 'List employment history, organizations, job titles and dates for main or additional roles.';
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'category' => $schema->string()->enum(PublicPortfolioService::ACTIVITY_CATEGORIES),
            'limit' => $this->limitSchema($schema),
        ];
    }

    public function handle(Request $request): string
    {
        $filters = $this->validated($request, [
            'category' => ['string', Rule::in(PublicPortfolioService::ACTIVITY_CATEGORIES)],
            'limit' => self::LIMIT_RULES,
        ]);

        return $this->result($this->portfolio->getExperience(
            $filters['category'] ?? null,
            $filters['limit'] ?? self::DEFAULT_LIMIT,
        ));
    }
}
