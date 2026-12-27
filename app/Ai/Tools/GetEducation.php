<?php

namespace App\Ai\Tools;

use App\Services\PublicPortfolioService;
use App\Traits\HandlesPortfolioToolRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class GetEducation implements Tool
{
    use HandlesPortfolioToolRequests;

    public function __construct(private readonly PublicPortfolioService $portfolio) {}

    public function description(): string
    {
        return app()->isLocale('uz')
            ? 'Ta’lim bosqichlari, o‘quv muassasalari, mutaxassisliklar va o‘qish yillarini xronologik tartibda qaytaradi.'
            : 'List degrees, schools, specialities and study years in chronological order.';
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $this->limitSchema($schema),
        ];
    }

    public function handle(Request $request): string
    {
        $filters = $this->validated($request, [
            'limit' => self::LIMIT_RULES,
        ]);

        return $this->result($this->portfolio->getEducation($filters['limit'] ?? self::DEFAULT_LIMIT));
    }
}
