<?php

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

];
