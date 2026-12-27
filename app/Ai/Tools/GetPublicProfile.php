<?php

namespace App\Ai\Tools;

use App\Services\PublicPortfolioService;
use App\Traits\HandlesPortfolioToolRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class GetPublicProfile implements Tool
{
    use HandlesPortfolioToolRequests;

    public function __construct(private readonly PublicPortfolioService $portfolio) {}

    public function description(): string
    {
        return app()->isLocale('uz')
            ? 'Portfolio egasining hozirgi kasbiy lavozimi va qisqa tanishtiruvini qaytaradi.'
            : 'Get the current professional position and short introduction of the portfolio owner.';
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): string
    {
        $this->validated($request);

        return $this->result($this->portfolio->getPublicProfile());
    }
}
