<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithBilling;
use Tests\Support\FakeRecurringGatewayDriver;
use Tests\TestCase;

class PaymentGatewayManagementTest extends TestCase
{
    use InteractsWithBilling, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBilling();
        FakeRecurringGatewayDriver::reset();
        config([
            'billing.gateways.drivers' => config('billing.gateways.drivers') + [
                'fake_recurring' => FakeRecurringGatewayDriver::class,
            ],
        ]);
    }

    public function test_super_admin_manages_gateways_with_encrypted_credentials_and_masked_output(): void
    {
        $this->getJson('/api/admin/payment-gateways')->assertUnauthorized();

        $superAdmin = $this->superAdmin();
        $member = $this->member();

        $this->actingAs($member)
            ->getJson('/api/admin/payment-gateways')
            ->assertForbidden();
        $this->actingAs($member)
            ->postJson('/api/admin/payment-gateways', [
                'name' => 'SSLCommerz',
                'driver' => 'sslcommerz',
                'credentials' => ['store_id' => 'testbox', 'store_password' => 'testbox@ssl'],
                'is_active' => true,
            ])
            ->assertForbidden();

        $index = $this->actingAs($superAdmin)
            ->getJson('/api/admin/payment-gateways')
            ->assertOk()
            ->assertJsonFragment(['driver' => 'sslcommerz', 'name' => 'SSLCommerz']);

        $this->assertNotEmpty($index->json('supported_drivers'));

        $created = $this->actingAs($superAdmin)
            ->postJson('/api/admin/payment-gateways', [
                'name' => 'SSLCommerz',
                'driver' => 'sslcommerz',
                'merchant_id' => 'MERCHANT-001',
                'credentials' => [
                    'store_id' => 'testbox',
                    'store_password' => 'testbox@ssl',
                    'unexpected_key' => 'should-be-dropped',
                ],
                'mode' => 'sandbox',
                'is_active' => true,
                'sort_order' => 2,
            ])
            ->assertCreated()
            ->assertJsonPath('payment_gateway.name', 'SSLCommerz')
            ->assertJsonPath('payment_gateway.slug', 'sslcommerz')
            ->assertJsonPath('payment_gateway.driver', 'sslcommerz')
            ->assertJsonPath('payment_gateway.mode', 'sandbox')
            ->assertJsonPath('payment_gateway.is_active', true)
            ->assertJsonPath('payment_gateway.supports_recurring', false)
            ->assertJsonPath('payment_gateway.credentials_configured.store_id', true)
            ->assertJsonPath('payment_gateway.credentials_configured.store_password', true)
            ->assertJsonMissingPath('payment_gateway.credentials');

        $gatewayId = $created->json('payment_gateway.id');
        $body = $created->getContent();

        $this->assertStringNotContainsString('testbox@ssl', $body);
        $this->assertStringNotContainsString('unexpected_key', $body);

        $rawCredentials = (string) DB::table('payment_gateways')->where('id', $gatewayId)->value('credentials');
        $this->assertStringNotContainsString('testbox@ssl', $rawCredentials);
        $this->assertStringNotContainsString('testbox', $rawCredentials);

        $model = PaymentGateway::query()->findOrFail($gatewayId);
        $this->assertSame('testbox@ssl', $model->credential('store_password'));
        $this->assertArrayNotHasKey('unexpected_key', $model->credentialsArray());

        $audit = ActivityLog::query()
            ->where('event', 'payment_gateway.created')
            ->firstOrFail();
        $this->assertStringNotContainsString('testbox@ssl', (string) json_encode($audit->new_values));

        $this->actingAs($superAdmin)
            ->getJson("/api/admin/payment-gateways/{$gatewayId}")
            ->assertOk()
            ->assertJsonPath('payment_gateway.id', $gatewayId);

        $this->actingAs($superAdmin)
            ->patchJson("/api/admin/payment-gateways/{$gatewayId}", [
                'name' => 'SSLCommerz Live',
                'merchant_id' => 'MERCHANT-002',
                'mode' => 'production',
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('payment_gateway.name', 'SSLCommerz Live')
            ->assertJsonPath('payment_gateway.mode', 'production')
            ->assertJsonPath('payment_gateway.merchant_id', 'MERCHANT-002')
            ->assertJsonPath('payment_gateway.is_active', false)
            ->assertJsonPath('payment_gateway.credentials_configured.store_password', true);

        $this->actingAs($superAdmin)
            ->patchJson("/api/admin/payment-gateways/{$gatewayId}", [
                'credentials' => ['store_password' => 'updated-secret'],
            ])
            ->assertOk()
            ->assertJsonPath('payment_gateway.credentials_configured.store_id', true);

        $model->refresh();
        $this->assertSame('testbox', $model->credential('store_id'));
        $this->assertSame('updated-secret', $model->credential('store_password'));

        $this->actingAs($superAdmin)
            ->patchJson("/api/admin/payment-gateways/{$gatewayId}", ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('payment_gateway.is_active', true);

        $this->assertDatabaseHas('activity_logs', ['event' => 'payment_gateway.updated']);
    }

    public function test_gateway_validation_rejects_unsupported_driver_and_incomplete_activation(): void
    {
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/payment-gateways', [
                'name' => 'Unknown Pay',
                'driver' => 'not-a-driver',
                'credentials' => [],
                'is_active' => false,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('driver');

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/payment-gateways', [
                'name' => 'SSLCommerz',
                'driver' => 'sslcommerz',
                'credentials' => ['store_id' => 'testbox'],
                'is_active' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('credentials');

        $inactive = $this->actingAs($superAdmin)
            ->postJson('/api/admin/payment-gateways', [
                'name' => 'SSLCommerz Inactive',
                'driver' => 'sslcommerz',
                'credentials' => ['store_id' => 'testbox'],
                'mode' => 'sandbox',
                'is_active' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('payment_gateway.is_active', false)
            ->assertJsonPath('payment_gateway.credentials_configured.store_id', true)
            ->assertJsonPath('payment_gateway.credentials_configured.store_password', false);

        $gatewayId = $inactive->json('payment_gateway.id');

        $this->actingAs($superAdmin)
            ->patchJson("/api/admin/payment-gateways/{$gatewayId}", ['is_active' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('credentials');

        $this->actingAs($superAdmin)
            ->patchJson("/api/admin/payment-gateways/{$gatewayId}", [
                'is_active' => true,
                'credentials' => ['store_password' => 'testbox@ssl'],
            ])
            ->assertOk()
            ->assertJsonPath('payment_gateway.is_active', true);

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/payment-gateways', [
                'name' => 'Fake Recurring',
                'driver' => 'fake_recurring',
                'credentials' => ['api_key' => 'fake-secret'],
                'is_active' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('payment_gateway.supports_recurring', true);
    }

    public function test_house_sees_only_active_gateways_with_required_permission(): void
    {
        $this->getJson('/api/house/payment-gateways')->assertUnauthorized();

        $superAdmin = $this->superAdmin();
        $house = $this->house('HOUSE-GW-1', 'Gateway House');
        $admin = $this->member();
        $this->attachHouseAdmin($superAdmin, $house, $admin);
        $plainMember = $this->member();
        $this->attachMember($superAdmin, $house, $plainMember);

        $active = $this->createGateway($superAdmin, ['name' => 'SSLCommerz', 'is_active' => true]);
        $this->createGateway($superAdmin, ['name' => 'Inactive Pay', 'is_active' => false]);

        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/payment-gateways')
            ->assertForbidden();

        $response = $this->actingAs($admin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/payment-gateways')
            ->assertOk();

        $ids = collect($response->json('payment_gateways'))->pluck('id')->all();

        $this->assertSame([$active['id']], $ids);
        $this->assertStringNotContainsString('testbox@ssl', $response->getContent());
        $this->assertStringNotContainsString('credentials', $response->getContent());
    }
}
