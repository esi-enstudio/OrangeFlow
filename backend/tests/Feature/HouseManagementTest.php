<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HouseManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_super_admin_can_list_houses_without_exposing_internal_tenant_data(): void
    {
        $house = House::create(['code' => 'HOUSE-001', 'name' => 'Central House']);

        $this->actingAs($this->superAdmin())
            ->getJson('/api/admin/houses')
            ->assertOk()
            ->assertJsonPath('houses.0.id', $house->getKey())
            ->assertJsonPath('houses.0.name', 'Central House')
            ->assertJsonMissingPath('houses.0.data');
    }

    public function test_super_admin_can_create_a_house_with_business_details(): void
    {
        $this->actingAs($this->superAdmin())
            ->postJson('/api/admin/houses', [
                'cluster' => 'North',
                'region' => 'Rangpur',
                'wh_region' => 'Dinajpur',
                'code' => 'HOUSE-001',
                'name' => 'Central House',
                'district' => 'Dinajpur',
                'email' => 'house@example.test',
                'address' => 'Main road',
                'lifting_date' => '2026-01-15',
                'latitude' => 25.627,
                'longitude' => 88.633,
                'bts_id' => 'BTS-001',
            ])
            ->assertCreated()
            ->assertJsonPath('house.code', 'HOUSE-001')
            ->assertJsonPath('house.name', 'Central House')
            ->assertJsonPath('house.is_active', true)
            ->assertJsonMissingPath('house.data');

        $this->assertDatabaseHas('tenants', [
            'code' => 'HOUSE-001',
            'name' => 'Central House',
            'cluster' => 'North',
            'bts_id' => 'BTS-001',
        ]);
    }

    public function test_super_admin_can_show_and_update_a_house(): void
    {
        $house = House::create([
            'name' => 'Central House',
            'code' => 'HOUSE-001',
        ]);

        $this->actingAs($this->superAdmin())
            ->getJson("/api/admin/houses/{$house->getKey()}")
            ->assertOk()
            ->assertJsonPath('house.code', 'HOUSE-001')
            ->assertJsonPath('house.name', 'Central House');

        $this->patchJson("/api/admin/houses/{$house->getKey()}", [
            'code' => 'HOUSE-001',
            'name' => 'Updated House',
            'is_active' => false,
        ])
            ->assertOk()
            ->assertJsonPath('house.name', 'Updated House')
            ->assertJsonPath('house.is_active', false);

        $this->assertDatabaseHas('tenants', [
            'id' => $house->getKey(),
            'name' => 'Updated House',
            'is_active' => false,
        ]);
    }

    public function test_duplicate_house_codes_are_rejected_for_create_and_update(): void
    {
        House::create(['name' => 'First House', 'code' => 'HOUSE-001']);
        $otherHouse = House::create(['name' => 'Second House', 'code' => 'HOUSE-002']);
        $this->actingAs($this->superAdmin());

        $this->postJson('/api/admin/houses', [
            'code' => 'HOUSE-001',
            'name' => 'Duplicate House',
        ])->assertUnprocessable()->assertJsonValidationErrors(['code']);

        $this->patchJson("/api/admin/houses/{$otherHouse->getKey()}", [
            'code' => 'HOUSE-001',
        ])->assertUnprocessable()->assertJsonValidationErrors(['code']);
    }

    public function test_house_creation_validates_required_and_optional_fields(): void
    {
        $this->actingAs($this->superAdmin());

        $this->postJson('/api/admin/houses', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code', 'name']);

        $this->postJson('/api/admin/houses', [
            'code' => 'HOUSE-003',
            'name' => 'Invalid Coordinates',
            'email' => 'not-an-email',
            'lifting_date' => 'not-a-date',
            'latitude' => 91,
            'longitude' => -181,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'lifting_date', 'latitude', 'longitude']);
    }

    public function test_house_fields_are_validated_by_type_and_format_on_create_and_update(): void
    {
        $house = House::create(['name' => 'Existing House', 'code' => 'HOUSE-005']);
        $this->actingAs($this->superAdmin());

        $this->postJson('/api/admin/houses', [
            'code' => ['HOUSE-006'],
            'name' => 'Invalid Field Types',
            'cluster' => ['North'],
            'region' => 123,
            'wh_region' => false,
            'district' => ['Dinajpur'],
            'email' => ['house@example.test'],
            'address' => 123,
            'lifting_date' => '15/01/2026',
            'latitude' => 'not-a-number',
            'longitude' => true,
            'bts_id' => 123,
            'is_active' => 'yes',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'code',
                'cluster',
                'region',
                'wh_region',
                'district',
                'email',
                'address',
                'lifting_date',
                'latitude',
                'longitude',
                'bts_id',
                'is_active',
            ]);

        $this->postJson('/api/admin/houses', [
            'code' => 'HOUSE-007',
            'name' => 'Too Long Fields',
            'cluster' => str_repeat('a', 256),
            'email' => str_repeat('a', 250).'@example.test',
            'address' => str_repeat('a', 5001),
            'latitude' => '90.0000001',
            'longitude' => '-180.0000001',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'cluster',
                'email',
                'address',
                'latitude',
                'longitude',
            ]);

        $this->patchJson("/api/admin/houses/{$house->getKey()}", [
            'name' => 123,
            'email' => ['updated@example.test'],
            'lifting_date' => '2026-02-30',
            'latitude' => 'north',
            'longitude' => false,
            'is_active' => 'yes',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'name',
                'email',
                'lifting_date',
                'latitude',
                'longitude',
                'is_active',
            ]);
    }

    public function test_guest_and_regular_member_cannot_manage_houses(): void
    {
        $this->getJson('/api/admin/houses')->assertUnauthorized();

        $member = $this->member();
        $this->actingAs($member);

        $this->getJson('/api/admin/houses')->assertForbidden();
        $this->postJson('/api/admin/houses', [
            'code' => 'HOUSE-004',
            'name' => 'Forbidden House',
        ])->assertForbidden();
    }

    public function test_house_membership_can_be_added_and_removed_without_affecting_other_houses(): void
    {
        $firstHouse = House::create(['code' => 'HOUSE-101', 'name' => 'First House']);
        $secondHouse = House::create(['code' => 'HOUSE-102', 'name' => 'Second House']);
        $member = $this->member();
        $this->actingAs($this->superAdmin());

        $this->putJson("/api/admin/houses/{$firstHouse->getKey()}/members/{$member->id}")
            ->assertOk()
            ->assertJsonPath('member.roles', ['member']);
        $this->putJson("/api/admin/houses/{$secondHouse->getKey()}/members/{$member->id}")
            ->assertOk();

        $this->getJson("/api/admin/houses/{$firstHouse->getKey()}/members")
            ->assertOk()
            ->assertJsonCount(1, 'members')
            ->assertJsonPath('members.0.id', $member->id);

        $this->deleteJson("/api/admin/houses/{$firstHouse->getKey()}/members/{$member->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('house_user', [
            'user_id' => $member->id,
            'house_id' => $firstHouse->getKey(),
            'model_type' => User::class,
        ]);
        $this->assertDatabaseHas('house_user', [
            'user_id' => $member->id,
            'house_id' => $secondHouse->getKey(),
            'model_type' => User::class,
        ]);
        $this->assertModelExists($member);
    }

    public function test_house_membership_rejects_an_unknown_user_id(): void
    {
        $house = House::create(['code' => 'HOUSE-103', 'name' => 'Assigned House']);

        $this->actingAs($this->superAdmin())
            ->putJson("/api/admin/houses/{$house->getKey()}/members/999999")
            ->assertNotFound();

        $this->assertDatabaseCount('house_user', 0);
    }

    public function test_super_admin_cannot_be_assigned_as_a_house_member(): void
    {
        $house = House::create(['code' => 'HOUSE-104', 'name' => 'Assigned House']);
        $superAdmin = $this->superAdmin();

        $this->actingAs($this->superAdmin())
            ->putJson("/api/admin/houses/{$house->getKey()}/members/{$superAdmin->id}")
            ->assertForbidden();

        $this->assertDatabaseCount('house_user', 0);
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
