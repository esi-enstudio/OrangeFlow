<?php

use App\Http\Controllers\AdminAuditLogController;
use App\Http\Controllers\AdminCouponController;
use App\Http\Controllers\AdminFeatureController;
use App\Http\Controllers\AdminHouseController;
use App\Http\Controllers\AdminHouseMemberController;
use App\Http\Controllers\AdminInvoiceController;
use App\Http\Controllers\AdminMemberController;
use App\Http\Controllers\AdminPaymentController;
use App\Http\Controllers\AdminPaymentGatewayController;
use App\Http\Controllers\AdminPaymentMethodController;
use App\Http\Controllers\AdminPermissionController;
use App\Http\Controllers\AdminPlanController;
use App\Http\Controllers\AdminRoleController;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AutoRenewalController;
use App\Http\Controllers\BillingHistoryController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\GatewayCallbackController;
use App\Http\Controllers\GatewayCheckoutController;
use App\Http\Controllers\HouseContextController;
use App\Http\Controllers\HousePaymentGatewayController;
use App\Http\Controllers\HousePaymentMethodController;
use App\Http\Controllers\HouseSubscriptionController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OtpBlockedAccountController;
use App\Http\Controllers\PaymentSubmissionController;
use App\Http\Controllers\PlanChangeController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectLogoController;
use App\Http\Controllers\RenewalController;
use App\Http\Middleware\EnsureOtpAccountNotBlocked;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\InitializeHouseTenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'service' => 'orangeflow-api',
    ]);
});

Route::get('/branding', [ProjectLogoController::class, 'show'])
    ->middleware('throttle:120,1,branding');

Route::middleware('throttle:120,1,plans')->group(function () {
    Route::get('/plans', [PlanController::class, 'index']);
    Route::get('/plans/{plan:slug}', [PlanController::class, 'show']);
});

Route::match(['get', 'post'], '/payments/gateway/{gateway}/callback', [GatewayCallbackController::class, 'callback'])
    ->where('gateway', '[a-z0-9-]{1,50}')
    ->middleware('throttle:60,1,gateway-callback');

Route::post('/payments/gateway/{gateway}/webhook', [GatewayCallbackController::class, 'webhook'])
    ->where('gateway', '[a-z0-9-]{1,50}')
    ->middleware('throttle:120,1,gateway-webhook');

Route::middleware(['auth:sanctum', EnsureUserIsActive::class, EnsureOtpAccountNotBlocked::class, 'throttle:60,1,house-context'])
    ->prefix('house/context')
    ->group(function () {
        Route::get('/', [HouseContextController::class, 'show']);
        Route::put('/', [HouseContextController::class, 'update']);
    });

