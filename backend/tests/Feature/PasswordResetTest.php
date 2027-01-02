<?php

namespace Tests\Feature;

use App\Mail\LoginOtpMail;
use App\Models\User;
use App\Notifications\QueuedPasswordReset;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_reset_link_updates_the_password_and_uses_the_frontend_url(): void
    {
        config(['app.frontend_url' => 'https://app.orangeflow.test']);
        $user = User::factory()->create(['password' => 'Old-Password-123']);
        $rememberToken = $user->remember_token;
        Notification::fake();

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath(
                'message',
                'If an account exists for that email, a password reset link will be sent.',
            );

        $token = null;
        Notification::assertSentTo(
            $user,
            QueuedPasswordReset::class,
            function (ResetPassword $notification) use ($user, &$token): bool {
                $token = $notification->token;
                $url = parse_url($notification->toMail($user)->actionUrl);
                parse_str($url['query'] ?? '', $query);

                return ($url['scheme'] ?? null) === 'https'
                    && ($url['host'] ?? null) === 'app.orangeflow.test'
                    && ($url['path'] ?? null) === '/password-reset'
                    && ($query['email'] ?? null) === $user->email
                    && ($query['token'] ?? null) === $notification->token;
            },
        );
        $this->assertNotNull($token);

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'New-Password-456',
            'password_confirmation' => 'New-Password-456',
        ])
            ->assertOk()
            ->assertJson(['message' => 'Password updated.']);

        $user->refresh();
        $this->assertTrue(Hash::check('New-Password-456', $user->password));
        $this->assertNotSame($rememberToken, $user->remember_token);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_unknown_email_receives_the_same_response_without_a_notification(): void
    {
        Notification::fake();

        $this->postJson('/api/auth/forgot-password', ['email' => 'unknown@example.test'])
            ->assertOk()
            ->assertJsonPath(
                'message',
                'If an account exists for that email, a password reset link will be sent.',
            );

        Notification::assertNothingSent();
    }

    public function test_password_reset_email_is_queued_with_encrypted_payload_and_backoff(): void
    {
        config([
            'app.frontend_url' => 'http://localhost:3000',
            'mail.default' => 'array',
        ]);
        $user = User::factory()->create();
        Queue::fake();

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
            ->assertOk();

        Queue::assertPushed(
            SendQueuedNotifications::class,
            fn (SendQueuedNotifications $job): bool => $job->notification instanceof QueuedPasswordReset
                && $job->notification instanceof ShouldBeEncrypted
                && $job->channels === ['mail']
                && $job->notifiables->first()?->is($user) === true
                && $job->backoff() === [60, 300, 900],
        );
    }

    public function test_password_reset_requests_are_rate_limited(): void
    {
        Notification::fake();

        foreach (range(1, 5) as $requestNumber) {
            $this->postJson('/api/auth/forgot-password', [
                'email' => "unknown{$requestNumber}@example.test",
            ])->assertOk();
        }

        $this->postJson('/api/auth/forgot-password', ['email' => 'another@example.test'])
            ->assertTooManyRequests();

        Notification::assertNothingSent();
    }

    public function test_invalid_reset_token_does_not_change_the_password(): void
    {
        $user = User::factory()->create(['password' => 'Old-Password-123']);

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => 'invalid-token',
            'password' => 'New-Password-456',
            'password_confirmation' => 'New-Password-456',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertTrue(Hash::check('Old-Password-123', $user->fresh()->password));
    }

    public function test_weak_password_is_rejected_without_consuming_the_reset_token(): void
    {
        $user = User::factory()->create(['password' => 'Old-Password-123']);
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'short',
            'password_confirmation' => 'short',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->assertTrue(Hash::check('Old-Password-123', $user->fresh()->password));
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_password_reset_invalidates_a_pending_login_otp(): void
    {
        $user = User::factory()->create(['password' => 'Old-Password-123']);
        Mail::fake();
        $this->get('/sanctum/csrf-cookie')->assertNoContent();

        $challengeId = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'Old-Password-123',
        ])->assertAccepted()->json('challenge_id');
        $mail = Mail::queued(LoginOtpMail::class)->first();
        $this->assertNotNull($mail);
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'New-Password-456',
            'password_confirmation' => 'New-Password-456',
        ])->assertOk();

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $challengeId,
            'code' => $mail->code,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        $this->assertGuest('web');
    }
}
