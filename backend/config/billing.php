<?php

use App\Services\Gateways\SslCommerzGatewayDriver;

return [

    /*
    |--------------------------------------------------------------------------
    | Order expiry window
    |--------------------------------------------------------------------------
    |
    | Unpaid subscription orders expire this many hours after they are created.
    | The expiry timestamp is stored on the order when checkout is confirmed.
    |
    */

    'order_expiry_hours' => max(1, (int) env('BILLING_ORDER_EXPIRY_HOURS', 24)),

    /*
    |--------------------------------------------------------------------------
    | Manual payment proofs
    |--------------------------------------------------------------------------
    |
    | Payment proofs are stored on a private disk and only streamed through an
    | authorized House endpoint. Screenshots are re-encoded to WebP and size
    | limits are enforced by validation and the image processor.
    |
    */

    'payment_proof_disk' => env('BILLING_PAYMENT_PROOF_DISK', 'local'),

    'payment_proof_max_size_kb' => max(100, (int) env('BILLING_PAYMENT_PROOF_MAX_SIZE_KB', 5120)),

    'payment_screenshot_required' => filter_var(
        env('BILLING_PAYMENT_SCREENSHOT_REQUIRED', true),
        FILTER_VALIDATE_BOOLEAN,
    ),

    'payment_method_logo_max_size_kb' => max(100, (int) env('BILLING_PAYMENT_METHOD_LOGO_MAX_SIZE_KB', 2048)),

    'notification_timezone' => env('BILLING_NOTIFICATION_TIMEZONE', env('APP_TIMEZONE', 'UTC')),

    /*
    |--------------------------------------------------------------------------
    | Automatic payment gateways (PRD-12)
    |--------------------------------------------------------------------------
    |
    | Drivers are resolved from this map. Add a new gateway by implementing
    | App\Contracts\PaymentGatewayDriver and registering its class here.
    |
    */

    'gateways' => [
        'drivers' => [
            'sslcommerz' => SslCommerzGatewayDriver::class,
        ],

        'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),

        'max_attempts_per_order' => max(1, (int) env('BILLING_GATEWAY_MAX_ATTEMPTS', 3)),

        'grace_period_days' => max(0, (int) env('BILLING_GATEWAY_GRACE_PERIOD_DAYS', 3)),

        'auto_renewal_retry_delays' => [1, 3, 7],

        'auto_renewal_max_attempts' => max(1, (int) env('BILLING_AUTO_RENEWAL_MAX_ATTEMPTS', 3)),
    ],

];
