<?php

namespace Tests\Feature;

use App\Models\Feature;
use App\Models\House;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanPricingApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_public_pricing_api_returns_only_purchasable_plans_with_comparison_data(): void
    {
        $superAdmin = $this->superAdmin();
        $this->actingAs($superAdmin);

        $activeFeatureId = $this->postJson('/api/admin/features', [
            'name' => 'Reports',
            'slug' => 'reports',
            'sort_order' => 2,
        ])->assertCreated()->json('feature.id');
        $inactiveFeatureId = $this->postJson('/api/admin/features', [
            'name' => 'Live Location',
            'slug' => 'live-location',
            'sort_order' => 1,
        ])->assertCreated()->json('feature.id');
        Feature::query()->whereKey($inactiveFeatureId)->update(['is_active' => false]);

        $this->postJson('/api/admin/plans', [
            'name' => 'Inactive Plan',
            'slug' => 'inactive-plan',
            'display_order' => 0,
            'is_active' => false,
            'prices' => [
                [
                    'billing_cycle' => 'monthly',
                    'price' => '100.00',
                    'discount' => '0.00',
                    'duration_days' => 30,
                ],
            ],
        ])->assertCreated();

        $this->postJson('/api/admin/plans', [
            'name' => 'Unpriced Plan',
            'slug' => 'unpriced-plan',
            'display_order' => 1,
            'is_active' => true,
        ])->assertCreated();

        $this->postJson('/api/admin/plans', [
            'name' => 'Professional Plan',
            'slug' => 'professional-plan',
            'description' => 'For growing houses',
            'display_order' => 3,
            'is_popular' => true,
            'is_active' => true,
            'prices' => [
                [
                    'billing_cycle' => 'monthly',
                    'price' => '2000.00',
                    'discount' => '200.00',
                    'duration_days' => 30,
                ],
                [
                    'billing_cycle' => 'yearly',
                    'price' => '20000.00',
                    'discount' => '2000.00',
                    'duration_days' => 365,
                ],
            ],
            'feature_ids' => [$activeFeatureId, $inactiveFeatureId],
            'limits' => ['max_employees' => 200, 'max_users' => 50],
        ])->assertCreated();

        $this->postJson('/api/admin/plans', [
            'name' => 'Basic Plan',
            'slug' => 'basic-plan',
            'display_order' => 2,
            'is_active' => true,
            'prices' => [
                [
                    'billing_cycle' => 'quarterly',
                    'price' => '900.00',
                    'discount' => '0.00',
                    'duration_days' => 90,
                ],
            ],
        ])->assertCreated();

        $response = $this->getJson('/api/plans')
            ->assertOk()
            ->assertJsonCount(2, 'plans')
            ->assertJsonPath('plans.0.slug', 'basic-plan')
            ->assertJsonPath('plans.0.prices.0.billing_cycle', 'quarterly')
            ->assertJsonPath('plans.0.prices.0.final_price', '900.00')
            ->assertJsonPath('plans.1.slug', 'professional-plan')
            ->assertJsonPath('plans.1.is_popular', true)
            ->assertJsonPath('plans.1.prices.0.billing_cycle', 'monthly')
            ->assertJsonPath('plans.1.prices.0.final_price', '1800.00')
            ->assertJsonPath('plans.1.prices.1.billing_cycle', 'yearly')
            ->assertJsonPath('plans.1.prices.1.final_price', '18000.00')
            ->assertJsonCount(1, 'plans.1.features')
            ->assertJsonPath('plans.1.features.0.slug', 'reports')
            ->assertJsonPath('plans.1.limits.max_employees', 200)
            ->assertJsonPath('plans.1.limits.max_users', 50)
            ->assertJsonMissingPath('plans.0.is_active')
            ->assertJsonMissingPath('plans.0.prices.0.version');

        $this->assertSame(
            ['basic-plan', 'professional-plan'],
            array_column($response->json('plans'), 'slug'),
        );

        $this->getJson('/api/plans/professional-plan')
            ->assertOk()
            ->assertJsonPath('plan.slug', 'professional-plan')
            ->assertJsonPath('plan.features.0.slug', 'reports');

        $this->getJson('/api/plans/inactive-plan')->assertNotFound();
        $this->getJson('/api/plans/unpriced-plan')->assertNotFound();
    }

    public function test_house_member_with_plans_view_permission_can_view_active_plans_only(): void
    {
        $superAdmin = $this->superAdmin();
        $house = House::create(['code' => 'HOUSE-PLAN-1', 'name' => 'Plan House']);

        $this->actingAs($superAdmin);

        $this->postJson('/api/admin/plans', [
            'name' => 'Active House Plan',
            'slug' => 'active-house-plan',
            'is_active' => true,
            'prices' => [
                [
                    'billing_cycle' => 'monthly',
                    'price' => '1500.00',
                    'discount' => '0.00',
                    'duration_days' => 30,
                ],
            ],
        ])->assertCreated();

        $this->postJson('/api/admin/plans', [
            'name' => 'Inactive House Plan',
            'slug' => 'inactive-house-plan',
            'is_active' => false,
            'prices' => [
                [
                    'billing_cycle' => 'monthly',
                    'price' => '1500.00',
                    'discount' => '0.00',
                    'duration_days' => 30,
                ],
            ],
        ])->assertCreated();

        $permissionId = $this->postJson('/api/admin/permissions', [
            'name' => 'plans.view',
        ])->assertCreated()->json('permission.id');

        $roleId = $this->postJson("/api/admin/houses/{$house->getKey()}/roles", [
            'name' => 'House Admin',
            'permission_ids' => [$permissionId],
        ])->assertCreated()->json('role.id');

        $houseAdmin = $this->member();
        $plainMember = $this->member();

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$houseAdmin->id}")
            ->assertOk();
        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$houseAdmin->id}/access", [
            'role_ids' => [$roleId],
            'permission_ids' => [],
        ])->assertOk();

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$plainMember->id}")
            ->assertOk();

        $this->actingAs($houseAdmin)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/plans')
            ->assertOk()
            ->assertJsonCount(1, 'plans')
            ->assertJsonPath('plans.0.slug', 'active-house-plan');

        $this->actingAs($plainMember)
            ->withSession(['active_house_id' => $house->getKey()])
            ->getJson('/api/house/plans')
            ->assertForbidden();

        $this->actingAs($houseAdmin)
            ->getJson('/api/admin/plans')
            ->assertForbidden();
    }

    public function test_house_plans_endpoint_requires_authentication_and_active_house_context(): void
    {
        $this->getJson('/api/house/plans')->assertUnauthorized();

        $member = $this->member();
        $this->actingAs($member)
            ->getJson('/api/house/plans')
            ->assertForbidden();

        $superAdmin = $this->superAdmin();
        $this->actingAs($superAdmin)
            ->getJson('/api/house/plans')
            ->assertForbidden();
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
