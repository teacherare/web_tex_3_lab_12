<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\GetPublicProfile;
use App\Models\Profile;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

class GetPublicProfileTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_only_returns_position_and_intro_in_the_current_language(): void
    {
        Profile::create([
            'name' => 'Private', 'phone' => '123456789', 'research_email' => 'private@example.org',
            'position' => 'Lecturer', 'short_intro' => 'Teaches mathematics. More details.',
            'translations' => ['uz' => ['position' => 'O‘qituvchi', 'short_intro' => 'Matematika fanidan dars beradi.']],
        ]);

        $tool = app(GetPublicProfile::class);
        app()->setLocale('en');
        $english = $tool->handle(new Request);
        app()->setLocale('uz');
        $uzbek = $tool->handle(new Request);

        $this->assertSame(['position' => 'Lecturer', 'short_intro' => 'Teaches mathematics.'], json_decode($english, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(['position' => 'O‘qituvchi', 'short_intro' => 'Matematika fanidan dars beradi.'], json_decode($uzbek, true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_missing_profile_returns_null(): void
    {
        $this->assertSame('null', app(GetPublicProfile::class)->handle(new Request));
    }
}
