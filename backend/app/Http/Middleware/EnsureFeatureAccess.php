<?php

namespace App\Http\Middleware;

use App\Models\House;
use App\Services\SubscriptionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureFeatureAccess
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

        $feature = strtolower(trim((string) $request->route('feature', '')));

        if ($feature === '' || ! $subscription->hasFeature($feature)) {
            return response()->json([
                'message' => "Your current plan does not include the {$feature} feature.",
                'code' => 'feature_unavailable',
            ], 403);
        }

        $request->attributes->set('current_subscription', $subscription);

        return $next($request);
    }
}
