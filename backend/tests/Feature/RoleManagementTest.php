<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RoleManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_super_admin_can_list_search_filter_and_show_house_roles(): void
    {
        $house = House::create(['code' => 'ROLE-001', 'name' => 'Role House']);
        $otherHouse = House::create(['code' => 'ROLE-002', 'name' => 'Other House']);

        $this->actingAs($this->superAdmin());
        $roleId = $this->postJson('/api/admin/roles', [
            'house_id' => $house->getKey(),
            'name' => 'RSO',
            'description' => 'Regional sales operator',
            'permission_ids' => [],
        ])
            ->assertCreated()
            ->assertJsonPath('role.name', 'RSO')
            ->assertJsonPath('role.description', 'Regional sales operator')
            ->json('role.id');

        $this->postJson('/api/admin/roles', [
            'house_id' => $otherHouse->getKey(),
            'name' => 'RSO',
            'description' => 'Other house role',
            'permission_ids' => [],
        ])
            ->assertCreated();

        $this->getJson('/api/admin/roles?search=RSO&house_id='.$house->getKey())
            ->assertOk()
            ->assertJsonCount(1, 'roles')
            ->assertJsonPath('roles.0.id', $roleId)
            ->assertJsonPath('roles.0.house.id', $house->getKey())
            ->assertJsonPath('roles.0.assigned_member_count', 0);

        $this->getJson("/api/admin/roles/{$roleId}")
            ->assertOk()
            ->assertJsonPath('role.name', 'RSO')
            ->assertJsonPath('role.description', 'Regional sales operator')
            ->assertJsonPath('role.assigned_members', []);
    }

    public function test_role_names_are_unique_per_house_but_can_repeat_across_houses(): void
    {
        $house = House::create(['code' => 'ROLE-003', 'name' => 'First Role House']);
        $otherHouse = House::create(['code' => 'ROLE-004', 'name' => 'Second Role House']);
        $this->actingAs($this->superAdmin());

        $this->postJson('/api/admin/roles', [
            'house_id' => $house->getKey(),
            'name' => 'Manager',
            'permission_ids' => [],
        ])
            ->assertCreated();

        $this->postJson('/api/admin/roles', [
            'house_id' => $house->getKey(),
            'name' => 'Manager',
            'permission_ids' => [],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        $this->postJson('/api/admin/roles', [
            'house_id' => $otherHouse->getKey(),
            'name' => 'Manager',
            'permission_ids' => [],
        ])
            ->assertCreated();
    }

    public function test_role_permission_changes_and_audit_are_reported(): void
    {
        $house = House::create(['code' => 'ROLE-005', 'name' => 'Audit Role House']);
        $permission = Permission::create(['name' => 'stock.view', 'guard_name' => 'web']);
        $admin = $this->superAdmin();
        $this->actingAs($admin);

        $roleId = $this->postJson('/api/admin/roles', [
            'house_id' => $house->getKey(),
            'name' => 'Stock Viewer',
            'description' => 'Can view stock',
            'permission_ids' => [$permission->id],
        ])
            ->assertCreated()
            ->json('role.id');

        $this->patchJson("/api/admin/roles/{$roleId}", [
            'name' => 'Stock Manager',
            'description' => 'Can manage stock',
            'permission_ids' => [],
        ])
            ->assertOk()
            ->assertJsonPath('role.name', 'Stock Manager')
            ->assertJsonPath('role.description', 'Can manage stock')
            ->assertJsonCount(0, 'role.permissions');

        $this->getJson("/api/admin/roles/{$roleId}/activity")
            ->assertOk()
            ->assertJsonPath('activity.0.event', 'role.updated');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'event' => 'role.created',
            'auditable_type' => Role::class,
            'auditable_id' => (string) $roleId,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'event' => 'role.updated',
            'auditable_type' => Role::class,
            'auditable_id' => (string) $roleId,
        ]);
    }

    public function test_default_and_assigned_roles_cannot_be_deleted(): void
    {
        $house = House::create(['code' => 'ROLE-006', 'name' => 'Protected Role House']);
        $member = User::factory()->create(['legacy_role' => 'member']);
        $this->actingAs($this->superAdmin());

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();
        $defaultRoleId = Role::query()
            ->where('house_id', $house->getKey())
            ->where('name', 'member')
            ->value('id');

        $this->deleteJson("/api/admin/roles/{$defaultRoleId}")
            ->assertUnprocessable();

        $editorId = $this->postJson('/api/admin/roles', [
            'house_id' => $house->getKey(),
            'name' => 'Editor',
            'permission_ids' => [],
        ])
            ->assertCreated()
            ->json('role.id');

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
            'role_ids' => [$editorId],
            'permission_ids' => [],
        ])
            ->assertOk();

        $this->deleteJson("/api/admin/roles/{$editorId}")
            ->assertUnprocessable();
        $this->assertDatabaseHas('roles', ['id' => $editorId]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['legacy_role' => 'super_admin']);
    }
}
