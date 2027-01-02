<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\House;
use App\Models\PlanPrice;
use App\Models\SubscriptionOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PlanCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_house_admin_can_preview_checkout_with_server_side_pricing_and_coupon(): void
    {
        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-CHK-1', 'Checkout House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);

        $plan = $this->createCheckoutPlan($superAdmin);

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => ' save10 ',
                'description' => 'Save ten percent',
                'discount_type' => 'percentage',
                'discount_value' => '10',
                'max_discount_amount' => '50',
                'min_purchase_amount' => '500',
            ])
            ->assertCreated()
            ->assertJsonPath('coupon.code', 'SAVE10');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/preview', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
                'coupon_code' => 'save10',
                'plan_price' => '1.00',
                'total' => '1.00',
            ])
            ->assertOk()
            ->assertJsonPath('checkout.plan.id', $plan['id'])
            ->assertJsonPath('checkout.plan.name', 'Professional Plan')
            ->assertJsonPath('checkout.plan.slug', 'professional-plan')
            ->assertJsonPath('checkout.plan.description', 'For growing houses')
            ->assertJsonPath('checkout.billing_cycle', 'monthly')
            ->assertJsonPath('checkout.duration_days', 30)
            ->assertJsonPath('checkout.plan_price', '1000.00')
            ->assertJsonPath('checkout.plan_discount', '100.00')
            ->assertJsonPath('checkout.subtotal', '900.00')
            ->assertJsonPath('checkout.coupon.code', 'SAVE10')
            ->assertJsonPath('checkout.coupon.discount_type', 'percentage')
            ->assertJsonPath('checkout.coupon.discount_value', '10.00')
            ->assertJsonPath('checkout.coupon.discount', '50.00')
            ->assertJsonPath('checkout.coupon_discount', '50.00')
            ->assertJsonPath('checkout.total_discount', '150.00')
            ->assertJsonPath('checkout.tax_amount', '0.00')
            ->assertJsonPath('checkout.total', '850.00')
            ->assertJsonPath('checkout.currency', 'BDT');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/preview', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'yearly',
            ])
            ->assertOk()
            ->assertJsonPath('checkout.billing_cycle', 'yearly')
            ->assertJsonPath('checkout.duration_days', 365)
            ->assertJsonPath('checkout.plan_price', '10000.00')
            ->assertJsonPath('checkout.plan_discount', '1000.00')
            ->assertJsonPath('checkout.subtotal', '9000.00')
            ->assertJsonPath('checkout.coupon', null)
            ->assertJsonPath('checkout.coupon_discount', '0.00')
            ->assertJsonPath('checkout.total_discount', '1000.00')
            ->assertJsonPath('checkout.tax_amount', '0.00')
            ->assertJsonPath('checkout.total', '9000.00');

        $this->assertDatabaseCount('subscription_orders', 0);
    }

    public function test_invalid_expired_inactive_and_minimum_failed_coupons_are_rejected(): void
    {
        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-CHK-2', 'Coupon House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createCheckoutPlan($superAdmin);

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'MIN1000',
                'discount_type' => 'fixed',
                'discount_value' => '50',
                'min_purchase_amount' => '1000',
            ])
            ->assertCreated();

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'EXPIRED',
                'discount_type' => 'fixed',
                'discount_value' => '50',
                'valid_from' => now()->subDays(10)->toDateString(),
                'valid_until' => now()->subDay()->toDateString(),
            ])
            ->assertCreated();

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'FUTURE',
                'discount_type' => 'fixed',
                'discount_value' => '50',
                'valid_from' => now()->addDay()->toDateString(),
                'valid_until' => now()->addDays(10)->toDateString(),
            ])
            ->assertCreated();

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'INACTIVE',
                'discount_type' => 'fixed',
                'discount_value' => '50',
                'is_active' => false,
            ])
            ->assertCreated();

        foreach (['NOPE', 'min1000', 'expired', 'future', 'inactive'] as $code) {
            $this->actingAs($admin)
                ->withSession(['active_house_id' => $house->getKey()])
                ->postJson('/api/house/checkout/preview', [
                    'plan_id' => $plan['id'],
                    'billing_cycle' => 'monthly',
                    'coupon_code' => $code,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['coupon_code']);
        }

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'BIG5000',
                'discount_type' => 'fixed',
                'discount_value' => '5000',
            ])
            ->assertCreated();

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/preview', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
                'coupon_code' => 'BIG5000',
            ])
            ->assertOk()
            ->assertJsonPath('checkout.subtotal', '900.00')
            ->assertJsonPath('checkout.coupon_discount', '900.00')
            ->assertJsonPath('checkout.total', '0.00');

        $this->assertDatabaseCount('subscription_orders', 0);
    }

    public function test_confirming_checkout_creates_an_order_with_unique_number_and_immutable_snapshot(): void
    {
        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-CHK-3', 'Order House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createCheckoutPlan($superAdmin);

        $couponId = $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'FLAT100',
                'discount_type' => 'fixed',
                'discount_value' => '100',
            ])
            ->assertCreated()
            ->json('coupon.id');

        $response = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
                'coupon_code' => 'flat100',
                'total' => '1.00',
            ])
            ->assertCreated()
            ->assertJsonPath('order.status', 'pending_payment')
            ->assertJsonPath('order.house_id', (string) $house->getKey())
            ->assertJsonPath('order.plan.name', 'Professional Plan')
            ->assertJsonPath('order.plan.slug', 'professional-plan')
            ->assertJsonPath('order.billing_cycle', 'monthly')
            ->assertJsonPath('order.duration_days', 30)
            ->assertJsonPath('order.plan_price', '1000.00')
            ->assertJsonPath('order.plan_discount', '100.00')
            ->assertJsonPath('order.subtotal', '900.00')
            ->assertJsonPath('order.coupon_code', 'FLAT100')
            ->assertJsonPath('order.coupon_discount', '100.00')
            ->assertJsonPath('order.total_discount', '200.00')
            ->assertJsonPath('order.tax_amount', '0.00')
            ->assertJsonPath('order.total', '800.00')
            ->assertJsonPath('order.currency', 'BDT');

        $orderNumber = $response->json('order.order_number');
        $orderId = $response->json('order.id');

        $this->assertIsString($orderNumber);
        $this->assertMatchesRegularExpression('/^SO-\d{8}-[A-Z0-9]{8}$/', $orderNumber);

        $row = DB::table('subscription_orders')->where('id', $orderId)->first();
        $this->assertNotNull($row);
        $this->assertSame((string) $house->getKey(), (string) $row->house_id);
        $this->assertSame($admin->id, (int) $row->user_id);
        $this->assertSame($couponId, (int) $row->coupon_id);

        $order = SubscriptionOrder::withoutGlobalScopes()->findOrFail($orderId);
        $this->assertSame('800.00', $order->total_amount);
        $this->assertSame('Employee Management', $order->plan_snapshot['features'][0]['name']);
        $this->assertSame('employee-management', $order->plan_snapshot['features'][0]['slug']);
        $this->assertSame(100, $order->plan_snapshot['limits']['max_employees']);
        $this->assertSame('FLAT100', $order->pricing_snapshot['coupon']['code']);
        $this->assertSame('1000.00', $order->pricing_snapshot['plan_price']);
        $this->assertSame('1', (string) $order->pricing_snapshot['price_version']);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'event' => 'subscription_order.created',
            'auditable_type' => SubscriptionOrder::class,
            'auditable_id' => $orderId,
        ]);

        $originalPlanPriceId = $row->plan_price_id;

        $this->actingAs($superAdmin)
            ->patchJson("/api/admin/plans/{$plan['id']}", [
                'name' => 'Professional Plan Renamed',
                'prices' => [
                    [
                        'billing_cycle' => 'monthly',
                        'price' => '2500.00',
                        'discount' => '0.00',
                        'duration_days' => 30,
                    ],
                ],
                'limits' => ['max_employees' => 999],
            ])
            ->assertOk();

        $oldPrice = PlanPrice::query()->findOrFail($originalPlanPriceId);
        $this->assertFalse($oldPrice->is_current);
        $this->assertSame('1000.00', $oldPrice->price);

        $order->refresh();
        $this->assertSame('Professional Plan', $order->plan_snapshot['name']);
        $this->assertSame('1000.00', $order->pricing_snapshot['plan_price']);
        $this->assertSame('800.00', $order->total_amount);
        $this->assertSame(100, $order->plan_snapshot['limits']['max_employees']);
    }

    public function test_pending_checkout_is_prevented_per_house_but_other_houses_can_checkout(): void
    {
        $superAdmin = $this->superAdmin();
        $firstHouse = $this->house('HOUSE-CHK-4', 'First Checkout House');
        $secondHouse = $this->house('HOUSE-CHK-5', 'Second Checkout House');
        $firstAdmin = $this->member();
        $secondAdmin = $this->member();
        $this->attachHouseAdmin($superAdmin, $firstHouse, $firstAdmin);
        $this->attachHouseAdmin($superAdmin, $secondHouse, $secondAdmin);
        $plan = $this->createCheckoutPlan($superAdmin);

        $firstOrderNumber = $this->actingAs($firstAdmin)
            ->withSession(['active_house_id' => $firstHouse->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->json('order.order_number');

        $this->actingAs($firstAdmin)
            ->withSession(['active_house_id' => $firstHouse->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'yearly',
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'A pending checkout already exists for this House.');

        $secondOrderNumber = $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'yearly',
            ])
            ->assertCreated()
            ->assertJsonPath('order.house_id', (string) $secondHouse->getKey())
            ->json('order.order_number');

        $this->assertNotSame($firstOrderNumber, $secondOrderNumber);
        $this->assertDatabaseCount('subscription_orders', 2);
        $this->assertDatabaseHas('subscription_orders', [
            'order_number' => $firstOrderNumber,
            'house_id' => (string) $firstHouse->getKey(),
            'status' => 'pending_payment',
        ]);
        $this->assertDatabaseHas('subscription_orders', [
            'order_number' => $secondOrderNumber,
            'house_id' => (string) $secondHouse->getKey(),
            'status' => 'pending_payment',
        ]);
    }

    public function test_checkout_requires_authentication_house_context_permission_and_valid_plan(): void
    {
        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-CHK-6', 'Guarded Checkout House');
        $admin = $this->member();
        $plainMember = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $this->actingAs($superAdmin)->putJson("/api/admin/houses/{$house->getKey()}/members/{$plainMember->id}")->assertOk();

        $plan = $this->createCheckoutPlan($superAdmin);

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/plans', [
                'name' => 'Inactive Plan',
                'slug' => 'inactive-checkout-plan',
                'is_active' => false,
                'prices' => [
                    [
                        'billing_cycle' => 'monthly',
                        'price' => '500.00',
                        'discount' => '0.00',
                        'duration_days' => 30,
                    ],
                ],
            ])
            ->assertCreated();

        $inactivePlanId = DB::table('plans')->where('slug', 'inactive-checkout-plan')->value('id');

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/plans', [
                'name' => 'Unpriced Checkout Plan',
                'slug' => 'unpriced-checkout-plan',
                'is_active' => true,
            ])
            ->assertCreated();
        $unpricedPlanId = DB::table('plans')->where('slug', 'unpriced-checkout-plan')->value('id');

        $archivedPlanId = $inactivePlanId;

        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/preview', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertForbidden();

        $this->actingAs($superAdmin)
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/preview', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['plan_id', 'billing_cycle']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/preview', [
                'plan_id' => 99999,
                'billing_cycle' => 'monthly',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['plan_id']);

        foreach ([$inactivePlanId, $unpricedPlanId] as $invalidPlanId) {
            $this->actingAs($admin)
                ->withSession(['active_house_id' => $house->getKey()])
                ->postJson('/api/house/checkout/preview', [
                    'plan_id' => $invalidPlanId,
                    'billing_cycle' => 'monthly',
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['plan_id']);
        }

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/preview', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'quarterly',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['billing_cycle']);

        $this->actingAs($superAdmin)
            ->patchJson("/api/admin/plans/{$archivedPlanId}", ['is_active' => false])
            ->assertOk();
        $this->actingAs($superAdmin)
            ->deleteJson("/api/admin/plans/{$archivedPlanId}")
            ->assertNoContent();

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $archivedPlanId,
                'billing_cycle' => 'monthly',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['plan_id']);

        $this->assertDatabaseCount('subscription_orders', 0);
    }

    public function test_checkout_endpoints_require_authentication(): void
    {
        $this->postJson('/api/house/checkout/preview', [
            'plan_id' => 1,
            'billing_cycle' => 'monthly',
        ])->assertUnauthorized();
        $this->postJson('/api/house/checkout/confirm', [
            'plan_id' => 1,
            'billing_cycle' => 'monthly',
        ])->assertUnauthorized();
    }

    public function test_super_admin_can_manage_coupons_and_coupon_validation_rules_are_enforced(): void
    {
        $superAdmin = $this->superAdmin();
        $member = $this->member();

        $this->postJson('/api/admin/coupons', [
            'code' => 'SAVE10',
            'discount_type' => 'fixed',
            'discount_value' => '10',
        ])->assertUnauthorized();

        $this->actingAs($member)
            ->getJson('/api/admin/coupons')
            ->assertForbidden()
            ->assertJsonPath('message', 'Forbidden.');

        $coupon = $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => ' save20 ',
                'description' => 'Twenty off',
                'discount_type' => 'fixed',
                'discount_value' => '20',
                'min_purchase_amount' => '100',
            ])
            ->assertCreated()
            ->assertJsonPath('coupon.code', 'SAVE20')
            ->assertJsonPath('coupon.discount_type', 'fixed')
            ->assertJsonPath('coupon.discount_value', '20.00')
            ->assertJsonPath('coupon.max_discount_amount', null)
            ->assertJsonPath('coupon.min_purchase_amount', '100.00')
            ->assertJsonPath('coupon.is_active', true)
            ->json('coupon');

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'SAVE20',
                'discount_type' => 'fixed',
                'discount_value' => '10',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'BADPERCENT',
                'discount_type' => 'percentage',
                'discount_value' => '120',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['discount_value']);

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'BADDATES',
                'discount_type' => 'fixed',
                'discount_value' => '10',
                'valid_from' => now()->toDateString(),
                'valid_until' => now()->subDay()->toDateString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['valid_until']);

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'NEGATIVE',
                'discount_type' => 'fixed',
                'discount_value' => '-5',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['discount_value']);

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'bad code!',
                'discount_type' => 'fixed',
                'discount_value' => '10',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        $this->actingAs($superAdmin)
            ->patchJson("/api/admin/coupons/{$coupon['id']}", [
                'code' => 'SAVE20',
                'description' => 'Updated description',
                'discount_type' => 'fixed',
                'discount_value' => '25',
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('coupon.code', 'SAVE20')
            ->assertJsonPath('coupon.description', 'Updated description')
            ->assertJsonPath('coupon.discount_value', '25.00')
            ->assertJsonPath('coupon.is_active', false);

        $this->actingAs($superAdmin)
            ->getJson('/api/admin/coupons')
            ->assertOk()
            ->assertJsonCount(1, 'coupons')
            ->assertJsonPath('coupons.0.id', $coupon['id'])
            ->assertJsonPath('coupons.0.code', 'SAVE20')
            ->assertJsonPath('coupons.0.is_active', false);

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'OTHER',
                'discount_type' => 'fixed',
                'discount_value' => '10',
            ])
            ->assertCreated();

        $this->actingAs($superAdmin)
            ->patchJson("/api/admin/coupons/{$coupon['id']}", [
                'code' => 'OTHER',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        $this->assertDatabaseHas('activity_logs', [
            'event' => 'coupon.created',
            'auditable_type' => Coupon::class,
            'auditable_id' => $coupon['id'],
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'event' => 'coupon.updated',
            'auditable_type' => Coupon::class,
            'auditable_id' => $coupon['id'],
        ]);
    }

    public function test_updating_coupon_to_percentage_rejects_an_existing_value_above_100(): void
    {
        $superAdmin = $this->superAdmin();

        $coupon = $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'HIGHFIX',
                'discount_type' => 'fixed',
                'discount_value' => '150',
            ])
            ->assertCreated()
            ->json('coupon');

        $this->actingAs($superAdmin)
            ->patchJson("/api/admin/coupons/{$coupon['id']}", [
                'discount_type' => 'percentage',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['discount_value']);

        $this->assertDatabaseHas('coupons', [
            'id' => $coupon['id'],
            'discount_type' => 'fixed',
            'discount_value' => '150.00',
        ]);
    }

    public function test_confirm_revalidates_a_coupon_changed_after_preview(): void
    {
        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-CHK-7', 'Revalidation House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createCheckoutPlan($superAdmin);

        $coupon = $this->actingAs($superAdmin)
            ->postJson('/api/admin/coupons', [
                'code' => 'CHANGED',
                'discount_type' => 'fixed',
                'discount_value' => '100',
            ])
            ->assertCreated()
            ->json('coupon');

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/preview', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
                'coupon_code' => 'CHANGED',
            ])
            ->assertOk()
            ->assertJsonPath('checkout.coupon.code', 'CHANGED')
            ->assertJsonPath('checkout.total', '800.00');

        $this->actingAs($superAdmin)
            ->patchJson("/api/admin/coupons/{$coupon['id']}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('coupon.is_active', false);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
                'coupon_code' => 'CHANGED',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['coupon_code']);

        $this->assertDatabaseCount('subscription_orders', 0);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->assertJsonPath('order.coupon_code', null)
            ->assertJsonPath('order.total', '900.00');

        $this->assertDatabaseCount('subscription_orders', 1);
    }

    private function createCheckoutPlan(User $superAdmin): array
    {
        $featureId = $this->actingAs($superAdmin)
            ->postJson('/api/admin/features', [
                'name' => 'Employee Management',
                'slug' => 'employee-management',
                'sort_order' => 1,
            ])
            ->assertCreated()
            ->json('feature.id');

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
                        'discount' => '100.00',
                        'duration_days' => 30,
                    ],
                    [
                        'billing_cycle' => 'yearly',
                        'price' => '10000.00',
                        'discount' => '1000.00',
                        'duration_days' => 365,
                    ],
                ],
                'feature_ids' => [$featureId],
                'limits' => [
                    'max_employees' => 100,
                    'max_users' => 20,
                ],
            ])
            ->assertCreated()
            ->json('plan');
    }

    private function attachHouseAdmin(User $superAdmin, House $house, User $member): void
    {
        $permissionId = Permission::query()
            ->where('name', 'plans.view')
            ->where('guard_name', 'web')
            ->value('id');

        if ($permissionId === null) {
            $permissionId = $this->actingAs($superAdmin)
                ->postJson('/api/admin/permissions', ['name' => 'plans.view'])
                ->assertCreated()
                ->json('permission.id');
        }

        $roleId = $this->actingAs($superAdmin)
            ->postJson("/api/admin/houses/{$house->getKey()}/roles", [
                'name' => 'House Admin',
                'permission_ids' => [$permissionId],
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

    private function house(string $code, string $name): House
    {
        return House::create(['code' => $code, 'name' => $name]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['legacy_role' => 'super_admin']);
    }

    private function member(): User
    {
        return User::factory()->create(['legacy_role' => 'member']);
    }
}