Route::middleware([
    'auth:sanctum',
    EnsureUserIsActive::class,
    EnsureOtpAccountNotBlocked::class,
    InitializeHouseTenancy::class,
])->prefix('house')->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index'])
        ->middleware('throttle:60,1,house-notifications');
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'read'])
        ->whereUuid('notification')
        ->middleware('throttle:60,1,house-notifications');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])
        ->middleware('throttle:20,1,house-notifications');

    Route::middleware('can:plans.view')->group(function () {
        Route::get('/plans', [PlanController::class, 'index'])
            ->middleware('throttle:60,1,house-plans');
        Route::post('/checkout/preview', [CheckoutController::class, 'preview'])
            ->middleware('throttle:60,1,house-checkout-preview');
        Route::post('/checkout/confirm', [CheckoutController::class, 'confirm'])
            ->middleware('throttle:20,1,house-checkout-confirm');
    });

    Route::middleware('can:orders.view')->group(function () {
        Route::get('/orders', [OrderController::class, 'index'])
            ->middleware('throttle:60,1,house-orders');
        Route::get('/orders/{order}', [OrderController::class, 'show'])
            ->whereNumber('order')
            ->middleware('throttle:60,1,house-orders');
    });

    Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])
        ->whereNumber('order')
        ->middleware(['can:orders.cancel', 'throttle:20,1,house-order-cancel']);

    Route::middleware('can:payments.view')->group(function () {
        Route::get('/payment-methods', [HousePaymentMethodController::class, 'index'])
            ->middleware('throttle:60,1,house-payment-methods');
        Route::get('/payment-gateways', [HousePaymentGatewayController::class, 'index'])
            ->middleware('throttle:60,1,house-payment-gateways');
        Route::get('/payments', [PaymentSubmissionController::class, 'index'])
            ->middleware('throttle:60,1,house-payments');
        Route::get('/payments/{payment}', [PaymentSubmissionController::class, 'show'])
            ->whereNumber('payment')
            ->middleware('throttle:60,1,house-payments');
        Route::get('/payments/{payment}/proof', [PaymentSubmissionController::class, 'proof'])
            ->whereNumber('payment')
            ->middleware('throttle:30,1,house-payment-proof');
        Route::get('/invoices', [InvoiceController::class, 'index'])
            ->middleware('throttle:60,1,house-invoices');
        Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])
            ->whereNumber('invoice')
            ->middleware('throttle:60,1,house-invoices');
        Route::get('/invoices/{invoice}/pdf', [InvoiceController::class, 'pdf'])
            ->whereNumber('invoice')
            ->middleware('throttle:30,1,house-invoice-pdf');
    });

    Route::post('/orders/{order}/payments', [PaymentSubmissionController::class, 'store'])
        ->whereNumber('order')
        ->middleware(['can:payments.submit', 'throttle:10,1,house-payment-submit']);

    Route::post('/orders/{order}/gateway-checkout', [GatewayCheckoutController::class, 'store'])
        ->whereNumber('order')
        ->middleware(['can:payments.submit', 'throttle:10,1,house-gateway-checkout']);

    Route::middleware('can:subscriptions.view')->group(function () {
        Route::get('/subscription', [HouseSubscriptionController::class, 'show'])
            ->middleware('throttle:60,1,house-subscription');
        Route::get('/features', [HouseSubscriptionController::class, 'features'])
            ->middleware(['subscription.active', 'throttle:60,1,house-feature-access']);
        Route::get('/features/{feature}', [HouseSubscriptionController::class, 'feature'])
            ->where('feature', '[a-z0-9-]{1,100}')
            ->middleware(['subscription.feature', 'throttle:60,1,house-feature-access']);
        Route::get('/renewals', [RenewalController::class, 'index'])
            ->middleware('throttle:60,1,house-renewals');
        Route::get('/billing-history', [BillingHistoryController::class, 'show'])
            ->middleware('throttle:60,1,house-billing-history');
        Route::post('/subscriptions/{subscription}/renewal/preview', [RenewalController::class, 'preview'])
            ->whereNumber('subscription')
            ->middleware('throttle:60,1,house-renewal-preview');
        Route::post('/subscriptions/{subscription}/renewal/confirm', [RenewalController::class, 'confirm'])
            ->whereNumber('subscription')
            ->middleware('throttle:20,1,house-renewal-confirm');
        Route::get('/subscriptions/{subscription}/plan-changes', [PlanChangeController::class, 'index'])
            ->whereNumber('subscription')
            ->middleware('throttle:60,1,house-plan-changes');
        Route::post('/subscriptions/{subscription}/plan-change/preview', [PlanChangeController::class, 'preview'])
            ->whereNumber('subscription')
            ->middleware('throttle:60,1,house-plan-change-preview');
        Route::post('/subscriptions/{subscription}/upgrade/confirm', [PlanChangeController::class, 'confirmUpgrade'])
            ->whereNumber('subscription')
            ->middleware('throttle:20,1,house-plan-change-upgrade');
        Route::post('/subscriptions/{subscription}/downgrade/confirm', [PlanChangeController::class, 'confirmDowngrade'])
            ->whereNumber('subscription')
            ->middleware('throttle:20,1,house-plan-change-downgrade');
        Route::post('/plan-changes/{planChange}/cancel', [PlanChangeController::class, 'cancel'])
            ->whereNumber('planChange')
            ->middleware('throttle:20,1,house-plan-change-cancel');
        Route::get('/subscriptions/{subscription}/auto-renewal', [AutoRenewalController::class, 'show'])
            ->whereNumber('subscription')
            ->middleware('throttle:60,1,house-auto-renewal');
        Route::put('/subscriptions/{subscription}/auto-renewal', [AutoRenewalController::class, 'update'])
            ->whereNumber('subscription')
            ->middleware('throttle:20,1,house-auto-renewal');
        Route::delete('/subscriptions/{subscription}/auto-renewal', [AutoRenewalController::class, 'destroy'])
            ->whereNumber('subscription')
            ->middleware('throttle:20,1,house-auto-renewal');
    });
});

