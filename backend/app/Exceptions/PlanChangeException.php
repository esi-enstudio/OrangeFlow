<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class PlanChangeException extends RuntimeException
{
    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 409);
    }

    public static function invalidSubscriptionStatus(string $status): self
    {
        return new self("Subscriptions with status {$status} cannot be changed.");
    }

    public static function samePlan(): self
    {
        return new self('The target plan is the current plan.');
    }

    public static function invalidDirection(string $direction): self
    {
        return new self("Cannot {$direction} to this plan.");
    }

    public static function pendingChangeExists(): self
    {
        return new self('An unresolved plan change already exists for this subscription.');
    }

    public static function scheduledDowngradeExists(): self
    {
        return new self('A downgrade is already scheduled for this subscription.');
    }

    public static function notCancellable(): self
    {
        return new self('This plan change can no longer be cancelled.');
    }

    public static function upgradeNotPaid(): self
    {
        return new self('Only paid upgrade orders can change a subscription plan.');
    }
}
