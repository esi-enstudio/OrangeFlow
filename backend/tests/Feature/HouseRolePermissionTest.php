<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HouseRolePermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_super_admin_can_create_update_and_delete_global_permissions(): void
    {
        $this->actingAs($this->superAdmin());

        $permissionId = $this->postJson('/api/admin/permissions', [
            'name' => 'inventory.view',
        ])
            ->assertCreated()
            ->assertJsonPath('permission.name', 'inventory.view')
            ->json('permission.id');

        $this->getJson('/api/admin/permissions')
            ->assertOk()
            ->assertJsonPath('permissions.0.id', $permissionId);

        $this->patchJson("/api/admin/permissions/{$permissionId}", [
            'display_name' => 'Inventory Read',
            'module' => 'Inventory',
        ])
            ->assertOk()
            ->assertJsonPath('permission.name', 'inventory.view')
            ->assertJsonPath('permission.display_name', 'Inventory Read');

        $this->deleteJson("/api/admin/permissions/{$permissionId}")->assertNoContent();
        $this->assertDatabaseMissing('permissions', ['id' => $permissionId]);
    }

    public function test_same_named_roles_keep_permissions_isolated_between_houses(): void
    {
        $firstHouse = $this->house('HOUSE-201', 'First House');
        $secondHouse = $this->house('HOUSE-202', 'Second House');
        $this->actingAs($this->superAdmin());

        $permissionId = $this->postJson('/api/admin/permissions', [
            'name' => 'reports.view',
        ])->assertCreated()->json('permission.id');

        $firstRole = $this->postJson("/api/admin/houses/{$firstHouse->getKey()}/roles", [
            'name' => 'Manager',
            'permission_ids' => [$permissionId],
        ])
            ->assertCreated()
            ->assertJsonPath('role.name', 'Manager')
            ->assertJsonPath('role.permissions.0.name', 'reports.view')
            ->json('role.id');

        $secondRole = $this->postJson("/api/admin/houses/{$secondHouse->getKey()}/roles", [
            'name' => 'Manager',
            'permission_ids' => [],
        ])
            ->assertCreated()
            ->assertJsonPath('role.name', 'Manager')
            ->assertJsonCount(0, 'role.permissions')
            ->json('role.id');

        $this->assertNotSame($firstRole, $secondRole);
        $this->assertDatabaseCount('roles', 2);
        $this->assertDatabaseHas('role_has_permissions', [
            'role_id' => $firstRole,
            'permission_id' => $permissionId,
        ]);
        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id' => $secondRole,
            'permission_id' => $permissionId,
        ]);
    }

    public function test_house_role_can_be_renamed_and_an_unused_role_deleted(): void
    {
        $house = $this->house('HOUSE-203', 'Role House');
        $this->actingAs($this->superAdmin());

        $roleId = $this->postJson("/api/admin/houses/{$house->getKey()}/roles", [
            'name' => 'Auditor',
            'permission_ids' => [],
        ])->assertCreated()->json('role.id');

        $this->patchJson("/api/admin/houses/{$house->getKey()}/roles/{$roleId}", [
            'name' => 'Reviewer',
        ])
            ->assertOk()
            ->assertJsonPath('role.name', 'Reviewer');

        $this->deleteJson("/api/admin/houses/{$house->getKey()}/roles/{$roleId}")
            ->assertNoContent();

        $this->assertDatabaseMissing('roles', ['id' => $roleId]);
    }

    public function test_house_role_permissions_can_be_synchronized_without_touching_other_roles(): void
    {
        $house = $this->house('HOUSE-208', 'Role Permission House');
        $this->actingAs($this->superAdmin());

        $readPermissionId = $this->postJson('/api/admin/permissions', [
            'name' => 'reports.read',
        ])->assertCreated()->json('permission.id');
        $exportPermissionId = $this->postJson('/api/admin/permissions', [
            'name' => 'reports.export',
        ])->assertCreated()->json('permission.id');
        $roleId = $this->postJson("/api/admin/houses/{$house->getKey()}/roles", [
            'name' => 'Reporter',
            'permission_ids' => [$readPermissionId],
        ])->assertCreated()->json('role.id');

        $this->putJson("/api/admin/houses/{$house->getKey()}/roles/{$roleId}/permissions", [
            'permission_ids' => [$exportPermissionId],
        ])
            ->assertOk()
            ->assertJsonPath('role.permissions.0.name', 'reports.export');

        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id' => $roleId,
            'permission_id' => $readPermissionId,
        ]);
        $this->assertDatabaseHas('role_has_permissions', [
            'role_id' => $roleId,
            'permission_id' => $exportPermissionId,
        ]);
    }

    public function test_member_access_sync_supports_multiple_house_roles_and_direct_permissions(): void
    {
        $house = $this->house('HOUSE-204', 'Access House');
        $member = $this->member();
        $this->actingAs($this->superAdmin());

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")->assertOk();

        $roleIds = [];
        foreach (['Editor', 'Auditor'] as $name) {
            $roleIds[] = $this->postJson("/api/admin/houses/{$house->getKey()}/roles", [
                'name' => $name,
                'permission_ids' => [],
            ])->assertCreated()->json('role.id');
        }

        $permissionId = $this->postJson('/api/admin/permissions', [
            'name' => 'reports.export',
        ])->assertCreated()->json('permission.id');

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
            'role_ids' => $roleIds,
            'permission_ids' => [$permissionId],
        ])
            ->assertOk()
            ->assertJsonPath('member.roles', ['Auditor', 'Editor'])
            ->assertJsonPath('member.permissions', ['reports.export']);

        $this->assertDatabaseCount('house_user', 2);
        $this->assertDatabaseHas('model_has_permissions', [
            'house_id' => $house->getKey(),
            'permission_id' => $permissionId,
            'user_id' => $member->id,
            'model_type' => User::class,
        ]);
    }

    public function test_member_access_rejects_roles_from_other_houses_and_invalid_permissions(): void
    {
        $house = $this->house('HOUSE-205', 'Access House');
        $otherHouse = $this->house('HOUSE-206', 'Other House');
        $member = $this->member();
        $this->actingAs($this->superAdmin());

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")->assertOk();
        $foreignRoleId = $this->postJson("/api/admin/houses/{$otherHouse->getKey()}/roles", [
            'name' => 'Foreign Role',
            'permission_ids' => [],
        ])->assertCreated()->json('role.id');
        $globalRole = Role::create([
            'name' => 'global-role',
            'guard_name' => 'web',
            'house_id' => null,
        ]);
        $wrongGuardPermission = Permission::create([
            'name' => 'wrong.guard',
            'guard_name' => 'api',
        ]);

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
            'role_ids' => [$foreignRoleId, $globalRole->id],
            'permission_ids' => [999999, $wrongGuardPermission->id],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role_ids.0', 'role_ids.1', 'permission_ids.0', 'permission_ids.1']);

        $this->assertDatabaseHas('house_user', [
            'user_id' => $member->id,
            'house_id' => $house->getKey(),
            'role_id' => Role::query()
                ->where('house_id', $house->getKey())
                ->where('name', 'member')
                ->value('id'),
            'model_type' => User::class,
        ]);
    }

    public function test_member_access_cannot_remove_all_house_roles_and_membership(): void
    {
        $house = $this->house('HOUSE-209', 'Access House');
        $member = $this->member();
        $this->actingAs($this->superAdmin());

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
            'role_ids' => [],
            'permission_ids' => [],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role_ids']);

        $this->assertDatabaseHas('house_user', [
            'user_id' => $member->id,
            'house_id' => $house->getKey(),
            'model_type' => User::class,
        ]);
    }

    public function test_member_access_cannot_create_a_membership_without_the_assignment_endpoint(): void
    {
        $house = $this->house('HOUSE-210', 'Access House');
        $member = $this->member();
        $this->actingAs($this->superAdmin());
        $roleId = $this->postJson("/api/admin/houses/{$house->getKey()}/roles", [
            'name' => 'Editor',
            'permission_ids' => [],
        ])->assertCreated()->json('role.id');

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
            'role_ids' => [$roleId],
            'permission_ids' => [],
        ])->assertNotFound();

        $this->assertDatabaseMissing('house_user', [
            'user_id' => $member->id,
            'house_id' => $house->getKey(),
            'model_type' => User::class,
        ]);
    }

    public function test_role_assigned_to_a_member_cannot_be_deleted(): void
    {
        $house = $this->house('HOUSE-211', 'Assigned Role House');
        $member = $this->member();
        $this->actingAs($this->superAdmin());

        $roleId = $this->postJson("/api/admin/houses/{$house->getKey()}/roles", [
            'name' => 'Editor',
            'permission_ids' => [],
        ])->assertCreated()->json('role.id');

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")->assertOk();
        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
            'role_ids' => [$roleId],
            'permission_ids' => [],
        ])->assertOk();

        $this->deleteJson("/api/admin/houses/{$house->getKey()}/roles/{$roleId}")
            ->assertUnprocessable();

        $this->assertDatabaseHas('roles', ['id' => $roleId]);
        $this->assertDatabaseHas('house_user', [
            'user_id' => $member->id,
            'house_id' => $house->getKey(),
            'role_id' => $roleId,
            'model_type' => User::class,
        ]);
    }

    public function test_default_member_role_cannot_be_renamed(): void
    {
        $house = $this->house('HOUSE-212', 'Default Role House');
        $member = $this->member();
        $this->actingAs($this->superAdmin());

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")->assertOk();
        $memberRoleId = Role::query()
            ->where('house_id', $house->getKey())
            ->where('name', 'member')
            ->where('guard_name', 'web')
            ->value('id');

        $this->patchJson("/api/admin/houses/{$house->getKey()}/roles/{$memberRoleId}", [
            'name' => 'Owner',
        ])->assertUnprocessable();

        $this->assertDatabaseHas('roles', [
            'id' => $memberRoleId,
            'name' => 'member',
        ]);
    }

    public function test_house_role_update_can_synchronize_permissions(): void
    {
        $house = $this->house('HOUSE-213', 'Role Update House');
        $this->actingAs($this->superAdmin());

        $readPermissionId = $this->postJson('/api/admin/permissions', [
            'name' => 'reports.read',
        ])->assertCreated()->json('permission.id');
        $exportPermissionId = $this->postJson('/api/admin/permissions', [
            'name' => 'reports.export',
        ])->assertCreated()->json('permission.id');
        $roleId = $this->postJson("/api/admin/houses/{$house->getKey()}/roles", [
            'name' => 'Reporter',
            'permission_ids' => [$readPermissionId],
        ])->assertCreated()->json('role.id');

        $this->patchJson("/api/admin/houses/{$house->getKey()}/roles/{$roleId}", [
            'name' => 'Report Viewer',
            'permission_ids' => [$exportPermissionId],
        ])
            ->assertOk()
            ->assertJsonPath('role.name', 'Report Viewer')
            ->assertJsonPath('role.permissions.0.name', 'reports.export');

        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id' => $roleId,
            'permission_id' => $readPermissionId,
        ]);
        $this->assertDatabaseHas('role_has_permissions', [
            'role_id' => $roleId,
            'permission_id' => $exportPermissionId,
        ]);
    }

    public function test_assigning_an_existing_member_keeps_their_custom_roles(): void
    {
        $house = $this->house('HOUSE-214', 'Assign House');
        $member = $this->member();
        $this->actingAs($this->superAdmin());
        $roleId = $this->postJson("/api/admin/houses/{$house->getKey()}/roles", [
            'name' => 'Editor',
            'permission_ids' => [],
        ])->assertCreated()->json('role.id');

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")->assertOk();
        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
            'role_ids' => [$roleId],
            'permission_ids' => [],
        ])->assertOk();

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk()
            ->assertJsonPath('member.roles', ['Editor']);

        $this->assertDatabaseCount('house_user', 1);
    }

    public function test_house_model_exposes_its_roles_relationship(): void
    {
        $house = $this->house('HOUSE-215', 'Role Relation House');
        Role::create([
            'house_id' => $house->getKey(),
            'name' => 'Auditor',
            'guard_name' => 'web',
        ]);

        $this->assertSame(['Auditor'], $house->roles()->pluck('name')->all());
    }

    public function test_regular_member_cannot_manage_house_roles_or_permissions(): void
    {
        $house = $this->house('HOUSE-207', 'Protected House');
        $this->actingAs($this->member());

        $this->getJson('/api/admin/permissions')->assertForbidden();
        $this->postJson('/api/admin/houses/'.$house->getKey().'/roles', [
            'name' => 'Unauthorized',
            'permission_ids' => [],
        ])->assertForbidden();
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['legacy_role' => 'super_admin']);
    }

    private function member(): User
    {
        return User::factory()->create(['legacy_role' => 'member']);
    }

    private function house(string $code, string $name): House
    {
        return House::create(['code' => $code, 'name' => $name]);
    }
}
