<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class InvoiceException extends RuntimeException
{
    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 409);
    }

    public static function paymentNotApproved(): self
    {
        return new self('An invoice can only be generated for an approved payment.');
    }

    public static function orderNotPaid(): self
    {
        return new self('An invoice cannot be generated until the subscription order is paid.');
    }
}
