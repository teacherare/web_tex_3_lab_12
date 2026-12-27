<?php

namespace App\Ai\Tools;

use App\Models\Publication;
use App\Services\PublicPageLinkService;
use App\Traits\HandlesPortfolioToolRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class GetPublicPageLinks implements Tool
{
    use HandlesPortfolioToolRequests;

    public function __construct(private readonly PublicPageLinkService $pages) {}

    public function description(): string
    {
        return app()->isLocale('uz')
            ? 'Ommaviy portfolio sahifalariga havolalar beradi. Barcha sahifalar uchun parametrlarni bo‘sh qoldiring. Nashrlarni filtrlash uchun pub tanlang.'
            : 'Get navigation links to public portfolio pages. Omit arguments for all pages. Use pub for filtered publication links.';
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->string()->enum(array_keys(PublicPageLinkService::FRAGMENTS)),
            'fragment' => $schema->string()->enum(array_merge(...array_values(PublicPageLinkService::FRAGMENTS)))
                ->description(app()->isLocale('uz') ? 'Tanlangan sahifa bo‘limi' : 'Section on the selected page'),
            'tab' => $schema->string()->enum(array_keys(Publication::PUBLIC_TABS)),
            'year' => $schema->integer()->min(1901)->max(2155),
            'q' => $schema->string()->min(1)->max(150)
                ->description(app()->isLocale('uz') ? 'Nashrlar sahifasidagi qidiruv matni' : 'Publication search text for the pub page'),
        ];
    }

    public function handle(Request $request): string
    {
        $filters = $this->validated($request, [
            'page' => ['string', Rule::in(array_keys(PublicPageLinkService::FRAGMENTS))],
            'fragment' => ['string', 'max:50'],
            'tab' => ['string', Rule::in(array_keys(Publication::PUBLIC_TABS))],
            'year' => self::YEAR_RULES,
            'q' => self::KEYWORD_RULES,
        ]);

        if ($filters === []) {
            return $this->result($this->pages->links());
        }

        $page = $filters['page'] ?? null;
        if ($page === null) {
            return $this->result([]);
        }

        $link = $this->pages->link(...$filters);

        return $this->result($link === null ? [] : [$page => $link]);
    }
}
