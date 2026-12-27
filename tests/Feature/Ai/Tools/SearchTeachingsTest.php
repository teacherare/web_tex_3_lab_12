<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\SearchTeachings;
use App\Models\Teaching;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

class SearchTeachingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_searches_translated_course_names_and_excludes_teaching_materials(): void
    {
        app()->setLocale('uz');
        Teaching::create([
            'category' => 'main', 'subject_name' => 'Algorithms', 'short_description' => 'Basics.',
            'full_description' => 'Private notes', 'book_files' => ['file.pdf'],
            'translations' => ['uz' => ['subject_name' => 'Algoritmlar', 'video_lessons' => 'private.mp4']],
        ]);
        Teaching::create(['category' => 'additional', 'subject_name' => 'Algoritmlar']);
        Teaching::create(['category' => 'main', 'subject_name' => 'Biology']);

        $result = app(SearchTeachings::class)->handle(new Request(['keyword' => 'Algoritm', 'category' => 'main']));

        $this->assertSame([[
            'category' => 'main', 'subject_name' => 'Algoritmlar', 'short_description' => 'Basics.',
        ]], json_decode($result, true, flags: JSON_THROW_ON_ERROR));
    }
}
