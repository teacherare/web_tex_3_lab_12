<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\GetStudentStatistics;
use App\Models\User;
use Database\Factories\Lab7StudentFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

class GetStudentStatisticsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_only_counts_approved_students_with_public_profiles(): void
    {
        $approved = Lab7StudentFactory::new()->state(['status' => 'approved', 'category' => 'master']);
        $approved->create(['category' => 'bachelor']);
        $approved->for(User::factory(), 'user')->create();
        $approved->for(User::factory()->unverified(), 'user')->create();
        $approved->for(User::factory()->state(['is_active' => false]), 'user')->create();
        Lab7StudentFactory::new()->create(['status' => 'pending']);

        $result = app(GetStudentStatistics::class)->handle(new Request);

        $this->assertSame([
            'total' => 2, 'by_category' => ['bachelor' => 1, 'master' => 1, 'other' => 0],
        ], json_decode($result, true, flags: JSON_THROW_ON_ERROR));
    }
}
