<?php

namespace App\Services;

use App\Contracts\LoginOtpDelivery;
use App\Exceptions\AccountDeactivatedException;
use App\Exceptions\LoginOtpAccountBlockedException;
use App\Exceptions\LoginOtpDeliveryException;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class LoginOtpService
{
    private const int CHALLENGE_MINUTES = 5;

    private const int CODE_EXPIRY_SECONDS = 60;

    private const int MAX_ATTEMPTS = 5;

    private const int RESEND_COOLDOWN_SECONDS = 60;

    private const int MAX_RESENDS_PER_MINUTE = 3;

    public function __construct(private readonly LoginOtpDelivery $delivery) {}

    public function issue(User $user, bool $remember): string
    {
        return Cache::lock($this->userLockKey($user), 10)->block(3, function () use ($user, $remember): string {
            $user->refresh();

            if (! $user->isActive()) {
                $this->invalidateCurrentChallenge($user);
                throw new AccountDeactivatedException;
            }

            if ($user->isOtpBlocked()) {
                throw new LoginOtpAccountBlockedException;
            }

            $this->invalidateCurrentChallenge($user);

            $challengeId = Str::random(64);
            $code = $this->generateCode();
            $expiresAt = now()->addMinutes(self::CHALLENGE_MINUTES);
            $codeExpiresAt = now()->addSeconds(self::CODE_EXPIRY_SECONDS);
            $state = [
                'user_id' => $user->getKey(),
                'code_hash' => Hash::make($code),
                'remember' => $remember,
                'attempts' => 0,
                'resends' => [],
                'last_sent_at' => now()->getTimestamp(),
                'code_expires_at' => $codeExpiresAt->getTimestamp(),
                'expires_at' => $expiresAt->getTimestamp(),
            ];

            $this->storeChallenge($user, $challengeId, $state, $expiresAt);

            try {
                $this->delivery->send($user, $code);
            } catch (Throwable $exception) {
                $this->forgetChallenge($user, $challengeId);

                throw new LoginOtpDeliveryException(
                    'Unable to deliver the sign-in code.',
                    previous: $exception,
                );
            }

            return $challengeId;
        });
    }

    /**
     * @return array{user: User, remember: bool}
     */
    public function verify(string $challengeId, string $code): array
    {
        $initialState = Cache::get($this->challengeKey($challengeId));

        if (! is_array($initialState) || ! isset($initialState['user_id'])) {
            $this->invalidChallenge();
        }

        $user = User::find($initialState['user_id']);

        if (! $user) {
            $this->invalidChallenge();
        }

        return Cache::lock($this->userLockKey($user), 10)->block(3, function () use ($user, $challengeId, $code): array {
            $user->refresh();
            $state = $this->validChallenge($user, $challengeId);

            if (! Hash::check($code, $state['code_hash'])) {
                $state['attempts']++;

                if (! $user->isSuperAdmin()) {
                    $user->otp_failed_attempts++;

                    if ($user->otp_failed_attempts >= 3) {
                        $user->otp_blocked_at = now();
                        $user->save();
                        $this->forgetChallenge($user, $challengeId);

                        throw new LoginOtpAccountBlockedException;
                    }

                    $user->save();
                }

                if ($state['attempts'] >= self::MAX_ATTEMPTS) {
                    $this->forgetChallenge($user, $challengeId);
                } else {
                    $this->storeChallenge(
                        $user,
                        $challengeId,
                        $state,
                        now()->setTimestamp($state['expires_at']),
                    );
                }

                $this->invalidChallenge();
            }

            if (! $user->login_otp_enabled) {
                $this->forgetChallenge($user, $challengeId);
                $this->invalidChallenge();
            }

            if (! $user->isSuperAdmin() && $user->otp_failed_attempts > 0) {
                $user->otp_failed_attempts = 0;
                $user->save();
            }

            $remember = (bool) $state['remember'];
            $this->forgetChallenge($user, $challengeId);

            return ['user' => $user, 'remember' => $remember];
        });
    }

    public function resend(string $challengeId): void
    {
        $initialState = Cache::get($this->challengeKey($challengeId));

        if (! is_array($initialState) || ! isset($initialState['user_id'])) {
            $this->invalidChallenge();
        }

        $user = User::find($initialState['user_id']);

        if (! $user) {
            $this->invalidChallenge();
        }

        Cache::lock($this->userLockKey($user), 10)->block(3, function () use ($user, $challengeId): void {
            $state = $this->validChallenge($user, $challengeId, requireUnexpiredCode: false);
            $now = now();

            if ($state['last_sent_at'] > $now->getTimestamp() - self::RESEND_COOLDOWN_SECONDS) {
                throw ValidationException::withMessages([
                    'challenge_id' => ['Please wait before requesting another code.'],
                ]);
            }

            $recentResends = array_values(array_filter(
                $state['resends'],
                fn (int $sentAt): bool => $sentAt > $now->getTimestamp() - 60,
            ));

            if (count($recentResends) >= self::MAX_RESENDS_PER_MINUTE) {
                throw ValidationException::withMessages([
                    'challenge_id' => ['Too many code requests. Please try again later.'],
                ]);
            }

            $code = $this->generateCode();

            try {
                $this->delivery->send($user, $code);
            } catch (Throwable $exception) {
                $this->forgetChallenge($user, $challengeId);

                throw new LoginOtpDeliveryException(
                    'Unable to deliver the sign-in code.',
                    previous: $exception,
                );
            }

            $state['code_hash'] = Hash::make($code);
            $state['last_sent_at'] = $now->getTimestamp();
            $state['resends'] = [...$recentResends, $now->getTimestamp()];
            $state['code_expires_at'] = min(
                $now->getTimestamp() + self::CODE_EXPIRY_SECONDS,
                (int) $state['expires_at'],
            );

            $this->storeChallenge(
                $user,
                $challengeId,
                $state,
                $now->setTimestamp($state['expires_at']),
            );
        });
    }

    public function updateSetting(User $user, bool $enabled): User
    {
        return Cache::lock($this->userLockKey($user), 10)->block(3, function () use ($user, $enabled): User {
            $this->invalidateCurrentChallenge($user);
            $user->login_otp_enabled = $enabled;
            $user->save();

            return $user;
        });
    }

    public function invalidateForUser(User $user): void
    {
        Cache::lock($this->userLockKey($user), 10)->block(3, function () use ($user): void {
            $this->invalidateCurrentChallenge($user);
        });
    }

    public function unblock(User $user): User
    {
        return Cache::lock($this->userLockKey($user), 10)->block(3, function () use ($user): User {
            $user->refresh();
            $this->invalidateCurrentChallenge($user);
            $user->otp_failed_attempts = 0;
            $user->otp_blocked_at = null;
            $user->save();

            return $user;
        });
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function storeChallenge(User $user, string $challengeId, array $state, \DateTimeInterface $expiresAt): void
    {
        Cache::put($this->challengeKey($challengeId), $state, $expiresAt);
        Cache::put($this->activeChallengeKey($user), $challengeId, $expiresAt);
    }

    /**
     * @return array{user_id: int, code_hash: string, remember: bool, attempts: int, resends: array<int, int>, last_sent_at: int, code_expires_at: int, expires_at: int}
     */
    private function validChallenge(
        User $user,
        string $challengeId,
        bool $requireUnexpiredCode = true,
    ): array {
        if (! $user->isActive()) {
            $this->forgetChallenge($user, $challengeId);
            $this->invalidateCurrentChallenge($user);
            throw new AccountDeactivatedException;
        }

        if ($user->isOtpBlocked()) {
            $this->forgetChallenge($user, $challengeId);
            throw new LoginOtpAccountBlockedException;
        }

        $state = Cache::get($this->challengeKey($challengeId));

        if (
            ! is_array($state)
            || ! isset($state['user_id'], $state['code_hash'], $state['remember'], $state['attempts'], $state['resends'], $state['last_sent_at'], $state['code_expires_at'], $state['expires_at'])
            || (int) $state['user_id'] !== $user->getKey()
            || Cache::get($this->activeChallengeKey($user)) !== $challengeId
            || (int) $state['expires_at'] <= now()->getTimestamp()
        ) {
            $this->forgetChallenge($user, $challengeId);
            $this->invalidChallenge();
        }

        if ($requireUnexpiredCode && (int) $state['code_expires_at'] <= now()->getTimestamp()) {
            $this->invalidChallenge();
        }

        return $state;
    }

    private function invalidateCurrentChallenge(User $user): void
    {
        $challengeId = Cache::pull($this->activeChallengeKey($user));

        if (is_string($challengeId)) {
            Cache::forget($this->challengeKey($challengeId));
        }
    }

    private function forgetChallenge(User $user, string $challengeId): void
    {
        Cache::forget($this->challengeKey($challengeId));

        if (Cache::get($this->activeChallengeKey($user)) === $challengeId) {
            Cache::forget($this->activeChallengeKey($user));
        }
    }

    private function userLockKey(User $user): string
    {
        return 'login-otp:lock:user:'.$user->getKey();
    }

    private function activeChallengeKey(User $user): string
    {
        return 'login-otp:active:'.$user->getKey();
    }

    private function challengeKey(string $challengeId): string
    {
        return 'login-otp:challenge:'.$challengeId;
    }

    private function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function invalidChallenge(): never
    {
        throw ValidationException::withMessages([
            'code' => ['The code is invalid or expired. Please request a new one.'],
        ]);
    }
}
