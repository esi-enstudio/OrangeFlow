<?php

namespace Tests\Feature;

use App\Enums\SubscriptionOrderStatus;
use App\Exceptions\InvalidOrderStatusTransitionException;
use App\Models\House;
use App\Models\SubscriptionOrder;
use App\Models\User;
use App\Services\SubscriptionOrderService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SubscriptionOrderManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_house_admin_can_list_view_and_cancel_orders_and_history_is_preserved(): void
    {
        $this->travelTo(Carbon::parse('2027-01-15 10:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-ORD-1', 'Order House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin);

        $confirmResponse = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->assertJsonPath('order.status', 'pending_payment')
            ->assertJsonPath('order.status_label', 'Payment awaiting')
            ->assertJsonPath('order.house_id', (string) $house->getKey())
            ->assertJsonPath('order.order_date', now()->toIso8601String());

        $orderId = (int) $confirmResponse->json('order.id');
        $orderNumber = (string) $confirmResponse->json('order.order_number');
        $expiresAt = (string) $confirmResponse->json('order.expires_at');

        $this->assertTrue(
            Carbon::parse($expiresAt)->equalTo(now()->addHours(24)),
            'The order expiry must be set from the configured expiry window.',
        );

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/orders')
            ->assertOk()
            ->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.id', $orderId)
            ->assertJsonPath('orders.0.order_number', $orderNumber)
            ->assertJsonPath('orders.0.status', 'pending_payment')
            ->assertJsonPath('orders.0.expires_at', $expiresAt)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson("/api/house/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('order.id', $orderId)
            ->assertJsonPath('order.status', 'pending_payment')
            ->assertJsonPath('order.plan.name', 'Professional Plan')
            ->assertJsonPath('order.plan.features.0.slug', 'employee-management')
            ->assertJsonPath('order.plan.limits.max_employees', 100)
            ->assertJsonPath('order.pricing_snapshot.plan_price', '1000.00')
            ->assertJsonPath('order.pricing_snapshot.total', '1000.00')
            ->assertJsonPath('order.expires_at', $expiresAt);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/orders/{$orderId}/cancel")
            ->assertOk()
            ->assertJsonPath('order.id', $orderId)
            ->assertJsonPath('order.status', 'cancelled')
            ->assertJsonPath('order.status_label', 'Cancelled')
            ->assertJsonPath('order.total', '1000.00');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'event' => 'subscription_order.cancelled',
            'auditable_type' => SubscriptionOrder::class,
            'auditable_id' => $orderId,
        ]);

        $secondConfirm = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->assertJsonPath('order.status', 'pending_payment');

        $secondOrderId = (int) $secondConfirm->json('order.id');
        $this->assertNotSame($orderNumber, $secondConfirm->json('order.order_number'));

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/orders')
            ->assertOk()
            ->assertJsonCount(2, 'orders')
            ->assertJsonPath('orders.0.id', $secondOrderId)
            ->assertJsonPath('orders.1.id', $orderId)
            ->assertJsonPath('orders.1.status', 'cancelled')
            ->assertJsonPath('meta.total', 2);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/orders?status=cancelled')
            ->assertOk()
            ->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.id', $orderId);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/orders/{$orderId}/cancel")
            ->assertStatus(409);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/orders?status=not-a-status')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/orders?per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['per_page']);

        $this->assertDatabaseCount('subscription_orders', 2);
    }

    public function test_cross_house_access_is_blocked_and_permissions_are_enforced(): void
    {
        $this->getJson('/api/house/orders')->assertUnauthorized();
        $this->getJson('/api/house/orders/1')->assertUnauthorized();
        $this->postJson('/api/house/orders/1/cancel')->assertUnauthorized();

        $superAdmin = $this->superAdmin();
        $firstHouse = $this->house('HOUSE-ORD-2', 'First Order House');
        $secondHouse = $this->house('HOUSE-ORD-3', 'Second Order House');
        $firstAdmin = $this->member();
        $secondAdmin = $this->member();
        $plainMember = $this->member();
        $this->attachHouseAdmin($superAdmin, $firstHouse, $firstAdmin);
        $this->attachHouseAdmin($superAdmin, $secondHouse, $secondAdmin);
        $this->actingAs($superAdmin)
            ->putJson("/api/admin/houses/{$firstHouse->getKey()}/members/{$plainMember->id}")
            ->assertOk();
        $plan = $this->createOrderPlan($superAdmin);

        $orderId = (int) $this->actingAs($firstAdmin)
            ->withSession(['active_house_id' => $firstHouse->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->json('order.id');

        $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->getJson('/api/house/orders')
            ->assertOk()
            ->assertJsonCount(0, 'orders');

        $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->getJson("/api/house/orders/{$orderId}")
            ->assertNotFound();

        $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->postJson("/api/house/orders/{$orderId}/cancel")
            ->assertNotFound();

        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $firstHouse->getKey()])
            ->getJson('/api/house/orders')
            ->assertForbidden();

        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $firstHouse->getKey()])
            ->getJson("/api/house/orders/{$orderId}")
            ->assertForbidden();

        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $firstHouse->getKey()])
            ->postJson("/api/house/orders/{$orderId}/cancel")
            ->assertForbidden();

        $this->actingAs($superAdmin)
            ->withSession(['active_house_id' => $firstHouse->getKey()])
            ->getJson('/api/house/orders')
            ->assertForbidden();

        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderId,
            'house_id' => (string) $firstHouse->getKey(),
            'status' => 'pending_payment',
        ]);
    }

    public function test_overdue_orders_expire_and_no_longer_block_new_checkout(): void
    {
        $this->travelTo(Carbon::parse('2027-02-01 09:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-ORD-4', 'Expiring Order House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin);

        $orderId = (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->json('order.id');

        $this->travelTo(Carbon::parse('2027-02-02 09:00:01'));

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson("/api/house/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('order.status', 'expired')
            ->assertJsonPath('order.status_label', 'Expired');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => null,
            'event' => 'subscription_order.expired',
            'auditable_type' => SubscriptionOrder::class,
            'auditable_id' => $orderId,
        ]);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson("/api/house/orders/{$orderId}/cancel")
            ->assertStatus(409);

        $newOrderId = (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->assertJsonPath('order.status', 'pending_payment')
            ->json('order.id');

        $this->assertNotSame($orderId, $newOrderId);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderId,
            'status' => 'expired',
        ]);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $newOrderId,
            'status' => 'pending_payment',
        ]);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/orders?status=expired')
            ->assertOk()
            ->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.id', $orderId);
    }

    public function test_expire_command_expires_only_overdue_orders_across_houses(): void
    {
        $this->travelTo(Carbon::parse('2027-03-01 08:00:00'));

        $superAdmin = $this->superAdmin();
        $firstHouse = $this->house('HOUSE-ORD-5', 'First Command House');
        $secondHouse = $this->house('HOUSE-ORD-6', 'Second Command House');
        $thirdHouse = $this->house('HOUSE-ORD-7', 'Third Command House');
        $firstAdmin = $this->member();
        $secondAdmin = $this->member();
        $thirdAdmin = $this->member();
        $this->attachHouseAdmin($superAdmin, $firstHouse, $firstAdmin);
        $this->attachHouseAdmin($superAdmin, $secondHouse, $secondAdmin);
        $this->attachHouseAdmin($superAdmin, $thirdHouse, $thirdAdmin);
        $plan = $this->createOrderPlan($superAdmin);

        $firstOrderId = (int) $this->actingAs($firstAdmin)
            ->withSession(['active_house_id' => $firstHouse->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->json('order.id');

        $secondOrderId = (int) $this->actingAs($secondAdmin)
            ->withSession(['active_house_id' => $secondHouse->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->json('order.id');

        $this->travelTo(Carbon::parse('2027-03-02 09:00:00'));

        $thirdOrderId = (int) $this->actingAs($thirdAdmin)
            ->withSession(['active_house_id' => $thirdHouse->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->json('order.id');

        $this->artisan('orders:expire')
            ->expectsOutput('Expired 2 subscription order(s).')
            ->assertSuccessful();

        $this->assertDatabaseHas('subscription_orders', [
            'id' => $firstOrderId,
            'status' => 'expired',
        ]);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $secondOrderId,
            'status' => 'expired',
        ]);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $thirdOrderId,
            'status' => 'pending_payment',
        ]);

        $this->assertSame(
            2,
            DB::table('activity_logs')
                ->where('event', 'subscription_order.expired')
                ->where('auditable_type', SubscriptionOrder::class)
                ->count(),
        );
    }

    public function test_status_transitions_sync_and_paid_orders_are_immutable(): void
    {
        $this->travelTo(Carbon::parse('2027-04-01 12:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-ORD-8', 'Lifecycle House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin);
        $orders = app(SubscriptionOrderService::class);

        $orderId = (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->json('order.id');

        $this->withHouseContext($house, function () use ($orderId): void {
            $order = SubscriptionOrder::query()->findOrFail($orderId);

            $order->total_amount = '1.00';

            try {
                $order->save();
                $this->fail('Financial fields should be immutable.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('immutable', $exception->getMessage());
            }

            $order->refresh();
            $this->assertSame('1000.00', $order->total_amount);
            $originalCreatedAt = $order->created_at?->toIso8601String();

            $order->created_at = $order->created_at?->copy()->subDay();

            try {
                $order->save();
                $this->fail('The order date should be immutable.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('immutable', $exception->getMessage());
            }

            $order->refresh();
            $this->assertSame($originalCreatedAt, $order->created_at?->toIso8601String());

            $order->status = SubscriptionOrderStatus::Paid;

            try {
                $order->save();
                $this->fail('Invalid status transitions should be rejected by the model guard.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cannot transition', $exception->getMessage());
            }

            $order->refresh();
            $this->assertSame(SubscriptionOrderStatus::PendingPayment, $order->status);

            try {
                $order->delete();
                $this->fail('Orders should never be deletable.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cannot be deleted', $exception->getMessage());
            }
        });

        $paymentSubmitted = $this->withHouseContext($house, function () use ($orders, $orderId, $admin): SubscriptionOrder {
            return $orders->markPaymentSubmitted(
                SubscriptionOrder::query()->findOrFail($orderId),
                $admin,
            );
        });
        $this->assertSame(SubscriptionOrderStatus::PaymentSubmitted, $paymentSubmitted->status);

        $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'A pending checkout already exists for this House.');

        $paid = $this->withHouseContext($house, function () use ($orders, $orderId, $admin): SubscriptionOrder {
            return $orders->markPaid(
                SubscriptionOrder::query()->findOrFail($orderId),
                $admin,
            );
        });
        $this->assertSame(SubscriptionOrderStatus::Paid, $paid->status);

        $this->withHouseContext($house, function () use ($orderId): void {
            $order = SubscriptionOrder::query()->findOrFail($orderId);
            $order->status = SubscriptionOrderStatus::Cancelled;

            try {
                $order->save();
                $this->fail('Paid orders should not be modifiable.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cannot be modified', $exception->getMessage());
            }
        });

        try {
            $this->withHouseContext($house, function () use ($orders, $orderId): void {
                $orders->markPaymentSubmitted(
                    SubscriptionOrder::query()->findOrFail($orderId),
                );
            });
            $this->fail('Paid orders should reject further status transitions.');
        } catch (InvalidOrderStatusTransitionException $exception) {
            $this->assertStringContainsString('paid', $exception->getMessage());
        }

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'event' => 'subscription_order.payment_submitted',
            'auditable_type' => SubscriptionOrder::class,
            'auditable_id' => $orderId,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'event' => 'subscription_order.paid',
            'auditable_type' => SubscriptionOrder::class,
            'auditable_id' => $orderId,
        ]);
        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderId,
            'status' => 'paid',
        ]);

        $newOrderId = (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->assertJsonPath('order.status', 'pending_payment')
            ->json('order.id');

        $this->assertNotSame($orderId, $newOrderId);
    }

    public function test_expired_and_overdue_orders_reject_payment_submission(): void
    {
        $this->travelTo(Carbon::parse('2027-05-01 09:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-ORD-9', 'Expired Payment House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin);
        $orders = app(SubscriptionOrderService::class);

        $orderId = (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->json('order.id');

        $this->travelTo(Carbon::parse('2027-05-02 09:00:01'));

        try {
            $this->withHouseContext($house, function () use ($orders, $orderId, $admin): void {
                $orders->markPaymentSubmitted(
                    SubscriptionOrder::query()->findOrFail($orderId),
                    $admin,
                );
            });
            $this->fail('Expired orders should not accept payment submission.');
        } catch (InvalidOrderStatusTransitionException $exception) {
            $this->assertSame('Expired orders cannot accept payment.', $exception->getMessage());
        }

        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderId,
            'status' => 'expired',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => null,
            'event' => 'subscription_order.expired',
            'auditable_type' => SubscriptionOrder::class,
            'auditable_id' => $orderId,
        ]);

        $secondOrderId = (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->json('order.id');

        $this->travelTo(Carbon::parse('2027-05-03 09:00:01'));

        $this->withHouseContext($house, function () use ($orders, $secondOrderId): void {
            $orders->expireOverdueOrders(tenant());

            $this->assertDatabaseHas('subscription_orders', [
                'id' => $secondOrderId,
                'status' => 'expired',
            ]);
        });
    }

    public function test_overdue_order_transition_to_cancelled_expires_and_reports_cancellation_error(): void
    {
        $this->travelTo(Carbon::parse('2027-06-01 09:00:00'));

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-ORD-10', 'Overdue Cancel House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin);
        $orders = app(SubscriptionOrderService::class);

        $orderId = (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->json('order.id');

        $this->travelTo(Carbon::parse('2027-06-02 09:00:01'));

        try {
            $this->withHouseContext($house, function () use ($orders, $orderId, $admin): void {
                $orders->transition(
                    SubscriptionOrder::query()->findOrFail($orderId),
                    SubscriptionOrderStatus::Cancelled,
                    $admin,
                );
            });
            $this->fail('Overdue orders should not be cancellable.');
        } catch (InvalidOrderStatusTransitionException $exception) {
            $this->assertSame('Expired orders cannot be cancelled.', $exception->getMessage());
        }

        $this->assertDatabaseHas('subscription_orders', [
            'id' => $orderId,
            'status' => 'expired',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => null,
            'event' => 'subscription_order.expired',
            'auditable_type' => SubscriptionOrder::class,
            'auditable_id' => $orderId,
        ]);
        $this->assertDatabaseMissing('activity_logs', [
            'event' => 'subscription_order.cancelled',
            'auditable_type' => SubscriptionOrder::class,
            'auditable_id' => $orderId,
        ]);
    }

    public function test_order_detail_serializes_empty_plan_limits_as_json_objects(): void
    {
        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-ORD-11', 'Empty Limits House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plan = $this->createOrderPlan($superAdmin, []);

        $orderId = (int) $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->postJson('/api/house/checkout/confirm', [
                'plan_id' => $plan['id'],
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->json('order.id');

        $response = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson("/api/house/orders/{$orderId}")
            ->assertOk();

        $payload = json_decode((string) $response->getContent(), false);

        $this->assertInstanceOf(\stdClass::class, $payload->order->plan->limits);
        $this->assertSame('{}', json_encode($payload->order->plan->limits));
        $this->assertInstanceOf(\stdClass::class, $payload->order->plan_snapshot->limits);
        $this->assertSame('{}', json_encode($payload->order->plan_snapshot->limits));
    }

    /**
     * @param  array<string, int|null>  $limits
     * @return array<string, mixed>
     */
    private function createOrderPlan(
        User $superAdmin,
        array $limits = [
            'max_employees' => 100,
            'max_users' => 20,
        ],
    ): array {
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
                        'discount' => '0.00',
                        'duration_days' => 30,
                    ],
                ],
                'feature_ids' => [$featureId],
                'limits' => $limits,
            ])
            ->assertCreated()
            ->json('plan');
    }

    private function attachHouseAdmin(User $superAdmin, House $house, User $member): void
    {
        $permissionIds = [];

        foreach (['plans.view', 'orders.view', 'orders.cancel'] as $permissionName) {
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

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function withHouseContext(House $house, Closure $callback): mixed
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
