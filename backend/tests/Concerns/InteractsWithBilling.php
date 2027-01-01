<?php

namespace Tests\Concerns;

use App\Models\House;
use App\Models\User;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

trait InteractsWithBilling
{
    protected function setUpBilling(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        config([
            'filesystems.payment_logo_disk' => 'public',
            'billing.payment_proof_disk' => 'local',
            'billing.payment_screenshot_required' => true,
            'billing.payment_proof_max_size_kb' => 5120,
            'billing.payment_method_logo_max_size_kb' => 2048,
        ]);
        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Accept' => 'application/json',
        ]);
    }

    protected function superAdmin(): User
    {
        return User::factory()->create(['legacy_role' => 'super_admin']);
    }

    protected function member(): User
    {
        return User::factory()->create(['legacy_role' => 'member']);
    }

    protected function house(string $code, string $name): House
    {
        return House::create(['code' => $code, 'name' => $name]);
    }

    protected function createFeature(User $superAdmin, string $name, string $slug): int
    {
        return (int) $this->actingAs($superAdmin)
            ->postJson('/api/admin/features', [
                'name' => $name,
                'slug' => $slug,
                'sort_order' => 1,
            ])
            ->assertCreated()
            ->json('feature.id');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function createBillingPlan(User $superAdmin, array $overrides = []): array
    {
        return $this->actingAs($superAdmin)
            ->postJson('/api/admin/plans', [
                'name' => 'Professional Plan',
                'slug' => 'professional-plan',
                'description' => 'For growing houses',
                'display_order' => 2,
                'is_active' => true,
                'prices' => [
                    [
                        'billing_cycle' => 'monthly',
                        'price' => '1000.00',
                        'discount' => '0.00',
                        'duration_days' => 30,
                    ],
                ],
                'feature_ids' => [],
                'limits' => [
                    'max_employees' => 100,
                    'max_users' => 20,
                ],
                ...$overrides,
            ])
            ->assertCreated()
            ->json('plan');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function createPaymentMethod(User $superAdmin, array $overrides = []): array
    {
        return $this->actingAs($superAdmin)
            ->postJson('/api/admin/payment-methods', [
                'name' => 'bKash Personal',
                'payment_type' => 'bkash',
                'account_number' => '01712345678',
                'account_type' => 'Personal',
                'instructions' => 'Send money and submit the transaction ID.',
                'is_active' => true,
                ...$overrides,
            ])
            ->assertCreated()
            ->json('payment_method');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function createGateway(User $superAdmin, array $overrides = []): array
    {
        return $this->actingAs($superAdmin)
            ->postJson('/api/admin/payment-gateways', [
                'name' => 'SSLCommerz',
                'driver' => 'sslcommerz',
                'merchant_id' => 'MERCHANT-1',
                'credentials' => [
                    'store_id' => 'testbox',
                    'store_password' => 'testbox@ssl',
                ],
                'mode' => 'sandbox',
                'is_active' => true,
                'sort_order' => 0,
                ...$overrides,
            ])
            ->assertCreated()
            ->json('payment_gateway');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function createCoupon(User $superAdmin, array $overrides = []): array
    {
        return $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'SAVE10',
                'discount_type' => 'percentage',
                'discount_value' => '10',
                ...$overrides,
            ])
            ->assertCreated()
            ->json('coupon');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function confirmOrder(
        User $admin,
        House $house,
        int $planId,
        string $billingCycle = 'monthly',
        array $extra = [],
    ): int {
        return (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $planId,
                'billing_cycle' => $billingCycle,
                ...$extra,
            ])
            ->assertCreated()
            ->json('order.id');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function submitPayment(
        User $admin,
        House $house,
        int $orderId,
        int $paymentMethodId,
        array $overrides = [],
    ): int {
        return (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->post("/api/house/orders/{$orderId}/payments", [
                'payment_method_id' => $paymentMethodId,
                'amount' => '1000.00',
                'sender_number' => '01712345678',
                'transaction_id' => 'TXN-'.Str::upper(Str::random(10)),
                'payment_date' => now()->toDateString(),
                'screenshot' => UploadedFile::fake()->image('proof.png', 300, 200),
                ...$overrides,
            ])
            ->assertCreated()
            ->json('payment.id');
    }

    /**
     * @return array<string, mixed>
     */
    protected function approvePayment(User $superAdmin, int $paymentId): array
    {
        return $this->actingAs($superAdmin)
            ->postJson("/api/admin/payments/{$paymentId}/approve")
            ->assertOk()
            ->json('payment');
    }

    /**
     * @param  array<int, string>  $permissionNames
     */
    protected function attachHouseAdmin(
        User $superAdmin,
        House $house,
        User $member,
        array $permissionNames = [
            'plans.view',
            'orders.view',
            'orders.cancel',
            'payments.view',
            'payments.submit',
            'subscriptions.view',
        ],
    ): void {
        $permissionIds = [];

        foreach ($permissionNames as $permissionName) {
            $permissionId = Permission::query()
                ->where('name', $permissionName)
                ->where('guard_name', 'web')
                ->value('id');

            if ($permissionId === null) {
                $permissionId = $this->actingAs($superAdmin)
                    ->postJson('/api/admin/permissions', ['name' => $permissionName])
                    ->assertCreated()
                    ->json('permission.id');
            }

            $permissionIds[] = $permissionId;
        }

        $roleId = $this->actingAs($superAdmin)
            ->postJson("/api/admin/houses/{$house->getKey()}/roles", [
                'name' => 'Billing Admin',
                'permission_ids' => $permissionIds,
            ])
            ->assertCreated()
            ->json('role.id');

        $this->actingAs($superAdmin)
            ->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();

        $this->actingAs($superAdmin)
            ->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
                'role_ids' => [$roleId],
                'permission_ids' => [],
            ])
            ->assertOk();
    }

    protected function attachMember(User $superAdmin, House $house, User $member): void
    {
        $this->actingAs($superAdmin)
            ->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    protected function withHouseContext(House $house, Closure $callback): mixed
    {
        $previousHouse = tenancy()->initialized ? tenant() : null;

        if ($previousHouse !== null) {
            tenancy()->end();
        }

        tenancy()->initialize($house);

        try {
            return $callback();
        } finally {
            tenancy()->end();

            if ($previousHouse instanceof House) {
                tenancy()->initialize($previousHouse);
            }
        }
    }
}
