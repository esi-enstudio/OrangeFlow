<?php

namespace App\Http\Controllers;

use App\Enums\PaymentStatus;
use App\Http\Controllers\Concerns\FormatsOrderPayloads;
use App\Http\Controllers\Concerns\FormatsPaymentPayloads;
use App\Http\Requests\ApprovePaymentRequest;
use App\Http\Requests\IndexAdminPaymentRequest;
use App\Http\Requests\RejectPaymentRequest;
use App\Http\Requests\ShowAdminPaymentRequest;
use App\Models\PaymentSubmission;
use App\Models\Scopes\HouseScope;
use App\Models\Scopes\UserHouseScope;
use App\Services\PaymentProofService;
use App\Services\PaymentVerificationService;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminPaymentController extends Controller
{
    use FormatsOrderPayloads, FormatsPaymentPayloads;

    public function summary(): JsonResponse
    {
        $query = PaymentSubmission::query()->withoutGlobalScope(HouseScope::class);

        $collected = (clone $query)
            ->where('status', PaymentStatus::Approved->value)
            ->sum('amount');

        return response()->json([
            'summary' => [
                'total_payments' => (clone $query)->count(),
                'pending_payments' => (clone $query)
                    ->where('status', PaymentStatus::PendingVerification->value)
                    ->count(),
                'approved_payments' => (clone $query)
                    ->where('status', PaymentStatus::Approved->value)
                    ->count(),
                'rejected_payments' => (clone $query)
                    ->where('status', PaymentStatus::Rejected->value)
                    ->count(),
                'total_collected_amount' => Money::normalize((string) ($collected ?? '0')),
                'currency' => 'BDT',
            ],
        ]);
    }

    public function index(IndexAdminPaymentRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $query = $this->adminQuery();

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['house_id'])) {
            $query->where('house_id', $filters['house_id']);
        }

        if (! empty($filters['order_id'])) {
            $query->where('subscription_order_id', $filters['order_id']);
        }

        if (! empty($filters['transaction_id'])) {
            $query->where('transaction_id', 'like', '%'.$filters['transaction_id'].'%');
        }

        $paginator = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json([
            'payments' => collect($paginator->items())
                ->map(fn (PaymentSubmission $payment): array => $this->adminPaymentPayload($payment))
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

    public function show(ShowAdminPaymentRequest $request, int $payment): JsonResponse
    {
        return response()->json([
            'payment' => $this->adminPaymentPayload($this->findAdminPayment($payment)),
        ]);
    }

    public function proof(
        ShowAdminPaymentRequest $request,
        int $payment,
        PaymentProofService $proofs,
    ): StreamedResponse {
        return $proofs->response($this->findAdminPayment($payment));
    }

    public function approve(
        ApprovePaymentRequest $request,
        int $payment,
        PaymentVerificationService $verification,
    ): JsonResponse {
        $approved = $verification->approve($payment, $request->user());

        return response()->json([
            'payment' => $this->adminPaymentPayload($this->findAdminPayment($approved->getKey())),
        ]);
    }

    public function reject(
        RejectPaymentRequest $request,
        int $payment,
        PaymentVerificationService $verification,
    ): JsonResponse {
        $rejected = $verification->reject(
            $payment,
            (string) $request->validated('rejection_reason'),
            $request->user(),
        );

        return response()->json([
            'payment' => $this->adminPaymentPayload($this->findAdminPayment($rejected->getKey())),
        ]);
    }

    /**
     * @return Builder<PaymentSubmission>
     */
    private function adminQuery(): Builder
    {
        return PaymentSubmission::query()
            ->withoutGlobalScope(HouseScope::class)
            ->with([
                'order' => fn ($query) => $query->withoutGlobalScope(HouseScope::class),
                'user' => fn ($query) => $query->withoutGlobalScope(UserHouseScope::class),
                'verifiedBy' => fn ($query) => $query->withoutGlobalScope(UserHouseScope::class),
                'house',
            ]);
    }

    private function findAdminPayment(int $paymentId): PaymentSubmission
    {
        return $this->adminQuery()
            ->whereKey($paymentId)
            ->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function adminPaymentPayload(PaymentSubmission $payment): array
    {
        $payload = $this->paymentPayload($payment, true);
        $house = $payment->relationLoaded('house') ? $payment->house : null;
        $order = $payment->relationLoaded('order') ? $payment->order : null;

        $payload['house'] = $house === null ? null : [
            'id' => (string) $house->getKey(),
            'name' => $house->name,
            'code' => $house->code,
            'email' => $house->email,
            'address' => $house->address,
            'district' => $house->district,
            'region' => $house->region,
            'is_active' => $house->is_active,
        ];
        $payload['order'] = $order === null ? null : $this->orderPayload($order, true);

        return $payload;
    }
}
