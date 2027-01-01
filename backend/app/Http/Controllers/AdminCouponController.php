<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCouponRequest;
use App\Http\Requests\UpdateCouponRequest;
use App\Models\Coupon;
use App\Services\CouponService;
use Illuminate\Http\JsonResponse;

class AdminCouponController extends Controller
{
    public function index(): JsonResponse
    {
        $coupons = Coupon::query()
            ->orderBy('code')
            ->get()
            ->map(fn (Coupon $coupon): array => $this->couponPayload($coupon))
            ->values();

        return response()->json(['coupons' => $coupons]);
    }

    public function store(StoreCouponRequest $request, CouponService $couponService): JsonResponse
    {
        $coupon = $couponService->create($request->validated(), $request->user());

        return response()->json(['coupon' => $this->couponPayload($coupon)], 201);
    }

    public function update(
        UpdateCouponRequest $request,
        Coupon $coupon,
        CouponService $couponService,
    ): JsonResponse {
        $coupon = $couponService->update($coupon, $request->validated(), $request->user());

        return response()->json(['coupon' => $this->couponPayload($coupon)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function couponPayload(Coupon $coupon): array
    {
        return [
            'id' => $coupon->getKey(),
            'code' => $coupon->code,
            'description' => $coupon->description,
            'discount_type' => $coupon->discount_type->value,
            'discount_value' => $coupon->discount_value,
            'max_discount_amount' => $coupon->max_discount_amount,
            'min_purchase_amount' => $coupon->min_purchase_amount,
            'valid_from' => $coupon->valid_from?->toIso8601String(),
            'valid_until' => $coupon->valid_until?->toIso8601String(),
            'is_active' => $coupon->is_active,
            'created_at' => $coupon->created_at?->toIso8601String(),
            'updated_at' => $coupon->updated_at?->toIso8601String(),
        ];
    }
}
