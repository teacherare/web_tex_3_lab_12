<?php

namespace App\Traits;

use App\Services\PublicPortfolioService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;

trait HandlesPortfolioToolRequests
{
    private const DEFAULT_LIMIT = 5;

    private const LIMIT_RULES = ['integer:strict', 'min:1', 'max:'.PublicPortfolioService::MAX_RESULTS];

    private const SEARCH_TEXT_RULES = ['string', 'not_regex:/[%_\\\\]/'];

    private const KEYWORD_RULES = [...self::SEARCH_TEXT_RULES, 'max:150'];

    private const YEAR_RULES = ['integer:strict', 'between:1901,2155'];

    private function limitSchema(JsonSchema $schema): Type
    {
        return $schema->integer()->min(1)->max(PublicPortfolioService::MAX_RESULTS);
    }

    /**
     * @param  array<string, list<string|object>>  $rules
     * @return array<string, string|int>
     */
    private function validated(Request $request, array $rules = []): array
    {
        if (array_diff_key($request->all(), $rules)) {
            throw ValidationException::withMessages([
                'arguments' => app()->isLocale('uz') ? 'Noma’lum parametr.' : 'Unknown parameter.',
            ]);
        }

        return $request->validate(array_map(
            static fn (array $field): array => in_array('required', $field, true)
                ? $field
                : ['sometimes', 'required', ...$field],
            $rules,
        ));
    }

    /** @param  array<array-key, mixed>|null  $data */
    private function result(?array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
