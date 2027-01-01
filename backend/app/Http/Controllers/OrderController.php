<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsOrderPayloads;
use App\Http\Requests\CancelOrderRequest;
use App\Http\Requests\IndexOrderRequest;
use App\Http\Requests\ShowOrderRequest;
use App\Models\House;
use App\Models\SubscriptionOrder;
use App\Services\SubscriptionOrderService;
use Illuminate\Http\JsonResponse;

class OrderController extends Controller
{
    use FormatsOrderPayloads;

    public function index(IndexOrderRequest $request, SubscriptionOrderService $orders): JsonResponse
    {
        $house = $this->activeHouse();
        $orders->expireOverdueOrders($house);

        $filters = $request->validated();
        $query = SubscriptionOrder::query()
            ->where('house_id', $house->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $paginator = $query->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json([
            'orders' => collect($paginator->items())
                ->map(fn (SubscriptionOrder $order): array => $this->orderPayload($order))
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

    public function show(
        ShowOrderRequest $request,
        int $order,
        SubscriptionOrderService $orders,
    ): JsonResponse {
        $house = $this->activeHouse();
        $orders->expireOverdueOrders($house);

        $subscriptionOrder = $this->findHouseOrder($order);

        return response()->json([
            'order' => $this->orderPayload($subscriptionOrder, true),
        ]);
    }

    public function cancel(
        CancelOrderRequest $request,
        int $order,
        SubscriptionOrderService $orders,
    ): JsonResponse {
        $house = $this->activeHouse();
        $orders->expireOverdueOrders($house);

        $subscriptionOrder = $this->findHouseOrder($order);
        $subscriptionOrder = $orders->cancel($subscriptionOrder, $request->user());

        return response()->json([
            'order' => $this->orderPayload($subscriptionOrder, true),
        ]);
    }

    private function activeHouse(): House
    {
        $house = tenant();

        abort_unless($house instanceof House && $house->isActive(), 403, 'Forbidden.');

        return $house;
    }

    private function findHouseOrder(int $orderId): SubscriptionOrder
    {
        return SubscriptionOrder::query()
            ->whereKey($orderId)
            ->firstOrFail();
    }
}
