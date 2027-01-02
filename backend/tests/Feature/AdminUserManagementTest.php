<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_super_admin_can_list_users_with_their_house_memberships(): void
    {
        $house = House::create(['code' => 'HOUSE-401', 'name' => 'Listed House']);
        $member = User::factory()->create([
            'name' => 'House Member',
            'email' => 'member@example.test',
            'legacy_role' => 'member',
        ]);
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();

        $this->getJson('/api/admin/users')
            ->assertOk()
            ->assertJsonCount(1, 'users')
            ->assertJsonPath('users.0.id', $member->id)
            ->assertJsonPath('users.0.name', 'House Member')
            ->assertJsonPath('users.0.email', 'member@example.test')
            ->assertJsonPath('users.0.is_active', true)
            ->assertJsonPath('users.0.houses.0.id', $house->getKey())
            ->assertJsonPath('users.0.houses.0.name', 'Listed House')
            ->assertJsonMissingPath('users.0.password')
            ->assertJsonMissingPath('users.0.remember_token');
    }

    public function test_super_admin_can_create_a_user_account(): void
    {
        $this->actingAs($this->superAdmin())
            ->postJson('/api/admin/users', [
                'name' => 'New Operator',
                'email' => 'operator@example.test',
                'password' => 'correct-horse-battery-staple-42',
                'password_confirmation' => 'correct-horse-battery-staple-42',
            ])
            ->assertCreated()
            ->assertJsonPath('user.name', 'New Operator')
            ->assertJsonPath('user.email', 'operator@example.test')
            ->assertJsonPath('user.is_active', true)
            ->assertJsonPath('user.houses', [])
            ->assertJsonMissingPath('user.password');

        $user = User::withoutGlobalScopes()->where('email', 'operator@example.test')->firstOrFail();

        $this->assertSame('member', $user->legacy_role);
        $this->assertTrue($user->login_otp_enabled);
        $this->assertTrue(Hash::check('correct-horse-battery-staple-42', $user->password));
    }

    public function test_super_admin_can_create_a_user_with_a_house_role(): void
    {
        $house = House::create(['code' => 'HOUSE-404', 'name' => 'Role House']);
        $superAdmin = $this->superAdmin();

        $roleId = $this->actingAs($superAdmin)
            ->postJson("/api/admin/houses/{$house->getKey()}/roles", [
                'name' => 'House Admin',
                'permission_ids' => [],
            ])
            ->assertCreated()
            ->json('role.id');

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/users', [
                'name' => 'Assigned Operator',
                'email' => 'assigned-operator@example.test',
                'password' => 'correct-horse-battery-staple-42',
                'password_confirmation' => 'correct-horse-battery-staple-42',
                'house_id' => $house->getKey(),
                'role_id' => $roleId,
            ])
            ->assertCreated()
            ->assertJsonPath('user.houses.0.id', $house->getKey())
            ->assertJsonPath('user.houses.0.name', 'Role House');

        $user = User::withoutGlobalScopes()
            ->where('email', 'assigned-operator@example.test')
            ->firstOrFail();

        $this->assertDatabaseHas('house_user', [
            'house_id' => $house->getKey(),
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);
        $this->assertSame('member', $user->legacy_role);
    }

    public function test_user_creation_rejects_invalid_house_or_role_combinations(): void
    {
        $house = House::create(['code' => 'HOUSE-405', 'name' => 'First House']);
        $otherHouse = House::create(['code' => 'HOUSE-406', 'name' => 'Other House']);
        $superAdmin = $this->superAdmin();

        $otherRoleId = $this->actingAs($superAdmin)
            ->postJson("/api/admin/houses/{$otherHouse->getKey()}/roles", [
                'name' => 'Other Role',
                'permission_ids' => [],
            ])
            ->assertCreated()
            ->json('role.id');

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/users', [
                'name' => 'Missing Role',
                'email' => 'missing-role@example.test',
                'password' => 'correct-horse-battery-staple-42',
                'password_confirmation' => 'correct-horse-battery-staple-42',
                'house_id' => $house->getKey(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role_id']);

        $this->postJson('/api/admin/users', [
            'name' => 'Cross House Role',
            'email' => 'cross-house-role@example.test',
            'password' => 'correct-horse-battery-staple-42',
            'password_confirmation' => 'correct-horse-battery-staple-42',
            'house_id' => $house->getKey(),
            'role_id' => $otherRoleId,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role_id']);

        $this->postJson('/api/admin/users', [
            'name' => 'Role Without House',
            'email' => 'role-without-house@example.test',
            'password' => 'correct-horse-battery-staple-42',
            'password_confirmation' => 'correct-horse-battery-staple-42',
            'role_id' => $otherRoleId,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role_id']);

        $this->assertDatabaseMissing('users', ['email' => 'cross-house-role@example.test']);
    }

    public function test_super_admin_can_set_and_clear_a_user_phone_number(): void
    {
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/users', [
                'name' => 'Phone User',
                'email' => 'phone-user@example.test',
                'phone' => '01712345678',
                'password' => 'correct-horse-battery-staple-42',
                'password_confirmation' => 'correct-horse-battery-staple-42',
            ])
            ->assertCreated()
            ->assertJsonPath('user.phone', '01712345678');

        $user = User::withoutGlobalScopes()
            ->where('email', 'phone-user@example.test')
            ->firstOrFail();

        $this->assertSame('01712345678', $user->phone);

        $this->getJson('/api/admin/users')
            ->assertOk()
            ->assertJsonPath('users.0.phone', '01712345678');

        $this->patchJson("/api/admin/users/{$user->id}", [
            'phone' => '01812000000',
        ])
            ->assertOk()
            ->assertJsonPath('user.phone', '01812000000');

        $this->assertSame('01812000000', $user->fresh()->phone);

        $this->patchJson("/api/admin/users/{$user->id}", [
            'phone' => null,
        ])
            ->assertOk()
            ->assertJsonPath('user.phone', null);

        $this->assertNull($user->fresh()->phone);
    }

    public function test_user_phone_number_is_validated_and_unique(): void
    {
        $member = User::factory()->create(['legacy_role' => 'member']);
        User::factory()->create([
            'legacy_role' => 'member',
            'phone' => '01712345678',
        ]);
        $this->actingAs($this->superAdmin());

        $this->postJson('/api/admin/users', [
            'name' => 'Invalid Phone',
            'email' => 'invalid-phone@example.test',
            'phone' => 'call-me-maybe',
            'password' => 'correct-horse-battery-staple-42',
            'password_confirmation' => 'correct-horse-battery-staple-42',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);

        $this->postJson('/api/admin/users', [
            'name' => 'Duplicate Phone',
            'email' => 'duplicate-phone@example.test',
            'phone' => '01712345678',
            'password' => 'correct-horse-battery-staple-42',
            'password_confirmation' => 'correct-horse-battery-staple-42',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);

        $this->patchJson("/api/admin/users/{$member->id}", [
            'phone' => '123',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);

        $this->patchJson("/api/admin/users/{$member->id}", [
            'phone' => '01712345678',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_super_admin_can_create_a_user_with_an_eight_character_password(): void
    {
        $this->actingAs($this->superAdmin())
            ->postJson('/api/admin/users', [
                'name' => 'Eight Character User',
                'email' => 'eight-character@example.test',
                'password' => 'Abcdefg1',
                'password_confirmation' => 'Abcdefg1',
            ])
            ->assertCreated();

        $user = User::withoutGlobalScopes()
            ->where('email', 'eight-character@example.test')
            ->firstOrFail();

        $this->assertTrue(Hash::check('Abcdefg1', $user->password));
    }

    public function test_super_admin_cannot_create_a_user_with_a_seven_character_password(): void
    {
        $this->actingAs($this->superAdmin())
            ->postJson('/api/admin/users', [
                'name' => 'Seven Character User',
                'email' => 'seven-character@example.test',
                'password' => 'Abcdef1',
                'password_confirmation' => 'Abcdef1',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_user_creation_ignores_privilege_fields_and_hides_super_admins_from_the_list(): void
    {
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/users', [
                'name' => 'Restricted Operator',
                'email' => 'restricted@example.test',
                'password' => 'correct-horse-battery-staple-42',
                'password_confirmation' => 'correct-horse-battery-staple-42',
                'role' => 'super_admin',
                'legacy_role' => 'super_admin',
                'login_otp_enabled' => false,
            ])
            ->assertCreated();

        $user = User::withoutGlobalScopes()
            ->where('email', 'restricted@example.test')
            ->firstOrFail();

        $this->assertSame('member', $user->legacy_role);
        $this->assertFalse($user->isSuperAdmin());
        $this->assertTrue($user->login_otp_enabled);

        $this->getJson('/api/admin/users')
            ->assertOk()
            ->assertJsonCount(1, 'users')
            ->assertJsonPath('users.0.email', 'restricted@example.test')
            ->assertJsonMissing(['id' => $superAdmin->id]);
    }

    public function test_user_creation_validates_input_and_rejects_duplicate_emails(): void
    {
        User::factory()->create([
            'email' => 'existing@example.test',
            'legacy_role' => 'member',
        ]);

        $this->actingAs($this->superAdmin());

        $this->postJson('/api/admin/users', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'password']);

        $this->postJson('/api/admin/users', [
            'name' => 'Duplicate User',
            'email' => 'existing@example.test',
            'password' => 'short',
            'password_confirmation' => 'different',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);

        $this->postJson('/api/admin/users', [
            'name' => 'Weak Password User',
            'email' => 'weak@example.test',
            'password' => 'only-letters-without-digits',
            'password_confirmation' => 'only-letters-without-digits',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_super_admin_can_update_a_user_and_reset_their_password(): void
    {
        $house = House::create(['code' => 'HOUSE-402', 'name' => 'Updated House']);
        $member = User::factory()->create([
            'name' => 'Before Update',
            'email' => 'before-update@example.test',
            'password' => 'Initial-Password-1',
            'legacy_role' => 'member',
        ]);
        $oldRememberToken = $member->remember_token;
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();

        $this->patchJson("/api/admin/users/{$member->id}", [
            'name' => 'After Update',
            'email' => 'after-update@example.test',
            'password' => 'Updated-Password-2',
            'password_confirmation' => 'Updated-Password-2',
            'legacy_role' => 'super_admin',
            'login_otp_enabled' => false,
        ])
            ->assertOk()
            ->assertJsonPath('user.name', 'After Update')
            ->assertJsonPath('user.email', 'after-update@example.test')
            ->assertJsonPath('user.houses.0.id', $house->getKey())
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('user.remember_token');

        $member->refresh();

        $this->assertSame('member', $member->legacy_role);
        $this->assertTrue($member->login_otp_enabled);
        $this->assertTrue(Hash::check('Updated-Password-2', $member->password));
        $this->assertFalse(Hash::check('Initial-Password-1', $member->password));
        $this->assertNotSame($oldRememberToken, $member->remember_token);
    }

    public function test_updating_user_details_without_a_password_keeps_the_existing_password(): void
    {
        $member = User::factory()->create([
            'password' => 'Initial-Password-1',
            'legacy_role' => 'member',
        ]);
        $oldPasswordHash = $member->password;
        $oldRememberToken = $member->remember_token;

        $this->actingAs($this->superAdmin())
            ->patchJson("/api/admin/users/{$member->id}", [
                'name' => 'Renamed Member',
                'email' => 'renamed-member@example.test',
            ])
            ->assertOk()
            ->assertJsonPath('user.name', 'Renamed Member')
            ->assertJsonPath('user.email', 'renamed-member@example.test');

        $member->refresh();

        $this->assertSame($oldPasswordHash, $member->password);
        $this->assertSame($oldRememberToken, $member->remember_token);
        $this->assertTrue(Hash::check('Initial-Password-1', $member->password));
    }

    public function test_user_update_validates_input_and_rejects_duplicate_emails(): void
    {
        $member = User::factory()->create([
            'email' => 'member-update@example.test',
            'legacy_role' => 'member',
        ]);
        User::factory()->create([
            'email' => 'taken-update@example.test',
            'legacy_role' => 'member',
        ]);
        $this->actingAs($this->superAdmin());

        $this->patchJson("/api/admin/users/{$member->id}", [
            'name' => '',
            'email' => 'taken-update@example.test',
            'password' => 'short',
            'password_confirmation' => 'different',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'password']);

        $this->patchJson("/api/admin/users/{$member->id}", [
            'email' => 'member-update@example.test',
        ])->assertOk();

        $this->patchJson("/api/admin/users/{$member->id}", [
            'password' => 'only-letters-without-digits',
            'password_confirmation' => 'only-letters-without-digits',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_super_admin_can_deactivate_and_reactivate_a_user(): void
    {
        $member = User::factory()->create([
            'email' => 'status-member@example.test',
            'legacy_role' => 'member',
        ]);
        $oldRememberToken = $member->remember_token;
        $this->actingAs($this->superAdmin());

        $this->patchJson("/api/admin/users/{$member->id}", [
            'is_active' => false,
        ])
            ->assertOk()
            ->assertJsonPath('user.is_active', false);

        $member->refresh();

        $this->assertFalse($member->is_active);
        $this->assertFalse($member->isActive());
        $this->assertNotSame($oldRememberToken, $member->remember_token);

        $this->patchJson("/api/admin/users/{$member->id}", [
            'is_active' => true,
        ])
            ->assertOk()
            ->assertJsonPath('user.is_active', true);

        $member->refresh();

        $this->assertTrue($member->is_active);
        $this->assertTrue($member->isActive());
    }

    public function test_user_status_update_validates_boolean_and_protects_super_admins(): void
    {
        $member = User::factory()->create(['legacy_role' => 'member']);
        $superAdminTarget = $this->superAdmin();
        $this->actingAs($this->superAdmin());

        $this->patchJson("/api/admin/users/{$member->id}", [
            'is_active' => 'not-a-boolean',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['is_active']);

        $this->patchJson("/api/admin/users/{$superAdminTarget->id}", [
            'is_active' => false,
        ])->assertNotFound();

        $this->assertTrue($member->fresh()->isActive());
        $this->assertTrue($superAdminTarget->fresh()->isActive());
    }

    public function test_super_admin_can_delete_a_user_and_their_house_memberships(): void
    {
        $house = House::create(['code' => 'HOUSE-403', 'name' => 'Deleted User House']);
        $member = User::factory()->create([
            'email' => 'delete-me@example.test',
            'legacy_role' => 'member',
        ]);
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->putJson("/api/admin/houses/{$house->getKey()}/members/{$member->id}")
            ->assertOk();

        $this->assertDatabaseHas('house_user', [
            'house_id' => $house->getKey(),
            'user_id' => $member->id,
        ]);

        $this->deleteJson("/api/admin/users/{$member->id}")->assertNoContent();

        $this->assertDatabaseMissing('users', ['id' => $member->id]);
        $this->assertDatabaseMissing('house_user', ['user_id' => $member->id]);
    }

    public function test_super_admin_accounts_cannot_be_updated_or_deleted(): void
    {
        $target = $this->superAdmin();

        $this->actingAs($this->superAdmin());

        $this->patchJson("/api/admin/users/{$target->id}", [
            'name' => 'Compromised Super Admin',
        ])->assertNotFound();

        $this->deleteJson("/api/admin/users/{$target->id}")->assertNotFound();

        $this->assertDatabaseHas('users', [
            'id' => $target->id,
            'name' => $target->name,
            'legacy_role' => 'super_admin',
        ]);
    }

    public function test_guest_and_regular_members_cannot_manage_users(): void
    {
        $target = User::factory()->create([
            'email' => 'manageable@example.test',
            'legacy_role' => 'member',
        ]);

        $this->getJson('/api/admin/users')->assertUnauthorized();
        $this->postJson('/api/admin/users', [
            'name' => 'Blocked User',
            'email' => 'blocked@example.test',
            'password' => 'correct-horse-battery-staple-42',
            'password_confirmation' => 'correct-horse-battery-staple-42',
        ])->assertUnauthorized();
        $this->patchJson("/api/admin/users/{$target->id}", [
            'is_active' => false,
        ])->assertUnauthorized();
        $this->deleteJson("/api/admin/users/{$target->id}")->assertUnauthorized();

        $this->actingAs(User::factory()->create(['legacy_role' => 'member']));

        $this->getJson('/api/admin/users')->assertForbidden();
        $this->postJson('/api/admin/users', [
            'name' => 'Blocked User',
            'email' => 'blocked@example.test',
            'password' => 'correct-horse-battery-staple-42',
            'password_confirmation' => 'correct-horse-battery-staple-42',
        ])->assertForbidden();
        $this->patchJson("/api/admin/users/{$target->id}", [
            'is_active' => false,
        ])->assertForbidden();
        $this->deleteJson("/api/admin/users/{$target->id}")->assertForbidden();

        $this->assertDatabaseHas('users', [
            'id' => $target->id,
            'email' => 'manageable@example.test',
            'legacy_role' => 'member',
            'is_active' => true,
        ]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['legacy_role' => 'super_admin']);
    }
}
