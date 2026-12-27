<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\GetEducation;
use App\Ai\Tools\GetExperience;
use App\Ai\Tools\GetPublicAchievements;
use App\Ai\Tools\GetPublicationStatistics;
use App\Ai\Tools\GetPublicPageLinks;
use App\Ai\Tools\GetPublicProfile;
use App\Ai\Tools\GetPublicStatistics;
use App\Ai\Tools\GetScientificMetrics;
use App\Ai\Tools\GetStudentStatistics;
use App\Ai\Tools\SearchOnlineBooks;
use App\Ai\Tools\SearchPublications;
use App\Ai\Tools\SearchTeachings;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Tools\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PortfolioToolsTest extends TestCase
{
    /** @return array<string, array{class-string<Tool>, list<string>, array<string, mixed>}> */
    public static function tools(): array
    {
        return [
            'profile' => [GetPublicProfile::class, [], ['phone' => true]],
            'education' => [GetEducation::class, ['limit'], ['limit' => 11]],
            'experience' => [GetExperience::class, ['category', 'limit'], ['category' => 'private']],
            'publications' => [SearchPublications::class, ['keyword', 'year', 'category', 'indexed_database', 'limit'], ['pdf_file' => 'paper.pdf']],
            'publication counts' => [GetPublicationStatistics::class, ['tab'], ['tab' => 'hidden']],
            'courses' => [SearchTeachings::class, ['keyword', 'category', 'limit'], ['keyword' => '%']],
            'students' => [GetStudentStatistics::class, [], ['user_id' => 10]],
            'achievements' => [GetPublicAchievements::class, ['category', 'limit'], ['category' => 'family']],
            'metrics' => [GetScientificMetrics::class, ['platform'], ['platform' => 'unverified']],
            'books' => [SearchOnlineBooks::class, ['keyword', 'limit'], ['keyword' => str_repeat('x', 151)]],
            'site counters' => [GetPublicStatistics::class, [], ['latest_commenter' => true]],
            'page links' => [GetPublicPageLinks::class, ['page', 'fragment', 'tab', 'year', 'q'], ['page' => 'admin.dashboard']],
        ];
    }

    /**
     * @param  class-string<Tool>  $class
     * @param  list<string>  $parameters
     * @param  array<string, mixed>  $invalid
     */
    #[DataProvider('tools')]
    public function test_sdk_schema_matches_the_allowed_arguments_and_rejects_invalid_input(string $class, array $parameters, array $invalid): void
    {
        $tool = app($class);
        $schema = (new ObjectSchema($tool->schema(new JsonSchemaTypeFactory)))->toSchema();

        $this->assertSame($parameters, array_keys((array) ($schema['properties'] ?? [])));
        $this->expectException(ValidationException::class);
        $tool->handle(new Request($invalid));
    }

    public function test_descriptions_are_distinct_and_localized_in_both_languages(): void
    {
        $descriptions = [];
        foreach (['uz', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach (self::tools() as [$class]) {
                $descriptions[] = app($class)->description();
            }
        }

        $this->assertNotContains('', $descriptions);
        $this->assertCount(24, array_unique($descriptions));
    }
}
