<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\GetPublicPageLinks;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

class GetPublicPageLinksTest extends TestCase
{
    public function test_lists_only_public_pages_or_returns_a_single_selected_target(): void
    {
        $tool = app(GetPublicPageLinks::class);

        $pages = $tool->handle(new Request);
        $books = $tool->handle(new Request(['page' => 'home', 'fragment' => 'online-books']));
        $papers = $tool->handle(new Request(['page' => 'pub', 'tab' => 'scopus_j', 'year' => 2025, 'q' => 'Graph theory']));

        $this->assertSame(['home', 'edu', 'exp', 'pub', 'teach', 'stud', 'other', 'conn'],
            array_keys(json_decode($pages, true, flags: JSON_THROW_ON_ERROR)));
        $this->assertSame(['home' => route('home').'#online-books'], json_decode($books, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(['pub' => route('pub').'?tab=scopus_j&year=2025&q=Graph%20theory#scopus_j'],
            json_decode($papers, true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_never_outputs_file_links_or_unapproved_page_parameters(): void
    {
        $tool = app(GetPublicPageLinks::class);

        $this->assertSame('[]', $tool->handle(new Request(['page' => 'pub', 'q' => 'paper.pdf'])));
        $this->assertSame('[]', $tool->handle(new Request(['page' => 'home', 'fragment' => 'https://example.org'])));
        $this->assertSame('[]', $tool->handle(new Request(['page' => 'conn', 'year' => 2024])));
        $this->assertSame('[]', $tool->handle(new Request(['tab' => 'scopus_j'])));
    }
}
