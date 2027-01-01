<?php

namespace App\Http\Middleware;

use App\Models\House;
use App\Services\SubscriptionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveSubscription
{
    public function handle(Request $request, Closure $next): Response
    {
        $house = tenant();

        if (! $house instanceof House || ! $house->isActive()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $subscription = app(SubscriptionService::class)->activeForHouse($house);

        if ($subscription === null) {
            return response()->json([
                'message' => 'Your subscription is not active. Please renew your plan.',
                'code' => 'subscription_inactive',
            ], 403);
        }

        $request->attributes->set('current_subscription', $subscription);

        return $next($request);
    }
}
