<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\SearchOnlineBooks;
use App\Models\OnlineBook;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

class SearchOnlineBooksTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_finds_active_books_by_translated_description_without_store_urls(): void
    {
        app()->setLocale('uz');
        OnlineBook::factory()->create(['title' => 'Graf', 'is_active' => false]);
        OnlineBook::factory()->create([
            'is_active' => true, 'title' => 'Trees', 'cover_image' => 'cover.jpg',
            'translations' => ['uz' => ['description' => 'Graf nazariyasi. Batafsil.']],
        ]);
        OnlineBook::factory()->create(['is_active' => true, 'title' => 'Physics', 'description' => 'Motion.']);

        $result = app(SearchOnlineBooks::class)->handle(new Request(['keyword' => 'Graf']));

        $this->assertSame([[
            'title' => 'Trees', 'store_name' => 'Example Books', 'description' => 'Graf nazariyasi.',
        ]], json_decode($result, true, flags: JSON_THROW_ON_ERROR));
    }
}
