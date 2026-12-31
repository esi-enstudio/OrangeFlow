<?php

namespace Tests\Feature;

use App\Exceptions\AccountDeactivatedException;
use App\Exceptions\LoginOtpAccountBlockedException;
use App\Http\Middleware\InitializeHouseTenancy;
use App\Models\House;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\Fixtures\HouseScopedRecord;
use Tests\TestCase;

class HouseTenancyTest extends TestCase
{
    use RefreshDatabase;

    private int $houseNumber = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_guests_receive_401_for_house_context(): void
    {
        $this->getJson('/api/house/context')->assertUnauthorized();
    }

    public function test_unassigned_members_receive_403_for_house_context(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)
            ->getJson('/api/house/context')
            ->assertForbidden()
            ->assertJson(['message' => 'Forbidden.']);
    }

    public function test_super_admin_receives_403_for_house_context(): void
    {
        $house = $this->house(['name' => 'Central House']);
        $superAdmin = $this->userInHouse($house, ['legacy_role' => 'super_admin']);

        $this->actingAs($superAdmin)
            ->getJson('/api/house/context')
            ->assertForbidden()
            ->assertJson(['message' => 'Forbidden.']);
    }

    public function test_otp_blocked_members_receive_423_for_house_context(): void
    {
        $house = $this->house(['name' => 'Assigned House']);
        $member = $this->userInHouse($house, ['otp_blocked_at' => now()]);

        $this->actingAs($member)
            ->getJson('/api/house/context')
            ->assertStatus(423)
            ->assertJson(['message' => LoginOtpAccountBlockedException::MESSAGE]);
    }

    public function test_client_cannot_switch_house_with_tenant_header(): void
    {
        $assignedHouse = $this->house(['name' => 'Assigned House']);
        $otherHouse = $this->house(['name' => 'Other House']);
        $member = $this->userInHouse($assignedHouse);

        $this->actingAs($member)
            ->withHeader('X-Tenant', $otherHouse->id)
            ->getJson('/api/house/context')
            ->assertOk()
            ->assertJsonPath('house.id', $assignedHouse->id)
            ->assertJsonPath('house.name', 'Assigned House');
    }

    public function test_house_context_returns_authenticated_users_house(): void
    {
        $house = $this->house(['name' => 'Assigned House']);
        $member = $this->userInHouse($house);

        $this->actingAs($member)
            ->getJson('/api/house/context')
            ->assertOk()
            ->assertJsonPath('house.id', $house->id)
            ->assertJsonPath('house.name', 'Assigned House')
            ->assertJsonPath('houses.0.id', $house->id);

        $this->assertFalse(tenancy()->initialized);
    }

    public function test_user_queries_are_scoped_to_the_current_house(): void
    {
        $firstHouse = $this->house(['id' => 'first-house', 'name' => 'First House']);
        $secondHouse = $this->house(['id' => 'second-house', 'name' => 'Second House']);

        $firstMember = $this->userInHouse($firstHouse, ['email' => 'first@example.test']);
        $this->userInHouse($secondHouse, ['email' => 'second@example.test']);

        $visibleUserIds = $firstHouse->run(
            fn (): array => User::query()->pluck('id')->all(),
        );

        $this->assertSame([$firstMember->id], $visibleUserIds);
    }

    public function test_house_roles_are_persisted_in_the_house_user_pivot(): void
    {
        $house = $this->house(['name' => 'Assigned House']);
        $user = User::factory()->create();

        setPermissionsTeamId($house->id);

        $role = Role::create([
            'name' => 'member',
            'guard_name' => 'web',
            'house_id' => $house->id,
        ]);

        $user->assignRole($role);

        $this->assertDatabaseHas('house_user', [
            'user_id' => $user->id,
            'house_id' => $house->id,
            'role_id' => $role->id,
            'model_type' => User::class,
        ]);
    }

    public function test_member_can_switch_between_house_memberships(): void
    {
        $firstHouse = $this->house(['name' => 'First House']);
        $secondHouse = $this->house(['name' => 'Second House']);
        $member = User::factory()->create();
        $this->assignHouseRole($member, $firstHouse);
        $this->assignHouseRole($member, $secondHouse);

        $this->actingAs($member)
            ->putJson('/api/house/context', ['house_id' => $secondHouse->id])
            ->assertOk()
            ->assertJsonPath('house.id', $secondHouse->id);

        $this->assertSame($secondHouse->id, session('active_house_id'));
    }

    public function test_member_cannot_select_a_house_without_membership(): void
    {
        $assignedHouse = $this->house(['name' => 'Assigned House']);
        $otherHouse = $this->house(['name' => 'Other House']);
        $member = $this->userInHouse($assignedHouse);

        $this->actingAs($member)
            ->putJson('/api/house/context', ['house_id' => $otherHouse->id])
            ->assertForbidden();

        $this->assertNotSame($otherHouse->id, session('active_house_id'));
    }

    public function test_multiple_memberships_require_selection_before_house_access(): void
    {
        $firstHouse = $this->house(['name' => 'First House']);
        $secondHouse = $this->house(['name' => 'Second House']);
        $member = User::factory()->create();
        $this->assignHouseRole($member, $firstHouse);
        $this->assignHouseRole($member, $secondHouse);

        $this->actingAs($member)
            ->getJson('/api/house/context')
            ->assertOk()
            ->assertJsonPath('house', null)
            ->assertJsonCount(2, 'houses');
    }

    public function test_house_middleware_initializes_and_restores_tenancy_and_permission_team(): void
    {
        $house = $this->house(['name' => 'Assigned House']);
        $member = $this->userInHouse($house);

        Route::middleware(['web', InitializeHouseTenancy::class])->get('/__test/house-context', function () {
            return response()->json([
                'house_id' => tenant()->getTenantKey(),
                'permission_team_id' => getPermissionsTeamId(),
            ]);
        });

        $this->actingAs($member)
            ->withSession(['active_house_id' => $house->id])
            ->getJson('/__test/house-context')
            ->assertOk()
            ->assertJsonPath('house_id', $house->id)
            ->assertJsonPath('permission_team_id', $house->id);

        $this->assertFalse(tenancy()->initialized);
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_house_middleware_replaces_a_stale_selection_with_the_sole_active_house(): void
    {
        $house = $this->house(['name' => 'Sole Active House']);
        $member = $this->userInHouse($house);

        Route::middleware(['web', InitializeHouseTenancy::class])->get('/__test/stale-house-context', function () {
            return response()->json([
                'house_id' => tenant()->getTenantKey(),
            ]);
        });

        $this->actingAs($member)
            ->withSession(['active_house_id' => 'removed-house-id'])
            ->getJson('/__test/stale-house-context')
            ->assertOk()
            ->assertJsonPath('house_id', $house->id);

        $this->assertSame($house->id, session('active_house_id'));
    }

    public function test_house_owned_records_expose_their_house_relationship(): void
    {
        Schema::create('house_scoped_records', function (Blueprint $table): void {
            $table->id();
            $table->string('house_id');
            $table->string('name');
            $table->timestamps();
        });

        $house = $this->house(['name' => 'Relation House']);
        $record = $house->run(
            fn (): HouseScopedRecord => HouseScopedRecord::create(['name' => 'Related record']),
        );

        $this->assertTrue($record->house->is($house));
    }

    public function test_inactive_house_cannot_be_selected(): void
    {
        $house = $this->house(['name' => 'Inactive House']);
        $member = User::factory()->create();
        $this->assignHouseRole($member, $house);
        DB::table('tenants')->where('id', $house->id)->update(['is_active' => false]);

        $this->actingAs($member)
            ->putJson('/api/house/context', ['house_id' => $house->id])
            ->assertForbidden();
    }

    public function test_house_middleware_rejects_an_inactive_house_selected_in_session(): void
    {
        $house = $this->house(['name' => 'Deactivated House']);
        $member = $this->userInHouse($house);

        Route::middleware(['web', InitializeHouseTenancy::class])->get('/__test/inactive-house-context', function () {
            return response()->json(['house_id' => tenant()->getTenantKey()]);
        });

        $house->forceFill(['is_active' => false])->save();

        $this->actingAs($member)
            ->withSession(['active_house_id' => $house->id])
            ->getJson('/__test/inactive-house-context')
            ->assertForbidden()
            ->assertJson(['message' => 'Forbidden.']);

        $this->assertFalse(tenancy()->initialized);
    }

    public function test_house_middleware_rejects_an_inactive_user(): void
    {
        $house = $this->house(['name' => 'Assigned House']);
        $member = $this->userInHouse($house);

        Route::middleware(['web', InitializeHouseTenancy::class])->get('/__test/inactive-user-house-context', function () {
            return response()->json(['house_id' => tenant()->getTenantKey()]);
        });

        $member->forceFill(['is_active' => false])->save();

        $this->actingAs($member)
            ->withSession(['active_house_id' => $house->id])
            ->getJson('/__test/inactive-user-house-context')
            ->assertForbidden()
            ->assertJson(['message' => AccountDeactivatedException::MESSAGE]);

        $this->assertGuest('web');
        $this->assertFalse(tenancy()->initialized);
    }

    public function test_inactive_house_scope_fails_closed_and_write_guards_block_changes(): void
    {
        Schema::create('house_scoped_records', function (Blueprint $table): void {
            $table->id();
            $table->string('house_id');
            $table->string('name');
            $table->timestamps();
        });

        $house = $this->house(['name' => 'Inactive Scope House']);
        $house->run(fn () => HouseScopedRecord::create(['name' => 'Hidden record']));
        $house->forceFill(['is_active' => false])->save();

        $house->run(function (): void {
            $this->assertSame(0, HouseScopedRecord::query()->count());

            $this->expectException(AuthorizationException::class);
            HouseScopedRecord::create(['name' => 'Blocked record']);
        });
    }

    public function test_house_context_refuses_requests_without_a_stateful_session(): void
    {
        $house = $this->house(['name' => 'Assigned House']);
        $member = $this->userInHouse($house);

        $this->actingAs($member)
            ->withoutHeader('Origin')
            ->getJson('/api/house/context')
            ->assertForbidden()
            ->assertJson(['message' => 'House context requires a first-party session.']);
    }

    public function test_house_owned_records_are_scoped_and_receive_the_active_house_id(): void
    {
        Schema::create('house_scoped_records', function (Blueprint $table): void {
            $table->id();
            $table->string('house_id');
            $table->string('name');
            $table->timestamps();
        });

        $firstHouse = $this->house(['name' => 'First House']);
        $secondHouse = $this->house(['name' => 'Second House']);

        $firstHouse->run(fn () => HouseScopedRecord::create(['name' => 'First record']));
        $secondHouse->run(fn () => HouseScopedRecord::create(['name' => 'Second record']));

        $records = $firstHouse->run(fn () => HouseScopedRecord::query()->pluck('name')->all());

        $this->assertSame(['First record'], $records);
        $this->assertDatabaseHas('house_scoped_records', [
            'house_id' => $firstHouse->id,
            'name' => 'First record',
        ]);
    }

    public function test_house_owned_records_cannot_be_created_for_another_house(): void
    {
        Schema::create('house_scoped_records', function (Blueprint $table): void {
            $table->id();
            $table->string('house_id');
            $table->string('name');
            $table->timestamps();
        });

        $firstHouse = $this->house(['name' => 'First House']);
        $secondHouse = $this->house(['name' => 'Second House']);

        $this->expectException(AuthorizationException::class);

        $firstHouse->run(function () use ($secondHouse): void {
            $record = new HouseScopedRecord(['name' => 'Forged record']);
            $record->setAttribute('house_id', $secondHouse->id);
            $record->save();
        });
    }

    public function test_house_owned_records_are_hidden_without_active_house_context(): void
    {
        Schema::create('house_scoped_records', function (Blueprint $table): void {
            $table->id();
            $table->string('house_id');
            $table->string('name');
            $table->timestamps();
        });

        $house = $this->house(['name' => 'Assigned House']);
        $house->run(fn () => HouseScopedRecord::create(['name' => 'Private record']));

        $this->assertSame(0, HouseScopedRecord::query()->count());
    }

    public function test_house_owned_records_cannot_be_created_without_active_house_context(): void
    {
        Schema::create('house_scoped_records', function (Blueprint $table): void {
            $table->id();
            $table->string('house_id');
            $table->string('name');
            $table->timestamps();
        });

        $this->expectException(AuthorizationException::class);

        HouseScopedRecord::create(['name' => 'Unscoped record']);
    }

    public function test_house_owned_records_can_be_updated_and_deleted_in_their_house(): void
    {
        Schema::create('house_scoped_records', function (Blueprint $table): void {
            $table->id();
            $table->string('house_id');
            $table->string('name');
            $table->timestamps();
        });

        $house = $this->house(['name' => 'Assigned House']);
        $record = $house->run(
            fn (): HouseScopedRecord => HouseScopedRecord::create(['name' => 'Original']),
        );

        $house->run(function () use ($record): void {
            $record->name = 'Updated';
            $record->save();
        });

        $this->assertDatabaseHas('house_scoped_records', [
            'id' => $record->getKey(),
            'house_id' => $house->getKey(),
            'name' => 'Updated',
        ]);

        $house->run(fn () => $record->delete());
        $this->assertDatabaseMissing('house_scoped_records', ['id' => $record->getKey()]);
    }

    public function test_house_owned_records_cannot_be_updated_without_active_house_context(): void
    {
        Schema::create('house_scoped_records', function (Blueprint $table): void {
            $table->id();
            $table->string('house_id');
            $table->string('name');
            $table->timestamps();
        });

        $house = $this->house(['name' => 'Assigned House']);
        $record = $house->run(
            fn (): HouseScopedRecord => HouseScopedRecord::create(['name' => 'Private record']),
        );
        $record->name = 'Unscoped update';

        $this->expectException(AuthorizationException::class);

        $record->save();
    }

    public function test_house_owned_records_cannot_be_deleted_without_active_house_context(): void
    {
        Schema::create('house_scoped_records', function (Blueprint $table): void {
            $table->id();
            $table->string('house_id');
            $table->string('name');
            $table->timestamps();
        });

        $house = $this->house(['name' => 'Assigned House']);
        $record = $house->run(
            fn (): HouseScopedRecord => HouseScopedRecord::create(['name' => 'Private record']),
        );

        $this->expectException(AuthorizationException::class);

        $record->delete();
    }

    public function test_house_owned_records_cannot_be_reassigned_to_another_house(): void
    {
        Schema::create('house_scoped_records', function (Blueprint $table): void {
            $table->id();
            $table->string('house_id');
            $table->string('name');
            $table->timestamps();
        });

        $firstHouse = $this->house(['name' => 'First House']);
        $secondHouse = $this->house(['name' => 'Second House']);
        $record = $firstHouse->run(
            fn (): HouseScopedRecord => HouseScopedRecord::create(['name' => 'Private record']),
        );

        $this->expectException(AuthorizationException::class);

        $firstHouse->run(function () use ($record, $secondHouse): void {
            $record->setAttribute('house_id', $secondHouse->getKey());
            $record->save();
        });
    }

    public function test_house_owned_records_cannot_be_changed_from_another_house(): void
    {
        Schema::create('house_scoped_records', function (Blueprint $table): void {
            $table->id();
            $table->string('house_id');
            $table->string('name');
            $table->timestamps();
        });

        $firstHouse = $this->house(['name' => 'First House']);
        $secondHouse = $this->house(['name' => 'Second House']);
        $record = $firstHouse->run(
            fn (): HouseScopedRecord => HouseScopedRecord::create(['name' => 'Private record']),
        );

        $this->expectException(AuthorizationException::class);

        $secondHouse->run(function () use ($record): void {
            $record->name = 'Cross-House update';
            $record->save();
        });
    }

    public function test_house_owned_records_cannot_be_deleted_from_another_house(): void
    {
        Schema::create('house_scoped_records', function (Blueprint $table): void {
            $table->id();
            $table->string('house_id');
            $table->string('name');
            $table->timestamps();
        });

        $firstHouse = $this->house(['name' => 'First House']);
        $secondHouse = $this->house(['name' => 'Second House']);
        $record = $firstHouse->run(
            fn (): HouseScopedRecord => HouseScopedRecord::create(['name' => 'Private record']),
        );

        $this->expectException(AuthorizationException::class);

        $secondHouse->run(fn () => $record->delete());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function userInHouse(House $house, array $attributes = []): User
    {
        return $house->run(
            function () use ($house, $attributes): User {
                $user = User::factory()->create($attributes);
                $this->assignHouseRole($user, $house);

                return $user;
            },
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function house(array $attributes): House
    {
        return House::create([
            'code' => 'TEST-HOUSE-'.(++$this->houseNumber),
            ...$attributes,
        ]);
    }

    private function assignHouseRole(User $user, House $house): void
    {
        setPermissionsTeamId($house->id);

        try {
            $role = Role::query()->firstOrCreate(
                ['name' => 'member', 'guard_name' => 'web', 'house_id' => $house->id],
            );

            $user->assignRole($role);
        } finally {
            setPermissionsTeamId(null);
        }
    }
}
