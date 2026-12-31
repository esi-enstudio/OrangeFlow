<?php

namespace Tests\Feature;

use App\Contracts\LoginOtpDelivery;
use App\Mail\LoginOtpMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class LoginOtpApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_enabled_admin_login_queues_otp_without_authenticating(): void
    {
        $admin = $this->admin();
        Mail::fake();
        $this->startCsrfSession();

        $response = $this->postJson('/api/auth/login', [
            'email' => $admin->email,
            'password' => 'Correct-Horse-Battery-2',
        ]);

        $response
            ->assertAccepted()
            ->assertJsonPath('otp_required', true)
            ->assertJsonMissingPath('code');

        $this->assertGuest('web');
        Mail::assertQueued(LoginOtpMail::class, fn (LoginOtpMail $mail): bool => preg_match('/^\d{6}$/', $mail->code) === 1);
    }

    public function test_member_login_requires_and_accepts_email_otp(): void
    {
        $member = User::factory()->create([
            'password' => 'Correct-Horse-Battery-2',
            'legacy_role' => 'member',
        ]);
        Mail::fake();
        $this->startCsrfSession();

        $loginResponse = $this->postJson('/api/auth/login', [
            'email' => $member->email,
            'password' => 'Correct-Horse-Battery-2',
        ])
            ->assertAccepted()
            ->assertJsonPath('otp_required', true);

        $this->assertGuest('web');

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $loginResponse->json('challenge_id'),
            'code' => $this->latestQueuedCode(),
        ])
            ->assertOk()
            ->assertJsonPath('user.id', $member->id)
            ->assertJsonPath('user.role', 'member');

        $this->assertAuthenticatedAs($member);
    }

    public function test_member_is_blocked_after_three_wrong_codes_across_challenges(): void
    {
        $member = User::factory()->create([
            'password' => 'Correct-Horse-Battery-2',
            'legacy_role' => 'member',
        ]);
        Mail::fake();
        $this->startCsrfSession();

        $firstChallenge = $this->postJson('/api/auth/login', [
            'email' => $member->email,
            'password' => 'Correct-Horse-Battery-2',
        ])->assertAccepted()->json('challenge_id');

        $wrongCode = '000000';
        foreach ([$wrongCode, $wrongCode] as $code) {
            $this->postJson('/api/auth/login/verify', [
                'challenge_id' => $firstChallenge,
                'code' => $code,
            ])->assertUnprocessable();
        }

        $this->travel(61)->seconds();
        $secondChallenge = $this->postJson('/api/auth/login', [
            'email' => $member->email,
            'password' => 'Correct-Horse-Battery-2',
        ])->assertAccepted()->json('challenge_id');

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $secondChallenge,
            'code' => '000000',
        ])->assertStatus(423);

        $this->assertDatabaseHas('users', [
            'id' => $member->id,
            'otp_failed_attempts' => 3,
        ]);
        $this->assertNotNull($member->fresh()->otp_blocked_at);
        $this->assertGuest('web');

        $this->postJson('/api/auth/login', [
            'email' => $member->email,
            'password' => 'Correct-Horse-Battery-2',
        ])->assertStatus(423);
    }

    public function test_successful_member_verification_resets_failed_attempts(): void
    {
        $member = User::factory()->create([
            'password' => 'Correct-Horse-Battery-2',
            'legacy_role' => 'member',
        ]);
        Mail::fake();
        $this->startCsrfSession();

        $challengeId = $this->postJson('/api/auth/login', [
            'email' => $member->email,
            'password' => 'Correct-Horse-Battery-2',
        ])->assertAccepted()->json('challenge_id');
        $code = $this->latestQueuedCode();

        foreach ([1, 2] as $_) {
            $this->postJson('/api/auth/login/verify', [
                'challenge_id' => $challengeId,
                'code' => $this->wrongCode($code),
            ])->assertUnprocessable();
        }

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $challengeId,
            'code' => $code,
        ])->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $member->id,
            'otp_failed_attempts' => 0,
            'otp_blocked_at' => null,
        ]);
    }

    public function test_super_admin_is_exempt_from_account_blocking(): void
    {
        [$admin, $challengeId, $code] = $this->startOtpChallenge();
        $wrongCode = $this->wrongCode($code);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/api/auth/login/verify', [
                'challenge_id' => $challengeId,
                'code' => $wrongCode,
            ])->assertUnprocessable();
        }

        $this->assertDatabaseHas('users', [
            'id' => $admin->id,
            'otp_failed_attempts' => 0,
            'otp_blocked_at' => null,
        ]);
    }

    public function test_blocked_member_cannot_reuse_an_authenticated_session(): void
    {
        $member = User::factory()->create([
            'legacy_role' => 'member',
            'otp_failed_attempts' => 3,
            'otp_blocked_at' => now(),
        ]);
        $this->actingAs($member, 'web');

        $this->getJson('/api/auth/user')->assertStatus(423);
        $this->assertGuest('web');
        $this->getJson('/api/auth/session')
            ->assertOk()
            ->assertJsonPath('user', null);
    }

    public function test_verified_admin_login_consumes_code_and_regenerates_session(): void
    {
        [$admin, $challengeId, $code] = $this->startOtpChallenge();
        $oldSessionId = app('session')->driver()->getId();

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $challengeId,
            'code' => $code,
        ])
            ->assertOk()
            ->assertJsonPath('user.id', $admin->id);

        $this->assertNotSame($oldSessionId, app('session')->driver()->getId());
        $this->assertAuthenticatedAs($admin);
    }

    public function test_wrong_code_is_rejected(): void
    {
        [, $challengeId, $code] = $this->startOtpChallenge();

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $challengeId,
            'code' => $this->wrongCode($code),
        ])->assertUnprocessable();

        $this->assertGuest('web');
    }

    public function test_code_expires_after_one_minute(): void
    {
        [, $challengeId, $code] = $this->startOtpChallenge();
        $this->travel(60)->seconds();

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $challengeId,
            'code' => $code,
        ])->assertUnprocessable();

        $this->assertGuest('web');
    }

    public function test_fifth_wrong_code_invalidates_challenge(): void
    {
        [, $challengeId, $code] = $this->startOtpChallenge();
        $wrongCode = $this->wrongCode($code);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/auth/login/verify', [
                'challenge_id' => $challengeId,
                'code' => $wrongCode,
            ])->assertUnprocessable();
        }

        $this->assertGuest('web');
    }

    public function test_reused_code_is_rejected(): void
    {
        [, $challengeId, $code] = $this->startOtpChallenge();

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $challengeId,
            'code' => $code,
        ])->assertOk();
        $this->postJson('/api/auth/logout')->assertOk();

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $challengeId,
            'code' => $code,
        ])->assertUnprocessable();

        $this->assertGuest('web');
    }

    public function test_resend_preserves_failed_attempt_limit(): void
    {
        [, $challengeId, $firstCode] = $this->startOtpChallenge();

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $challengeId,
            'code' => $this->wrongCode($firstCode),
        ])->assertUnprocessable();

        $this->travel(61)->seconds();
        $this->postJson('/api/auth/login/resend', [
            'challenge_id' => $challengeId,
        ])->assertOk();
        $resentCode = $this->latestQueuedCode();
        $wrongCode = $this->wrongCode($resentCode);

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->postJson('/api/auth/login/verify', [
                'challenge_id' => $challengeId,
                'code' => $wrongCode,
            ])->assertUnprocessable();
        }

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $challengeId,
            'code' => $resentCode,
        ])->assertUnprocessable();
        $this->assertGuest('web');
    }

    public function test_resend_is_rejected_before_sixty_second_cooldown_expires(): void
    {
        [, $challengeId] = $this->startOtpChallenge();
        $this->travel(59)->seconds();

        $this->postJson('/api/auth/login/resend', [
            'challenge_id' => $challengeId,
        ])->assertUnprocessable();

        Mail::assertQueued(LoginOtpMail::class, 1);
    }

    public function test_resent_code_expires_after_one_minute(): void
    {
        [, $challengeId] = $this->startOtpChallenge();
        $this->travel(61)->seconds();

        $this->postJson('/api/auth/login/resend', [
            'challenge_id' => $challengeId,
        ])->assertOk();
        $resentCode = $this->latestQueuedCode();
        $this->travel(60)->seconds();

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $challengeId,
            'code' => $resentCode,
        ])->assertUnprocessable();
        $this->assertGuest('web');
    }

    public function test_resend_does_not_extend_the_challenge_expiry(): void
    {
        $this->freezeTime();
        $expiresAt = now()->addMinutes(5);
        [, $challengeId] = $this->startOtpChallenge();
        $this->travelTo($expiresAt->copy()->subSeconds(59));

        $this->postJson('/api/auth/login/resend', [
            'challenge_id' => $challengeId,
        ])->assertOk();
        $newCode = $this->latestQueuedCode();
        $this->travelTo($expiresAt->copy()->addSecond());

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $challengeId,
            'code' => $newCode,
        ])->assertUnprocessable();
        $this->assertGuest('web');
    }

    public function test_resend_mail_failure_invalidates_the_challenge(): void
    {
        [, $challengeId, $code] = $this->startOtpChallenge();
        $this->travel(61)->seconds();
        $delivery = Mockery::mock(LoginOtpDelivery::class);
        $delivery->shouldReceive('send')
            ->once()
            ->andThrow(new RuntimeException('Mail transport is unavailable.'));
        $this->app->instance(LoginOtpDelivery::class, $delivery);

        $this->postJson('/api/auth/login/resend', [
            'challenge_id' => $challengeId,
        ])->assertServiceUnavailable();

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $challengeId,
            'code' => $code,
        ])->assertUnprocessable();
        $this->assertGuest('web');
    }

    public function test_log_and_array_mailers_are_rejected_outside_testing(): void
    {
        $this->app->detectEnvironment(fn (): string => 'local');
        config([
            'sanctum.middleware.validate_csrf_token' => OtpTestingPassThroughCsrfMiddleware::class,
        ]);

        foreach (['log', 'array'] as $mailer) {
            $admin = $this->admin();
            Mail::fake();
            config(['mail.default' => $mailer]);

            $this->postJson('/api/auth/login', [
                'email' => $admin->email,
                'password' => 'Correct-Horse-Battery-2',
            ])->assertServiceUnavailable();
        }

        $this->assertGuest('web');
    }

    public function test_login_otp_defaults_to_enabled(): void
    {
        $admin = $this->admin();

        $this->assertTrue($admin->login_otp_enabled);
        $this->assertTrue($admin->fresh()->login_otp_enabled);
    }

    private function admin(): User
    {
        return User::factory()->create([
            'email' => fake()->unique()->safeEmail(),
            'password' => 'Correct-Horse-Battery-2',
            'legacy_role' => 'super_admin',
        ]);
    }

    /**
     * @return array{User, string, string}
     */
    private function startOtpChallenge(): array
    {
        $admin = $this->admin();
        Mail::fake();
        $this->startCsrfSession();

        $response = $this->postJson('/api/auth/login', [
            'email' => $admin->email,
            'password' => 'Correct-Horse-Battery-2',
        ]);

        $response
            ->assertAccepted()
            ->assertJsonPath('otp_required', true);

        return [$admin, $response->json('challenge_id'), $this->latestQueuedCode()];
    }

    private function startCsrfSession(): void
    {
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
    }

    private function latestQueuedCode(): string
    {
        $mail = Mail::queued(LoginOtpMail::class)->last();

        $this->assertNotNull($mail);

        return $mail->code;
    }

    private function wrongCode(string $code): string
    {
        return $code === '000000' ? '000001' : '000000';
    }
}

class OtpTestingPassThroughCsrfMiddleware
{
    public function handle($request, $next)
    {
        return $next($request);
    }
}
