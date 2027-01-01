<?php

namespace App\Exceptions;

use App\Enums\PaymentStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class PaymentVerificationException extends RuntimeException
{
    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 409);
    }

    public static function alreadyProcessed(PaymentStatus $status): self
    {
        return new self("This payment has already been {$status->value}.");
    }

    public static function amountMismatch(): self
    {
        return new self('Payment amount does not match the order total.');
    }

    public static function houseInactive(): self
    {
        return new self('Payments for an inactive House cannot be verified.');
    }
}
