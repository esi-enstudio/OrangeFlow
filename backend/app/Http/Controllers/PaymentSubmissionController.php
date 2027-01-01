<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentProofStorageException;
use App\Http\Controllers\Concerns\FormatsPaymentPayloads;
use App\Http\Requests\IndexPaymentRequest;
use App\Http\Requests\ShowPaymentRequest;
use App\Http\Requests\StorePaymentRequest;
use App\Models\House;
use App\Models\PaymentSubmission;
use App\Models\SubscriptionOrder;
use App\Services\PaymentProofService;
use App\Services\PaymentSubmissionService;
use App\Services\SubscriptionOrderService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentSubmissionController extends Controller
{
    use FormatsPaymentPayloads;

    public function index(IndexPaymentRequest $request): JsonResponse
    {
        $house = $this->activeHouse();
        $filters = $request->validated();

        $query = PaymentSubmission::query()
            ->with(['order', 'user', 'verifiedBy'])
            ->where('house_id', $house->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['order_id'])) {
            $query->where('subscription_order_id', $filters['order_id']);
        }

        $paginator = $query->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json([
            'payments' => collect($paginator->items())
                ->map(fn (PaymentSubmission $payment): array => $this->paymentPayload($payment))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(ShowPaymentRequest $request, int $payment): JsonResponse
    {
        $this->activeHouse();

        $submission = $this->findHousePayment($payment);

        return response()->json([
            'payment' => $this->paymentPayload($submission),
        ]);
    }

    public function store(
        StorePaymentRequest $request,
        int $order,
        PaymentSubmissionService $payments,
        SubscriptionOrderService $orders,
    ): JsonResponse {
        $house = $this->activeHouse();
        $orders->expireOverdueOrders($house);

        $subscriptionOrder = SubscriptionOrder::query()
            ->whereKey($order)
            ->firstOrFail();

        try {
            $payment = $payments->submit(
                $subscriptionOrder,
                $request->validated(),
                $request->file('screenshot'),
                $request->user(),
            );
        } catch (PaymentProofStorageException) {
            return response()->json([
                'message' => 'The payment proof could not be stored. Please try again later.',
            ], 500);
        }

        $loaded = PaymentSubmission::query()
            ->with(['order', 'user', 'verifiedBy'])
            ->whereKey($payment->getKey())
            ->firstOrFail();

        return response()->json([
            'payment' => $this->paymentPayload($loaded),
        ], 201);
    }

    public function proof(
        ShowPaymentRequest $request,
        int $payment,
        PaymentProofService $proofs,
    ): StreamedResponse {
        $this->activeHouse();

        return $proofs->response($this->findHousePayment($payment));
    }

    private function activeHouse(): House
    {
        $house = tenant();

        abort_unless($house instanceof House && $house->isActive(), 403, 'Forbidden.');

        return $house;
    }

    private function findHousePayment(int $paymentId): PaymentSubmission
    {
        return PaymentSubmission::query()
            ->with(['order', 'user', 'verifiedBy'])
            ->whereKey($paymentId)
            ->firstOrFail();
    }
}
