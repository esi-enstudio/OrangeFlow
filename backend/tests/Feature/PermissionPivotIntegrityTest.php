<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PermissionPivotIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_a_user_at_the_database_level_removes_house_roles_and_direct_permissions(): void
    {
        $house = House::create(['code' => 'HOUSE-301', 'name' => 'Integrity House']);
        $user = User::factory()->create();

        setPermissionsTeamId($house->getKey());

        try {
            $role = Role::create([
                'house_id' => $house->getKey(),
                'name' => 'member',
                'guard_name' => 'web',
            ]);
            $permission = Permission::create([
                'name' => 'reports.view',
                'guard_name' => 'web',
            ]);

            $user->assignRole($role);
            $user->givePermissionTo($permission);
        } finally {
            setPermissionsTeamId(null);
        }

        $this->assertDatabaseHas('house_user', ['user_id' => $user->getKey()]);
        $this->assertDatabaseHas('model_has_permissions', ['user_id' => $user->getKey()]);

        DB::table('users')->where('id', $user->getKey())->delete();

        $this->assertDatabaseMissing('house_user', ['user_id' => $user->getKey()]);
        $this->assertDatabaseMissing('model_has_permissions', ['user_id' => $user->getKey()]);
    }
}
