<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\SearchPublications;
use App\Models\Publication;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Tools\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SearchPublicationsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_sdk_schema_exposes_public_categories_and_search_limits(): void
    {
        $fields = app(SearchPublications::class)->schema(new JsonSchemaTypeFactory);
        $schema = (new ObjectSchema($fields))->toSchema();

        $this->assertSame(['keyword', 'year', 'category', 'indexed_database', 'limit'], array_keys($schema['properties']));
        $this->assertContains('international_journal', $schema['properties']['category']['enum']);
        $this->assertNotContains('scopus_j', $schema['properties']['category']['enum']);
        $this->assertSame(10, $schema['properties']['limit']['maximum']);
    }

    public function test_filters_before_limiting_and_only_returns_public_metadata_and_id(): void
    {
        app()->setLocale('uz');
        $attributes = [
            'category' => 'international_journal', 'year' => 2024, 'title' => 'Trees',
            'translations' => ['uz' => ['title' => 'Daraxtlar', 'abstract' => 'Qisqa mazmun. Davomi.']],
            'source' => 'Journal', 'pages' => '5-9', 'indexed_database' => 'Scopus, WoS',
        ];
        $paper = Publication::create($attributes + [
            'authors' => 'Private Author', 'citation' => 'Private citation', 'abstract' => 'Private details',
            'pdf_file' => 'article.pdf', 'translation_file' => 'translation.docx', 'word_file' => 'original.doc',
        ]);
        foreach ([
            ['category' => 'national_journal'], ['year' => 2025],
            ['indexed_database' => 'WoS'], ['translations' => null],
        ] as $change) {
            Publication::create($change + $attributes);
        }

        $result = app(SearchPublications::class)->handle(new Request([
            'keyword' => 'Daraxt', 'year' => 2024, 'category' => 'international_journal',
            'indexed_database' => 'Scopus', 'limit' => 1,
        ]));

        $this->assertSame([[
            'id' => $paper->id, 'category' => 'international_journal', 'source' => 'Journal',
            'year' => 2024, 'pages' => '5-9', 'indexed_database' => 'Scopus, WoS',
            'title' => 'Daraxtlar', 'abstract' => 'Qisqa mazmun.',
        ]], json_decode($result, true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_optional_filters_and_limits_work_for_books_in_the_same_public_tab(): void
    {
        $book = Publication::create(['category' => 'book', 'title' => 'Algebra', 'authors' => 'Hidden']);
        foreach (range(1, 6) as $number) {
            Publication::create(['category' => 'handbook', 'title' => 'Handbook '.$number]);
        }
        $tool = app(SearchPublications::class);

        $this->assertCount(5, json_decode($tool->handle(new Request), true, flags: JSON_THROW_ON_ERROR));
        $books = $tool->handle(new Request(['category' => 'book']));
        $this->assertSame([$book->id], array_column(json_decode($books, true, flags: JSON_THROW_ON_ERROR), 'id'));
        $limited = $tool->handle(new Request(['limit' => 2]));
        $this->assertCount(2, json_decode($limited, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame('[]', $tool->handle(new Request(['keyword' => 'Hidden'])));
    }

    /** @return array<string, array{string, mixed}> */
    public static function invalidFilters(): array
    {
        return [
            'empty keyword' => ['keyword', '  '],
            'long keyword' => ['keyword', str_repeat('a', 151)],
            'wildcard' => ['keyword', '%'],
            'non-integer year' => ['year', 2024.5],
            'early year' => ['year', 1900],
            'late year' => ['year', 2156],
            'tab instead of category' => ['category', 'scopus_j'],
            'long index' => ['indexed_database', str_repeat('a', 101)],
            'invalid index' => ['indexed_database', ['Scopus']],
            'zero limit' => ['limit', 0],
            'excessive limit' => ['limit', 11],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function test_rejects_invalid_search_parameters(string $key, mixed $value): void
    {
        $this->expectException(ValidationException::class);

        app(SearchPublications::class)->handle(new Request([$key => $value]));
    }
}
