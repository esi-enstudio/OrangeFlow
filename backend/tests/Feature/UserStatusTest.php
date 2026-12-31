<?php

namespace Tests\Feature;

use App\Exceptions\AccountDeactivatedException;
use App\Mail\LoginOtpMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class UserStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_deactivated_user_cannot_log_in_or_receive_an_otp(): void
    {
        $member = $this->member(['is_active' => false]);
        Mail::fake();
        $this->get('/sanctum/csrf-cookie')->assertNoContent();

        $this->postJson('/api/auth/login', [
            'email' => $member->email,
            'password' => 'Correct-Horse-Battery-2',
        ])
            ->assertForbidden()
            ->assertJsonPath('message', AccountDeactivatedException::MESSAGE);

        $this->assertGuest('web');
        Mail::assertNothingQueued();
    }

    public function test_deactivated_user_cannot_use_an_existing_session(): void
    {
        $member = $this->member();
        $this->actingAs($member, 'web');
        $this->getJson('/api/auth/user')->assertOk();

        $member->forceFill(['is_active' => false])->save();

        $this->getJson('/api/auth/user')
            ->assertForbidden()
            ->assertJsonPath('message', AccountDeactivatedException::MESSAGE);

        $this->assertGuest('web');
        $this->getJson('/api/auth/session')
            ->assertOk()
            ->assertJsonPath('user', null);
    }

    public function test_session_endpoint_clears_an_inactive_user_session(): void
    {
        $member = $this->member(['is_active' => false]);
        $this->actingAs($member, 'web');

        $this->getJson('/api/auth/session')
            ->assertOk()
            ->assertJsonPath('user', null);

        $this->assertGuest('web');
    }

    public function test_deactivated_user_is_blocked_from_every_protected_api_group(): void
    {
        $member = $this->member(['is_active' => false]);

        foreach (['/api/profile', '/api/admin/users', '/api/house/context'] as $endpoint) {
            $this->actingAs($member, 'web')
                ->getJson($endpoint)
                ->assertForbidden()
                ->assertJsonPath('message', AccountDeactivatedException::MESSAGE);

            $this->assertGuest('web');
        }
    }

    public function test_deactivated_user_cannot_verify_a_pending_otp(): void
    {
        $member = $this->member();
        [$challengeId, $code] = $this->startOtpChallenge($member);
        $member->forceFill(['is_active' => false])->save();

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $challengeId,
            'code' => $code,
        ])
            ->assertForbidden()
            ->assertJsonPath('message', AccountDeactivatedException::MESSAGE);

        $this->assertGuest('web');
    }

    public function test_deactivated_user_cannot_resend_a_pending_otp(): void
    {
        $member = $this->member();
        [$challengeId] = $this->startOtpChallenge($member);
        $member->forceFill(['is_active' => false])->save();

        $this->postJson('/api/auth/login/resend', [
            'challenge_id' => $challengeId,
        ])
            ->assertForbidden()
            ->assertJsonPath('message', AccountDeactivatedException::MESSAGE);
    }

    public function test_status_change_invalidates_pending_otp(): void
    {
        $member = $this->member();
        [$challengeId, $code] = $this->startOtpChallenge($member);
        $admin = User::factory()->create(['legacy_role' => 'super_admin']);
        $this->actingAs($admin, 'web');

        $this->patchJson("/api/admin/users/{$member->id}", [
            'is_active' => false,
        ])->assertOk();

        $this->patchJson("/api/admin/users/{$member->id}", [
            'is_active' => true,
        ])->assertOk();

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $challengeId,
            'code' => $code,
        ])->assertUnprocessable();
    }

    public function test_reactivated_user_can_log_in_again(): void
    {
        $member = $this->member(['is_active' => false]);
        $member->forceFill(['is_active' => true])->save();
        Mail::fake();
        $this->get('/sanctum/csrf-cookie')->assertNoContent();

        $this->postJson('/api/auth/login', [
            'email' => $member->email,
            'password' => 'Correct-Horse-Battery-2',
        ])
            ->assertAccepted()
            ->assertJsonPath('otp_required', true);
    }

    /**
     * @return array{string, string}
     */
    private function startOtpChallenge(User $member): array
    {
        Mail::fake();
        $this->get('/sanctum/csrf-cookie')->assertNoContent();

        $response = $this->postJson('/api/auth/login', [
            'email' => $member->email,
            'password' => 'Correct-Horse-Battery-2',
        ])->assertAccepted();

        $mail = Mail::queued(LoginOtpMail::class)->last();
        $this->assertNotNull($mail);

        return [$response->json('challenge_id'), $mail->code];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function member(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'password' => 'Correct-Horse-Battery-2',
            'legacy_role' => 'member',
        ], $attributes));
    }
}
