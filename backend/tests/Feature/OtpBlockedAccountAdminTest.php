<?php

namespace Tests\Feature;

use App\Mail\LoginOtpMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class OtpBlockedAccountAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_guest_cannot_list_or_unblock_accounts(): void
    {
        $member = $this->member(['otp_failed_attempts' => 3, 'otp_blocked_at' => now()]);

        $this->getJson('/api/admin/blocked-users')->assertUnauthorized();
        $this->postJson("/api/admin/users/{$member->id}/unblock")->assertUnauthorized();
    }

    public function test_regular_member_cannot_list_or_unblock_accounts(): void
    {
        $member = $this->member();
        $blocked = $this->member(['otp_failed_attempts' => 3, 'otp_blocked_at' => now()]);
        $this->actingAs($member, 'web');

        $this->getJson('/api/admin/blocked-users')->assertForbidden();
        $this->postJson("/api/admin/users/{$blocked->id}/unblock")->assertForbidden();
    }

    public function test_super_admin_can_list_only_blocked_non_admin_accounts(): void
    {
        $blocked = $this->member(['otp_failed_attempts' => 3, 'otp_blocked_at' => now()]);
        $this->member();
        $this->superAdmin(['otp_blocked_at' => now()]);
        $admin = $this->superAdmin();
        $this->actingAs($admin, 'web');

        $this->getJson('/api/admin/blocked-users')
            ->assertOk()
            ->assertJsonCount(1, 'users')
            ->assertJsonPath('users.0.id', $blocked->id)
            ->assertJsonPath('users.0.email', $blocked->email)
            ->assertJsonMissingPath('users.0.password');
    }

    public function test_super_admin_unblock_resets_lockout_and_invalidates_pending_code(): void
    {
        $member = $this->member();
        Mail::fake();
        $this->get('/sanctum/csrf-cookie')->assertNoContent();

        $loginResponse = $this->postJson('/api/auth/login', [
            'email' => $member->email,
            'password' => 'Correct-Horse-Battery-2',
        ])->assertAccepted();
        $mail = Mail::queued(LoginOtpMail::class)->first();
        $this->assertNotNull($mail);

        $member->forceFill([
            'otp_failed_attempts' => 3,
            'otp_blocked_at' => now(),
        ])->save();
        $this->actingAs($this->superAdmin(), 'web');

        $this->postJson("/api/admin/users/{$member->id}/unblock")
            ->assertOk()
            ->assertJsonPath('message', 'Account unblocked.');

        $this->assertDatabaseHas('users', [
            'id' => $member->id,
            'otp_failed_attempts' => 0,
            'otp_blocked_at' => null,
        ]);
        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $loginResponse->json('challenge_id'),
            'code' => $mail->code,
        ])->assertUnprocessable();
    }

    public function test_super_admin_cannot_unblock_another_super_admin(): void
    {
        $target = $this->superAdmin(['otp_blocked_at' => now()]);
        $this->actingAs($this->superAdmin(), 'web');

        $this->postJson("/api/admin/users/{$target->id}/unblock")->assertNotFound();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function member(array $attributes = []): User
    {
        return User::factory()->create([
            'password' => 'Correct-Horse-Battery-2',
            'legacy_role' => 'member',
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function superAdmin(array $attributes = []): User
    {
        return User::factory()->create([
            'password' => 'Correct-Horse-Battery-2',
            'legacy_role' => 'super_admin',
            ...$attributes,
        ]);
    }
}
