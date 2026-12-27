<?php

namespace App\Ai\Tools;

use App\Services\PublicPortfolioService;
use App\Traits\HandlesPortfolioToolRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class GetPublicStatistics implements Tool
{
    use HandlesPortfolioToolRequests;

    public function __construct(private readonly PublicPortfolioService $portfolio) {}

    public function description(): string
    {
        return app()->isLocale('uz')
            ? 'Sayt ishga tushgan va yangilangan sanalar, ko‘rishlar, xabarlar va onlayn foydalanuvchilar sonini qaytaradi.'
            : 'Get site launch and update dates, page views, message count and online visitor count.';
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): string
    {
        $this->validated($request);

        return $this->result($this->portfolio->getPublicStatistics());
    }
}