Route::prefix('auth')->group(function () {
    Route::get('/session', function (Request $request) {
        $user = Auth::guard('web')->user();

        if ($user && (! $user->isActive() || $user->isOtpBlocked())) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $user = null;
        }

        return response()->json([
            'user' => $user?->toAuthPayload(),
        ]);
    })->middleware('throttle:120,1,auth-session');

    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:3,1,login');
    Route::post('/login/verify', [AuthController::class, 'verify'])->middleware('throttle:10,1,login-otp-verify');
    Route::post('/login/resend', [AuthController::class, 'resend'])->middleware('throttle:3,1,login-otp-resend');
    Route::post('/forgot-password', [AuthController::class, 'sendPasswordResetLink'])
        ->middleware('throttle:5,1,password-reset-request');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:10,1,password-reset-submit');

    Route::middleware(['auth:sanctum', EnsureUserIsActive::class, EnsureOtpAccountNotBlocked::class, 'throttle:10,1,login-otp-setting'])->patch(
        '/login-otp-setting',
        [AuthController::class, 'updateLoginOtpSetting'],
    );

    Route::middleware(['auth:sanctum', EnsureUserIsActive::class, EnsureOtpAccountNotBlocked::class, 'throttle:120,1,auth-user'])->get('/user', function (Request $request) {
        return response()->json([
            'user' => $request->user()->toAuthPayload(),
        ]);
    });

    Route::middleware(['auth:sanctum', EnsureUserIsActive::class, 'throttle:30,1,auth-logout'])->post('/logout', function (Request $request) {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Signed out.']);
    });
});

Route::middleware(['auth:sanctum', EnsureUserIsActive::class, EnsureOtpAccountNotBlocked::class, 'throttle:60,1,profile'])
    ->prefix('profile')
    ->group(function () {
        Route::get('/', [ProfileController::class, 'show']);
        Route::patch('/', [ProfileController::class, 'update'])->middleware('throttle:20,1,profile-update');
        Route::put('/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:5,1,profile-password');
        Route::post('/avatar', [ProfileController::class, 'updateAvatar'])->middleware('throttle:10,1,profile-avatar');
        Route::delete('/avatar', [ProfileController::class, 'destroyAvatar'])->middleware('throttle:10,1,profile-avatar');
    });

