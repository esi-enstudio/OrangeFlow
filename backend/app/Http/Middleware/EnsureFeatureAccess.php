<?php

namespace App\Http\Middleware;

use App\Models\Subscription;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureFeatureAccess extends EnsureActiveSubscription
{
    public function handle(Request $request, Closure $next): Response
    {
        return parent::handle($request, function (Request $request) use ($next): Response {
            $subscription = $request->attributes->get('current_subscription');

            if (! $subscription instanceof Subscription) {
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

            return $next($request);
        });
    }
}
