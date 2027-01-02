<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PermissionManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_permission_catalog_supports_metadata_search_module_filter_and_status(): void
    {
        $this->actingAs($this->superAdmin());

        $permissionId = $this->postJson('/api/admin/permissions', [
            'name' => 'stock.create',
            'display_name' => 'Create Stock',
            'module' => 'Stock',
            'description' => 'Create a stock entry',
            'is_active' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('permission.name', 'stock.create')
            ->assertJsonPath('permission.display_name', 'Create Stock')
            ->assertJsonPath('permission.module', 'Stock')
            ->assertJsonPath('permission.is_active', true)
            ->json('permission.id');

        $this->postJson('/api/admin/permissions', [
            'name' => 'reports.view',
            'display_name' => 'View Reports',
            'module' => 'Reports',
            'description' => null,
            'is_active' => false,
        ])
            ->assertCreated();

        $this->getJson('/api/admin/permissions?search=stock&module=Stock&status=active')
            ->assertOk()
            ->assertJsonCount(1, 'permissions')
            ->assertJsonPath('permissions.0.id', $permissionId)
            ->assertJsonPath('filters.modules', ['Reports', 'Stock']);

        $this->getJson("/api/admin/permissions/{$permissionId}")
            ->assertOk()
            ->assertJsonPath('permission.name', 'stock.create')
            ->assertJsonPath('permission.role_usage_count', 0)
            ->assertJsonPath('permission.direct_user_usage_count', 0);
    }

    public function test_permission_key_is_immutable_and_duplicate_keys_are_rejected(): void
    {
        $this->actingAs($this->superAdmin());
        $permissionId = $this->postJson('/api/admin/permissions', [
            'name' => 'stock.view',
            'display_name' => 'View Stock',
            'module' => 'Stock',
        ])
            ->assertCreated()
            ->json('permission.id');

        $this->patchJson("/api/admin/permissions/{$permissionId}", [
            'display_name' => 'View Inventory',
            'module' => 'Inventory',
            'description' => 'View inventory records',
            'is_active' => false,
        ])
            ->assertOk()
            ->assertJsonPath('permission.name', 'stock.view')
            ->assertJsonPath('permission.display_name', 'View Inventory')
            ->assertJsonPath('permission.module', 'Inventory')
            ->assertJsonPath('permission.is_active', false);

        $this->postJson('/api/admin/permissions', [
            'name' => 'stock.view',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        $this->patchJson("/api/admin/permissions/{$permissionId}", [
            'name' => 'inventory.view',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    }

    public function test_permission_delete_is_blocked_by_role_or_direct_member_usage(): void
    {
        $house = House::create(['code' => 'PERM-001', 'name' => 'Permission House']);
        $member = User::factory()->create(['legacy_role' => 'member']);
        $this->actingAs($this->superAdmin());

        $permissionId = $this->postJson('/api/admin/permissions', [
            'name' => 'stock.delete',
            'display_name' => 'Delete Stock',
            'module' => 'Stock',
        ])
            ->assertCreated()
            ->json('permission.id');

        $role = Role::create([
            'house_id' => $house->getKey(),
            'name' => 'Stock Operator',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo(Permission::findOrFail($permissionId));

        $this->deleteJson("/api/admin/permissions/{$permissionId}")
            ->assertUnprocessable()
            ->assertJsonPath('usage.role_count', 1);

        $role->syncPermissions([]);
        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();
        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
            'role_ids' => [
                Role::query()->where('house_id', $house->getKey())->where('name', 'member')->value('id'),
            ],
            'permission_ids' => [$permissionId],
        ])
            ->assertOk();

        $this->deleteJson("/api/admin/permissions/{$permissionId}")
            ->assertUnprocessable()
            ->assertJsonPath('usage.direct_user_count', 1);

        $this->assertDatabaseHas('permissions', ['id' => $permissionId, 'name' => 'stock.delete']);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['legacy_role' => 'super_admin']);
    }
}
