<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class UserAdminControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.users.index'))->assertRedirectToRoute('login');
    }

    #[TestWith(['standard_user', true])]
    #[TestWith(['extended_user', true])]
    #[TestWith(['admin', false])]
    public function test_user_management_requires_a_verified_admin(string $role, bool $verified): void
    {
        $actor = User::factory()->create([
            'role' => $role,
            'is_active' => true,
            'email_verified_at' => $verified ? now() : null,
        ]);
        $target = User::factory()->create(['role' => 'standard_user', 'is_active' => true]);

        $this->actingAs($actor)->patchJson(route('admin.users.update', $target), [
            'role' => 'extended_user',
            'is_active' => false,
        ])->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $target->id, 'role' => 'standard_user', 'is_active' => true]);
    }

    public function test_verified_admin_can_change_a_student_role_and_active_status(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $target = User::factory()->create(['role' => 'standard_user', 'is_active' => true]);

        $this->actingAs($admin)->from(route('admin.users.index'))->patch(route('admin.users.update', $target), [
            'role' => 'extended_user',
            'is_active' => false,
        ])->assertRedirectToRoute('admin.users.index')->assertSessionHas('success');

        $this->assertDatabaseHas('users', ['id' => $target->id, 'role' => 'extended_user', 'is_active' => false]);
    }
}
