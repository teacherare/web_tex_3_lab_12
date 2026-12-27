<?php

namespace Tests\Feature\Http\Controllers;

use App\Mail\VerificationCodeMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AuthControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_admin_can_log_in_and_log_out(): void
    {
        $admin = User::factory()->create(['username' => 'portfolio-admin', 'role' => 'admin', 'is_active' => true]);

        $this->post(route('login.store'), ['username' => $admin->username, 'password' => 'password'])
            ->assertRedirectToRoute('admin.dashboard');
        $this->assertAuthenticatedAs($admin);

        $this->post(route('logout'))->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    #[TestWith(['admin', false, 'password'])]
    #[TestWith(['standard_user', true, 'password'])]
    #[TestWith(['admin', true, 'wrong-password'])]
    public function test_admin_login_rejects_unavailable_accounts_and_invalid_credentials(string $role, bool $active, string $password): void
    {
        $user = User::factory()->create(['username' => 'portfolio-user', 'role' => $role, 'is_active' => $active]);

        $this->from(route('login'))->post(route('login.store'), ['username' => $user->username, 'password' => $password])
            ->assertRedirectToRoute('login')->assertSessionHasErrors('username');
        $this->assertGuest();
    }

    public function test_registration_ignores_a_requested_admin_role_and_sends_a_verification_code(): void
    {
        Mail::fake();

        $this->post(route('register.store'), [
            'name' => 'Ali',
            'surname' => 'Valiyev',
            'username' => 'ali-valiyev',
            'email' => 'ali@example.test',
            'password' => 'example-password',
            'password_confirmation' => 'example-password',
            'terms' => '1',
            'role' => 'admin',
        ])->assertRedirectToRoute('verification.notice');

        $user = User::where('username', 'ali-valiyev')->sole();
        $this->assertSame('standard_user', $user->role);
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertGuest();
        $this->assertSame($user->id, session('verification_user_id'));
        Mail::assertSent(VerificationCodeMail::class, fn (VerificationCodeMail $mail): bool => $mail->hasTo('ali@example.test'));
    }

    public function test_registration_requires_unique_credentials_and_accepted_terms(): void
    {
        Mail::fake();
        $existing = User::factory()->create(['username' => 'existing-user']);

        $this->postJson(route('register.store'), [
            'name' => 'Ali',
            'surname' => 'Valiyev',
            'username' => $existing->username,
            'email' => $existing->email,
            'password' => 'example-password',
            'password_confirmation' => 'different-password',
        ])->assertUnprocessable()->assertJsonValidationErrors(['username', 'email', 'password', 'terms']);

        $this->assertDatabaseCount('users', 1);
        Mail::assertNothingSent();
    }
}
