<?php

namespace App\Providers;

use App\Contracts\LoginOtpDelivery;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Notifications\AutomatedBillingNotification;
use App\Services\EmailLoginOtpDelivery;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(LoginOtpDelivery::class, EmailLoginOtpDelivery::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::before(fn (User $user): ?bool => $user->isSuperAdmin() ? true : null);

        ResetPassword::createUrlUsing(function (User $user, string $token): string {
            $frontendUrl = rtrim((string) config('app.frontend_url'), '/');

            if ($frontendUrl === '') {
                throw new LogicException('FRONTEND_URL must be configured to send password reset links.');
            }

            $query = http_build_query([
                'token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ], '', '&', PHP_QUERY_RFC3986);

            return $frontendUrl.'/password-reset?'.$query;
        });

        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            if (! $event->notification instanceof AutomatedBillingNotification) {
                return;
            }

            $baseKey = $event->notification->dedupeKey;
            if ($baseKey === null) {
                return;
            }

            $delivery = NotificationDelivery::query()
                ->where('dedupe_key', $baseKey.':'.$event->channel)
                ->first();

            $delivery?->markSent();
        });

        Event::listen(NotificationFailed::class, function (NotificationFailed $event): void {
            if (! $event->notification instanceof AutomatedBillingNotification) {
                return;
            }

            $baseKey = $event->notification->dedupeKey;
            if ($baseKey === null) {
                return;
            }

            $delivery = NotificationDelivery::query()
                ->where('dedupe_key', $baseKey.':'.$event->channel)
                ->first();

            $error = $event->data['exception'] ?? null;
            $errorText = $error instanceof \Throwable
                ? $error->getMessage()
                : (is_string($error) ? $error : 'Notification delivery failed.');

            $delivery?->markFailed($errorText);
        });
    }
}