Route::middleware([
    'auth:sanctum',
    EnsureUserIsActive::class,
    EnsureOtpAccountNotBlocked::class,
    EnsureSuperAdmin::class,
    'throttle:60,1,admin',
])->prefix('admin')->group(function () {
    Route::get('/houses/options', [AdminHouseController::class, 'options']);
    Route::get('/houses', [AdminHouseController::class, 'index']);
    Route::post('/houses', [AdminHouseController::class, 'store']);
    Route::get('/houses/{house}/activity', [AdminHouseController::class, 'activity']);
    Route::delete('/houses/{house}', [AdminHouseController::class, 'destroy']);
    Route::get('/houses/{house}', [AdminHouseController::class, 'show']);
    Route::patch('/houses/{house}', [AdminHouseController::class, 'update']);
    Route::get('/houses/{house}/members', [AdminHouseMemberController::class, 'index']);
    Route::put('/houses/{house}/members/{user}', [AdminHouseMemberController::class, 'store']);
    Route::delete('/houses/{house}/members/{user}', [AdminHouseMemberController::class, 'destroy']);
    Route::put('/houses/{house}/members/{user}/access', [AdminHouseMemberController::class, 'syncAccess']);
    Route::get('/houses/{house}/roles', [AdminRoleController::class, 'index']);
    Route::post('/houses/{house}/roles', [AdminRoleController::class, 'store']);
    Route::patch('/houses/{house}/roles/{role}', [AdminRoleController::class, 'update']);
    Route::put('/houses/{house}/roles/{role}/permissions', [AdminRoleController::class, 'syncPermissions']);
    Route::delete('/houses/{house}/roles/{role}', [AdminRoleController::class, 'destroy']);
    Route::get('/roles', [AdminRoleController::class, 'all']);
    Route::post('/roles', [AdminRoleController::class, 'storeAdmin']);
    Route::get('/roles/{role}', [AdminRoleController::class, 'showById']);
    Route::patch('/roles/{role}', [AdminRoleController::class, 'updateAdmin']);
    Route::delete('/roles/{role}', [AdminRoleController::class, 'destroyAdmin']);
    Route::get('/roles/{role}/activity', [AdminRoleController::class, 'activityById']);
    Route::get('/members', [AdminMemberController::class, 'index']);
    Route::get('/members/{user}', [AdminMemberController::class, 'show']);
    Route::get('/audit-logs', [AdminAuditLogController::class, 'index']);
    Route::get('/permissions', [AdminPermissionController::class, 'index']);
    Route::post('/permissions', [AdminPermissionController::class, 'store']);
    Route::get('/permissions/{permission}', [AdminPermissionController::class, 'show']);
    Route::patch('/permissions/{permission}', [AdminPermissionController::class, 'update']);
    Route::delete('/permissions/{permission}', [AdminPermissionController::class, 'destroy']);
    Route::get('/users', [AdminUserController::class, 'index']);
    Route::post('/users', [AdminUserController::class, 'store']);
    Route::patch('/users/{user}', [AdminUserController::class, 'update']);
    Route::delete('/users/{user}', [AdminUserController::class, 'destroy']);
    Route::post('/users/{user}/avatar', [AdminUserController::class, 'updateAvatar'])->middleware('throttle:10,1,admin-user-avatar');
    Route::delete('/users/{user}/avatar', [AdminUserController::class, 'destroyAvatar'])->middleware('throttle:10,1,admin-user-avatar');
    Route::get('/blocked-users', [OtpBlockedAccountController::class, 'index']);
    Route::post('/users/{user}/unblock', [OtpBlockedAccountController::class, 'unblock']);
    Route::post('/project-logo', [ProjectLogoController::class, 'store'])->middleware('throttle:5,1,admin-project-logo');
    Route::get('/plans', [AdminPlanController::class, 'index']);
    Route::post('/plans', [AdminPlanController::class, 'store'])->middleware('throttle:30,1,admin-plans');
    Route::get('/plans/{plan}', [AdminPlanController::class, 'show']);
    Route::patch('/plans/{plan}', [AdminPlanController::class, 'update'])->middleware('throttle:30,1,admin-plans');
    Route::delete('/plans/{plan}', [AdminPlanController::class, 'destroy'])->middleware('throttle:30,1,admin-plans');
    Route::get('/features', [AdminFeatureController::class, 'index']);
    Route::post('/features', [AdminFeatureController::class, 'store'])->middleware('throttle:30,1,admin-features');
    Route::get('/coupons', [AdminCouponController::class, 'index']);
    Route::post('/coupons', [AdminCouponController::class, 'store'])->middleware('throttle:30,1,admin-coupons');
    Route::patch('/coupons/{coupon}', [AdminCouponController::class, 'update'])->middleware('throttle:30,1,admin-coupons');
    Route::get('/payment-gateways', [AdminPaymentGatewayController::class, 'index']);
    Route::post('/payment-gateways', [AdminPaymentGatewayController::class, 'store'])
        ->middleware('throttle:30,1,admin-payment-gateways');
    Route::get('/payment-gateways/{paymentGateway}', [AdminPaymentGatewayController::class, 'show'])
        ->whereNumber('paymentGateway');
    Route::patch('/payment-gateways/{paymentGateway}', [AdminPaymentGatewayController::class, 'update'])
        ->whereNumber('paymentGateway')
        ->middleware('throttle:30,1,admin-payment-gateways');
    Route::get('/payment-methods', [AdminPaymentMethodController::class, 'index']);
    Route::post('/payment-methods', [AdminPaymentMethodController::class, 'store'])
        ->middleware('throttle:30,1,admin-payment-methods');
    Route::get('/payment-methods/{paymentMethod}', [AdminPaymentMethodController::class, 'show'])
        ->whereNumber('paymentMethod');
    Route::patch('/payment-methods/{paymentMethod}', [AdminPaymentMethodController::class, 'update'])
        ->whereNumber('paymentMethod')
        ->middleware('throttle:30,1,admin-payment-methods');
    Route::post('/payment-methods/{paymentMethod}/logo', [AdminPaymentMethodController::class, 'updateLogo'])
        ->whereNumber('paymentMethod')
        ->middleware('throttle:10,1,admin-payment-method-logo');
    Route::delete('/payment-methods/{paymentMethod}/logo', [AdminPaymentMethodController::class, 'destroyLogo'])
        ->whereNumber('paymentMethod')
        ->middleware('throttle:10,1,admin-payment-method-logo');
    Route::get('/payments/summary', [AdminPaymentController::class, 'summary'])
        ->middleware('throttle:60,1,admin-payments');
    Route::get('/payments', [AdminPaymentController::class, 'index'])
        ->middleware('throttle:60,1,admin-payments');
    Route::get('/payments/{payment}', [AdminPaymentController::class, 'show'])
        ->whereNumber('payment')
        ->middleware('throttle:60,1,admin-payments');
    Route::get('/payments/{payment}/proof', [AdminPaymentController::class, 'proof'])
        ->whereNumber('payment')
        ->middleware('throttle:30,1,admin-payment-proof');
    Route::post('/payments/{payment}/approve', [AdminPaymentController::class, 'approve'])
        ->whereNumber('payment')
        ->middleware('throttle:20,1,admin-payment-verify');
    Route::post('/payments/{payment}/reject', [AdminPaymentController::class, 'reject'])
        ->whereNumber('payment')
        ->middleware('throttle:20,1,admin-payment-verify');
    Route::get('/invoices', [AdminInvoiceController::class, 'index'])
        ->middleware('throttle:60,1,admin-invoices');
    Route::get('/invoices/{invoice}', [AdminInvoiceController::class, 'show'])
        ->whereNumber('invoice')
        ->middleware('throttle:60,1,admin-invoices');
    Route::get('/invoices/{invoice}/pdf', [AdminInvoiceController::class, 'pdf'])
        ->whereNumber('invoice')
        ->middleware('throttle:30,1,admin-invoice-pdf');
});
