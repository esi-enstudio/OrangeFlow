<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePaymentGatewayRequest;
use App\Http\Requests\UpdatePaymentGatewayRequest;
use App\Models\PaymentGateway;
use App\Services\PaymentGatewayManager;
use App\Services\PaymentGatewayService;
use Illuminate\Http\JsonResponse;

class AdminPaymentGatewayController extends Controller
{
    public function __construct(
        private readonly PaymentGatewayService $gateways,
        private readonly PaymentGatewayManager $manager,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'payment_gateways' => $this->gateways->listPayloads(),
            'supported_drivers' => $this->manager->supportedDrivers(),
        ]);
    }

    public function store(StorePaymentGatewayRequest $request): JsonResponse
    {
        $gateway = $this->gateways->create($request->validated(), $request->user());

        return response()->json([
            'payment_gateway' => $this->gateways->payload($gateway),
        ], 201);
    }

    public function show(int $paymentGateway): JsonResponse
    {
        $gateway = PaymentGateway::query()->findOrFail($paymentGateway);

        return response()->json([
            'payment_gateway' => $this->gateways->payload($gateway),
            'supported_drivers' => $this->manager->supportedDrivers(),
        ]);
    }

    public function update(UpdatePaymentGatewayRequest $request, int $paymentGateway): JsonResponse
    {
        $gateway = PaymentGateway::query()->findOrFail($paymentGateway);
        $updated = $this->gateways->update($gateway, $request->validated(), $request->user());

        return response()->json([
            'payment_gateway' => $this->gateways->payload($updated),
        ]);
    }
}
