<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MemberManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_super_admin_can_list_and_search_members_across_houses(): void
    {
        $house = House::create(['code' => 'MEM-001', 'name' => 'Member House']);
        $otherHouse = House::create(['code' => 'MEM-002', 'name' => 'Other House']);
        $member = User::factory()->create(['name' => 'Nadia Member', 'legacy_role' => 'member']);
        $inactive = User::factory()->create(['name' => 'Inactive Member', 'legacy_role' => 'member', 'is_active' => false]);

        $this->actingAs($this->superAdmin());
        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();
        $this->putJson("/api/admin/houses/{$otherHouse->getKey()}/members/{$member->id}")
            ->assertOk();
        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$inactive->id}")
            ->assertOk();

        $this->getJson('/api/admin/members')
            ->assertOk()
            ->assertJsonCount(2, 'members')
            ->assertJsonPath('counts.total', 2)
            ->assertJsonPath('members.0.assigned_house_count', 1)
            ->assertJsonPath('filters.houses.0.id', $house->getKey());

        $this->getJson('/api/admin/members?search=nadia&house_id='.$house->getKey())
            ->assertOk()
            ->assertJsonCount(1, 'members')
            ->assertJsonPath('members.0.assigned_house_count', 2)
            ->assertJsonPath('members.0.name', 'Nadia Member');

        $this->getJson('/api/admin/members?status=inactive')
            ->assertOk()
            ->assertJsonCount(1, 'members')
            ->assertJsonPath('members.0.id', $inactive->id);
    }

    public function test_member_details_include_roles_direct_effective_permissions_and_membership_status(): void
    {
        $house = House::create(['code' => 'MEM-003', 'name' => 'Access House']);
        $member = User::factory()->create(['name' => 'Access Member', 'legacy_role' => 'member']);
        $admin = $this->superAdmin();
        $this->actingAs($admin);

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();

        $readPermission = Permission::create(['name' => 'members.read', 'guard_name' => 'web']);
        $role = Role::create([
            'house_id' => $house->getKey(),
            'name' => 'Reviewer',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($readPermission);

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
            'role_ids' => [$role->id],
            'permission_ids' => [],
        ])
            ->assertOk();

        $this->getJson("/api/admin/members/{$member->id}")
            ->assertOk()
            ->assertJsonPath('member.id', $member->id)
            ->assertJsonPath('member.membership_status', 'active')
            ->assertJsonPath('member.houses.0.roles.0', 'Reviewer')
            ->assertJsonPath('member.houses.0.direct_permissions', [])
            ->assertJsonPath('member.houses.0.effective_permissions.0', 'members.read');
    }

    public function test_member_assignment_access_and_removal_are_audited_and_removal_clears_house_access(): void
    {
        $house = House::create(['code' => 'MEM-004', 'name' => 'Audit House']);
        $member = User::factory()->create(['legacy_role' => 'member']);
        $admin = $this->superAdmin();
        $this->actingAs($admin);

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();

        $role = Role::create([
            'house_id' => $house->getKey(),
            'name' => 'Editor',
            'guard_name' => 'web',
        ]);
        $permission = Permission::create(['name' => 'audit.export', 'guard_name' => 'web']);

        $this->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}/access", [
            'role_ids' => [$role->id],
            'permission_ids' => [$permission->id],
        ])
            ->assertOk();

        $this->deleteJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('house_user', [
            'house_id' => $house->getKey(),
            'user_id' => $member->id,
            'model_type' => User::class,
        ]);
        $this->assertDatabaseMissing('model_has_permissions', [
            'house_id' => $house->getKey(),
            'user_id' => $member->id,
            'model_type' => User::class,
        ]);
        $this->assertDatabaseHas('users', ['id' => $member->id]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'event' => 'house_member.assigned',
            'auditable_type' => User::class,
            'auditable_id' => (string) $member->id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'event' => 'house_member.access_updated',
            'auditable_type' => User::class,
            'auditable_id' => (string) $member->id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'event' => 'house_member.removed',
            'auditable_type' => User::class,
            'auditable_id' => (string) $member->id,
        ]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['legacy_role' => 'super_admin']);
    }
}
