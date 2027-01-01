<?php

namespace App\Exceptions;

use App\Enums\SubscriptionStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class RenewalException extends RuntimeException
{
    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 409);
    }

    public static function notCurrent(): self
    {
        return new self('Only the current subscription can be renewed.');
    }

    public static function notRenewable(SubscriptionStatus $status): self
    {
        return new self(
            "Only active or expired subscriptions can be renewed (current status: {$status->value}).",
        );
    }

    public static function pendingRenewal(): self
    {
        return new self('A renewal order is already pending for this subscription.');
    }

    public static function missingSubscription(): self
    {
        return new self('The renewal order is not linked to a subscription.');
    }
}
