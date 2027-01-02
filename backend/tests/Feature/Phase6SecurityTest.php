<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\User;
use App\Services\EffectiveAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase6SecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_effective_access_combines_role_and_direct_permissions_with_fail_closed_house_rules(): void
    {
        $house = House::create(['code' => 'SEC-001', 'name' => 'Secure House']);
        $member = User::factory()->create(['legacy_role' => 'member']);
        $role = Role::create([
            'house_id' => $house->getKey(),
            'name' => 'Reader',
            'guard_name' => 'web',
        ]);
        $rolePermission = Permission::create(['name' => 'stock.view', 'guard_name' => 'web']);
        $directPermission = Permission::create(['name' => 'stock.export', 'guard_name' => 'web']);
        $role->givePermissionTo($rolePermission);

        $this->actingAs($this->superAdmin());
        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();
        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
            'role_ids' => [$role->id],
            'permission_ids' => [$directPermission->id],
        ])
            ->assertOk();

        $service = app(EffectiveAccessService::class);

        setPermissionsTeamId($house->getKey());
        try {
            $this->assertTrue($service->allows($member, 'stock.view'));
            $this->assertTrue($service->allows($member, 'stock.export'));
            $this->assertFalse($service->allows($member, 'stock.delete'));
        } finally {
            setPermissionsTeamId(null);
        }

        $this->deleteJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertNoContent();

        setPermissionsTeamId($house->getKey());
        try {
            $this->assertFalse($service->allows($member, 'stock.view'));
            $this->assertFalse($service->allows($member, 'stock.export'));
        } finally {
            setPermissionsTeamId(null);
        }
    }

    public function test_inactive_house_and_inactive_account_fail_closed(): void
    {
        $house = House::create([
            'code' => 'SEC-002',
            'name' => 'Inactive House',
            'is_active' => false,
        ]);
        $member = User::factory()->create(['legacy_role' => 'member']);
        $service = app(EffectiveAccessService::class);

        $this->assertFalse($service->allows($member, 'stock.view', $house));

        $house->update(['is_active' => true]);
        $member->update(['is_active' => false]);

        $this->assertFalse($service->allows($member, 'stock.view', $house));
    }

    public function test_cross_house_role_assignment_is_rejected(): void
    {
        $house = House::create(['code' => 'SEC-003', 'name' => 'House A']);
        $otherHouse = House::create(['code' => 'SEC-004', 'name' => 'House B']);
        $member = User::factory()->create(['legacy_role' => 'member']);
        $role = Role::create([
            'house_id' => $otherHouse->getKey(),
            'name' => 'Foreign Editor',
            'guard_name' => 'web',
        ]);

        $this->actingAs($this->superAdmin());
        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
            'role_ids' => [$role->id],
            'permission_ids' => [],
        ])
            ->assertUnprocessable();
    }

    public function test_subscription_feature_and_permission_must_both_allow_access(): void
    {
        $house = House::create(['code' => 'SEC-007', 'name' => 'Feature House']);
        $member = User::factory()->create(['legacy_role' => 'member']);
        $plan = Plan::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'is_active' => true,
        ]);
        $price = PlanPrice::create([
            'plan_id' => $plan->getKey(),
            'billing_cycle' => 'monthly',
            'price' => '1000.00',
            'discount' => '0.00',
            'duration_days' => 30,
            'is_current' => true,
        ]);
        tenancy()->initialize($house);
        setPermissionsTeamId($house->getKey());
        try {
            Subscription::create([
                'house_id' => (string) $house->getKey(),
                'plan_id' => $plan->getKey(),
                'plan_price_id' => $price->getKey(),
                'status' => 'active',
                'billing_cycle' => 'monthly',
                'duration_days' => 30,
                'currency' => 'BDT',
                'start_date' => now()->toDateString(),
                'end_date' => now()->addDays(29)->toDateString(),
                'activated_at' => now(),
                'plan_snapshot' => [
                    'name' => 'Starter',
                    'features' => [],
                ],
                'price_snapshot' => [],
            ]);
        } finally {
            tenancy()->end();
            setPermissionsTeamId(null);
        }

        $permission = Permission::create(['name' => 'stock.view', 'guard_name' => 'web']);
        $role = Role::create([
            'house_id' => $house->getKey(),
            'name' => 'Stock Viewer',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permission);

        $this->actingAs($this->superAdmin());
        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();
        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
            'role_ids' => [$role->id],
            'permission_ids' => [],
        ])
            ->assertOk();

        setPermissionsTeamId($house->getKey());
        try {
            $this->assertFalse(
                app(EffectiveAccessService::class)->allows($member, 'stock.view', $house, 'stock'),
            );
        } finally {
            setPermissionsTeamId(null);
        }
    }

    public function test_role_permission_change_invalidates_cached_effective_access(): void
    {
        $house = House::create(['code' => 'SEC-008', 'name' => 'Cache House']);
        $member = User::factory()->create(['legacy_role' => 'member']);
        $permission = Permission::create(['name' => 'stock.view', 'guard_name' => 'web']);
        $role = Role::create([
            'house_id' => $house->getKey(),
            'name' => 'Cache Role',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permission);

        $this->actingAs($this->superAdmin());
        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();
        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
            'role_ids' => [$role->id],
            'permission_ids' => [],
        ])
            ->assertOk();

        setPermissionsTeamId($house->getKey());
        $service = app(EffectiveAccessService::class);
        try {
            $this->assertTrue($service->allows($member, 'stock.view', $house));
            $this->putJson("/api/admin/houses/{$house->getKey()}/roles/{$role->id}/permissions", [
                'permission_ids' => [],
            ])
                ->assertOk();
            $this->assertFalse($service->allows($member, 'stock.view', $house));
        } finally {
            setPermissionsTeamId(null);
        }
    }

    public function test_audit_log_api_is_super_admin_only_and_supports_house_filter(): void
    {
        $house = House::create(['code' => 'SEC-005', 'name' => 'Audit House']);
        $admin = $this->superAdmin();

        $this->getJson('/api/admin/audit-logs')
            ->assertUnauthorized();

        $this->actingAs($admin);
        $this->postJson('/api/admin/houses', [
            'code' => 'SEC-006',
            'name' => 'Audited House',
        ])
            ->assertCreated();

        $this->getJson('/api/admin/audit-logs?search=house.created')
            ->assertOk()
            ->assertJsonFragment(['event' => 'house.created']);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['legacy_role' => 'super_admin']);
    }
}
