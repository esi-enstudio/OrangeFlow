<?php

namespace App\Exceptions;

use App\Enums\SubscriptionOrderStatus;
use App\Enums\SubscriptionStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class SubscriptionException extends RuntimeException
{
    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 409);
    }

    public static function orderNotPaid(SubscriptionOrderStatus $status): self
    {
        return new self(
            "Only paid orders can activate a subscription (current status: {$status->value}).",
        );
    }

    public static function houseInactive(): self
    {
        return new self('Subscriptions for an inactive House cannot be managed.');
    }

    public static function invalidTransition(SubscriptionStatus $from, SubscriptionStatus $to): self
    {
        return new self(
            "Subscription status cannot transition from {$from->value} to {$to->value}.",
        );
    }

    public static function notRenewable(SubscriptionStatus $status): self
    {
        return new self(
            "Only active or expired subscriptions can be renewed (current status: {$status->value}).",
        );
    }

    public static function renewalMissingSubscription(): self
    {
        return new self('The renewal order is not linked to a subscription.');
    }
}
