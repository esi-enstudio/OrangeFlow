<?php

namespace App\Providers;

use App\Contracts\LoginOtpDelivery;
use App\Models\User;
use App\Services\EmailLoginOtpDelivery;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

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
    }
}
