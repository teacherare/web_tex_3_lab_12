<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\GetEducation;
use App\Models\Education;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

class GetEducationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_limits_the_chronological_list_and_uses_translation_fallback(): void
    {
        app()->setLocale('uz');
        Education::create(['level' => 'master', 'institution' => 'University', 'start_year' => 2020]);
        Education::create([
            'level' => 'bachelor', 'institution' => 'College', 'speciality' => 'IT', 'start_year' => 2016,
            'translations' => ['uz' => ['institution' => 'Kollej']], 'description' => 'private@example.org',
        ]);

        $result = app(GetEducation::class)->handle(new Request(['limit' => 1]));

        $this->assertSame([[
            'level' => 'bachelor', 'start_year' => 2016, 'end_year' => null,
            'institution' => 'Kollej', 'speciality' => 'IT', 'description' => null,
        ]], json_decode($result, true, flags: JSON_THROW_ON_ERROR));
    }
}
