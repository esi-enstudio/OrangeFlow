<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class GatewayException extends RuntimeException
{
    public function __construct(string $message, private readonly int $status = 409)
    {
        parent::__construct($message);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], $this->status);
    }

    public static function unsupportedDriver(): self
    {
        return new self('The selected payment gateway driver is not supported.', 422);
    }

    public static function notConfigured(): self
    {
        return new self('This payment gateway is not configured.');
    }

    public static function inactive(): self
    {
        return new self('This payment gateway is not active.');
    }

    public static function maxAttempts(): self
    {
        return new self('Maximum payment attempts reached for this order.');
    }

    public static function initializationFailed(): self
    {
        return new self('Unable to start the gateway checkout. Please try again.', 502);
    }

    public static function orderNotPayable(): self
    {
        return new self('This order cannot be paid online in its current status.');
    }

    public static function notRecurring(): self
    {
        return new self('This payment gateway does not support recurring payments.');
    }

    public static function tokenMissing(): self
    {
        return new self('No saved recurring payment token is available for this gateway.');
    }
}
