<?php

namespace Tests\Feature;

use App\Mail\LoginOtpMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class LoginOtpSettingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_guest_cannot_update_otp_setting(): void
    {
        $this->patchJson('/api/auth/login-otp-setting', [
            'enabled' => false,
        ])->assertUnauthorized();
    }

    public function test_setting_update_invalidates_pending_challenge(): void
    {
        $admin = $this->admin();
        Mail::fake();
        $this->startCsrfSession();

        $loginResponse = $this->postJson('/api/auth/login', [
            'email' => $admin->email,
            'password' => 'Correct-Horse-Battery-2',
        ])->assertAccepted();

        $mail = Mail::sent(LoginOtpMail::class)->first();
        $this->assertNotNull($mail);
        $this->actingAs($admin);

        $this->patchJson('/api/auth/login-otp-setting', [
            'enabled' => false,
        ])
            ->assertOk()
            ->assertJsonPath('login_otp_enabled', false);

        $this->assertDatabaseHas('users', [
            'id' => $admin->id,
            'login_otp_enabled' => false,
        ]);
        $this->postJson('/api/auth/logout')->assertOk();

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $loginResponse->json('challenge_id'),
            'code' => $mail->code,
        ])->assertUnprocessable();
        $this->assertGuest('web');
    }

    public function test_disabled_otp_keeps_password_only_login(): void
    {
        $admin = $this->admin();
        Mail::fake();
        $this->actingAs($admin);

        $this->patchJson('/api/auth/login-otp-setting', [
            'enabled' => false,
        ])->assertOk();
        $this->postJson('/api/auth/logout')->assertOk();

        $this->postJson('/api/auth/login', [
            'email' => $admin->email,
            'password' => 'Correct-Horse-Battery-2',
        ])
            ->assertOk()
            ->assertJsonPath('user.id', $admin->id);

        $this->assertAuthenticatedAs($admin);
        $this->assertCount(0, Mail::sent(LoginOtpMail::class));
    }

    private function admin(): User
    {
        return User::factory()->create([
            'email' => fake()->unique()->safeEmail(),
            'password' => 'Correct-Horse-Battery-2',
            'role' => 'super_admin',
        ]);
    }

    private function startCsrfSession(): void
    {
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
    }
}
