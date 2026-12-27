<?php

namespace App\Ai\Tools;

use App\Services\PublicPortfolioService;
use App\Traits\HandlesPortfolioToolRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class GetStudentStatistics implements Tool
{
    use HandlesPortfolioToolRequests;

    public function __construct(private readonly PublicPortfolioService $portfolio) {}

    public function description(): string
    {
        return app()->isLocale('uz')
            ? 'Saytda e’lon qilingan talabalar sonini jami va bakalavr, magistr hamda boshqa toifalar bo‘yicha qaytaradi.'
            : 'Count publicly listed students overall and by bachelor, master and other categories. Only aggregate counts are available.';
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): string
    {
        $this->validated($request);

        return $this->result($this->portfolio->getStudentStatistics());
    }
}
