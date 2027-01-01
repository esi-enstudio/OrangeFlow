<?php

namespace App\Exceptions;

use App\Enums\SubscriptionOrderStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class InvalidOrderStatusTransitionException extends RuntimeException
{
    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 409);
    }

    public static function notAllowed(SubscriptionOrderStatus $from, SubscriptionOrderStatus $to): self
    {
        return new self("Order status cannot transition from {$from->value} to {$to->value}.");
    }

    public static function houseCancelNotAllowed(SubscriptionOrderStatus $from): self
    {
        return new self("Only pending payment orders can be cancelled (current status: {$from->value}).");
    }

    public static function expiredPayment(): self
    {
        return new self('Expired orders cannot accept payment.');
    }

    public static function expiredCancellation(): self
    {
        return new self('Expired orders cannot be cancelled.');
    }
}
