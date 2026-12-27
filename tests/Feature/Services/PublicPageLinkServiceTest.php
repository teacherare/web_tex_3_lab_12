<?php

namespace Tests\Feature\Services;

use App\Services\PublicPageLinkService;
use App\Services\PublicPortfolioService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicPageLinkServiceTest extends TestCase
{
    public function test_lists_only_the_eight_public_portfolio_routes(): void
    {
        $links = app(PublicPortfolioService::class)->getPublicPageLinks();

        $this->assertSame([
            'home' => route('home'),
            'edu' => route('edu'),
            'exp' => route('exp'),
            'pub' => route('pub'),
            'teach' => route('teach'),
            'stud' => route('stud'),
            'other' => route('other'),
            'conn' => route('conn'),
        ], $links);
    }

    public function test_links_to_public_sections_and_selects_the_publication_tab_on_the_server(): void
    {
        $service = app(PublicPageLinkService::class);

        $this->assertSame(route('home').'#online-books', $service->link('home', 'online-books'));
        $this->assertSame(route('pub').'?tab=scopus_k&year=2025&q=Graph%20theory#scopus_k',
            $service->link('pub', tab: 'scopus_k', year: 2025, q: 'Graph theory'));
        $this->assertSame(route('pub').'?tab=book_chapter#book_chapter', $service->link('pub', 'book_chapter'));
    }

    /** @return array<string, array{string, ?string, ?string, ?int, ?string}> */
    public static function forbiddenLinks(): array
    {
        return [
            'admin' => ['admin.dashboard', null, null, null, null],
            'auth' => ['login', null, null, null, null],
            'file' => ['/storage/file.pdf', null, null, null, null],
            'external' => ['https://example.org', null, null, null, null],
            'private section' => ['other', 'oila', null, null, null],
            'cross-page fragment' => ['edu', 'online-books', null, null, null],
            'query on contact' => ['conn', null, null, null, 'topic'],
            'invalid tab' => ['pub', null, 'admin', null, null],
            'conflicting tab' => ['pub', 'scopus_k', 'scopus_j', null, null],
            'invalid year' => ['pub', null, null, 2156, null],
            'file in query' => ['pub', null, null, null, 'paper.pdf'],
            'injected parameter' => ['pub', null, null, null, 'test&url=https://example.org'],
            'phone' => ['pub', null, null, null, '998 90 123 45 67'],
        ];
    }

    #[DataProvider('forbiddenLinks')]
    public function test_rejects_unsafe_pages_or_parameters(string $page, ?string $fragment, ?string $tab, ?int $year, ?string $q): void
    {
        $this->assertNull(app(PublicPageLinkService::class)->link($page, $fragment, $tab, $year, $q));
    }
}
