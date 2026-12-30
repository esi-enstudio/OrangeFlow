<?php

namespace App\Providers;

use App\Contracts\LoginOtpDelivery;
use App\Services\EmailLoginOtpDelivery;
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
        //
    }
}
