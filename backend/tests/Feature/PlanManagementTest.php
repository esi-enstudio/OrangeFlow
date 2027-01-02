<?php

namespace Tests\Feature;

use App\Models\Feature;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\User;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class PlanManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_super_admin_can_create_a_plan_with_prices_features_and_limits(): void
    {
        $superAdmin = $this->superAdmin();
        $featureId = $this->actingAs($superAdmin)
            ->postJson('/api/admin/features', [
                'name' => 'Employee Management',
                'slug' => 'employee-management',
                'description' => 'Manage employees',
                'sort_order' => 1,
            ])
            ->assertCreated()
            ->assertJsonPath('feature.slug', 'employee-management')
            ->assertJsonPath('feature.is_active', true)
            ->json('feature.id');

        $response = $this->actingAs($superAdmin)
            ->postJson('/api/admin/plans', [
                'name' => 'Starter Plan',
                'slug' => 'starter-plan',
                'description' => 'Best for small houses',
                'display_order' => 2,
                'is_popular' => true,
                'is_active' => true,
                'prices' => [
                    [
                        'billing_cycle' => 'monthly',
                        'price' => '1000',
                        'discount' => '100',
                        'duration_days' => 30,
                    ],
                    [
                        'billing_cycle' => 'yearly',
                        'price' => '10000.00',
                        'discount' => '0',
                        'duration_days' => 365,
                    ],
                ],
                'feature_ids' => [$featureId],
                'limits' => [
                    'max_employees' => 50,
                    'max_users' => 10,
                    'storage_limit_mb' => 1024,
                    'custom_limit' => null,
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('plan.name', 'Starter Plan')
            ->assertJsonPath('plan.slug', 'starter-plan')
            ->assertJsonPath('plan.description', 'Best for small houses')
            ->assertJsonPath('plan.display_order', 2)
            ->assertJsonPath('plan.is_popular', true)
            ->assertJsonPath('plan.is_active', true)
            ->assertJsonCount(2, 'plan.prices')
            ->assertJsonPath('plan.prices.0.billing_cycle', 'monthly')
            ->assertJsonPath('plan.prices.0.price', '1000.00')
            ->assertJsonPath('plan.prices.0.discount', '100.00')
            ->assertJsonPath('plan.prices.0.final_price', '900.00')
            ->assertJsonPath('plan.prices.0.duration_days', 30)
            ->assertJsonPath('plan.prices.0.version', 1)
            ->assertJsonPath('plan.prices.1.billing_cycle', 'yearly')
            ->assertJsonPath('plan.prices.1.final_price', '10000.00')
            ->assertJsonPath('plan.features.0.slug', 'employee-management')
            ->assertJsonPath('plan.limits.max_employees', 50)
            ->assertJsonPath('plan.limits.max_users', 10)
            ->assertJsonPath('plan.limits.storage_limit_mb', 1024)
            ->assertJsonPath('plan.limits.custom_limit', null);

        $planId = $response->json('plan.id');

        $this->assertDatabaseHas('plans', [
            'id' => $planId,
            'name' => 'Starter Plan',
            'slug' => 'starter-plan',
            'display_order' => 2,
            'is_popular' => true,
            'is_active' => true,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseCount('plan_prices', 2);
        $this->assertDatabaseHas('plan_prices', [
            'plan_id' => $planId,
            'billing_cycle' => 'monthly',
            'price' => 1000,
            'discount' => 100,
            'duration_days' => 30,
            'version' => 1,
            'is_current' => true,
        ]);
        $this->assertDatabaseHas('feature_plan', [
            'plan_id' => $planId,
            'feature_id' => $featureId,
        ]);
        $this->assertDatabaseCount('plan_limits', 4);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $superAdmin->id,
            'event' => 'plan.created',
            'auditable_type' => Plan::class,
            'auditable_id' => $planId,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $superAdmin->id,
            'event' => 'feature.created',
            'auditable_type' => Feature::class,
            'auditable_id' => $featureId,
        ]);
    }

    public function test_plan_payload_is_validated_for_types_uniqueness_and_business_rules(): void
    {
        $superAdmin = $this->superAdmin();
        $featureId = $this->actingAs($superAdmin)
            ->postJson('/api/admin/features', [
                'name' => 'Reports',
                'slug' => 'reports',
            ])
            ->assertCreated()
            ->json('feature.id');

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/plans', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'slug']);

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/plans', [
                'name' => str_repeat('a', 256),
                'slug' => 'Invalid Slug',
                'description' => 123,
                'display_order' => -1,
                'is_popular' => 'yes',
                'is_active' => 'yes',
                'prices' => [
                    [
                        'billing_cycle' => 'weekly',
                        'price' => '10.999',
                        'discount' => '-5',
                        'duration_days' => 0,
                    ],
                    [
                        'billing_cycle' => 'monthly',
                        'price' => '100',
                        'discount' => '150',
                        'duration_days' => 30,
                    ],
                    [
                        'billing_cycle' => 'monthly',
                        'price' => '100',
                        'discount' => '0',
                        'duration_days' => 30,
                    ],
                ],
                'feature_ids' => [99999],
                'limits' => [
                    'Bad-Key' => 10,
                    'max_users' => -1,
                    'max_employees' => 'many',
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'name',
                'slug',
                'description',
                'display_order',
                'is_popular',
                'is_active',
                'prices.0.billing_cycle',
                'prices.0.price',
                'prices.0.discount',
                'prices.0.duration_days',
                'prices.1.discount',
                'prices.2.billing_cycle',
                'feature_ids.0',
                'limits.Bad-Key',
                'limits.max_users',
                'limits.max_employees',
            ]);

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/plans', [
                'name' => 'Valid Plan',
                'slug' => 'valid-plan',
                'feature_ids' => [$featureId],
                'limits' => ['max_employees' => '10'],
            ])
            ->assertCreated()
            ->assertJsonPath('plan.limits.max_employees', 10);
    }

    public function test_plan_slug_must_be_unique_on_create_and_update(): void
    {
        $superAdmin = $this->superAdmin();
        $this->actingAs($superAdmin);

        $planId = $this->postJson('/api/admin/plans', [
            'name' => 'First Plan',
            'slug' => 'shared-slug',
        ])->assertCreated()->json('plan.id');

        $otherPlanId = $this->postJson('/api/admin/plans', [
            'name' => 'Second Plan',
            'slug' => 'other-slug',
        ])->assertCreated()->json('plan.id');

        $this->postJson('/api/admin/plans', [
            'name' => 'Duplicate Plan',
            'slug' => 'shared-slug',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['slug']);

        $this->patchJson("/api/admin/plans/{$otherPlanId}", [
            'slug' => 'shared-slug',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['slug']);

        $this->patchJson("/api/admin/plans/{$planId}", [
            'slug' => 'shared-slug',
            'name' => 'Renamed First Plan',
        ])
            ->assertOk()
            ->assertJsonPath('plan.name', 'Renamed First Plan')
            ->assertJsonPath('plan.slug', 'shared-slug');
    }

    public function test_updating_a_plan_preserves_immutable_price_history(): void
    {
        $superAdmin = $this->superAdmin();
        $this->actingAs($superAdmin);

        $planId = $this->postJson('/api/admin/plans', [
            'name' => 'Growth Plan',
            'slug' => 'growth-plan',
            'prices' => [
                [
                    'billing_cycle' => 'monthly',
                    'price' => '1000.00',
                    'discount' => '100.00',
                    'duration_days' => 30,
                ],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('plan.prices.0.id', fn ($id) => is_int($id))
            ->json('plan.id');

        $originalPriceId = (int) $this->actingAs($superAdmin)
            ->getJson("/api/admin/plans/{$planId}")
            ->assertOk()
            ->json('plan.prices.0.id');

        $this->actingAs($superAdmin)
            ->patchJson("/api/admin/plans/{$planId}", [
                'name' => 'Growth Plan Updated',
                'prices' => [
                    [
                        'billing_cycle' => 'monthly',
                        'price' => '1000.00',
                        'discount' => '100.00',
                        'duration_days' => 30,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('plan.prices.0.id', $originalPriceId)
            ->assertJsonPath('plan.prices.0.version', 1);

        $this->assertDatabaseCount('plan_prices', 1);

        $this->actingAs($superAdmin)
            ->patchJson("/api/admin/plans/{$planId}", [
                'prices' => [
                    [
                        'billing_cycle' => 'monthly',
                        'price' => '1200.00',
                        'discount' => '50.00',
                        'duration_days' => 30,
                    ],
                    [
                        'billing_cycle' => 'yearly',
                        'price' => '12000.00',
                        'discount' => '200.00',
                        'duration_days' => 365,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonCount(2, 'plan.prices')
            ->assertJsonPath('plan.prices.0.billing_cycle', 'monthly')
            ->assertJsonPath('plan.prices.0.price', '1200.00')
            ->assertJsonPath('plan.prices.0.discount', '50.00')
            ->assertJsonPath('plan.prices.0.final_price', '1150.00')
            ->assertJsonPath('plan.prices.0.version', 2)
            ->assertJsonPath('plan.prices.1.billing_cycle', 'yearly')
            ->assertJsonPath('plan.prices.1.version', 1);

        $originalPrice = PlanPrice::query()->findOrFail($originalPriceId);
        $this->assertSame('1000.00', $originalPrice->price);
        $this->assertSame('100.00', $originalPrice->discount);
        $this->assertSame(30, $originalPrice->duration_days);
        $this->assertSame(1, $originalPrice->version);
        $this->assertFalse($originalPrice->is_current);
        $this->assertDatabaseCount('plan_prices', 3);

        $this->expectException(LogicException::class);
        $originalPrice->price = '999.00';
        $originalPrice->save();
    }

    public function test_normalized_price_values_do_not_create_duplicate_versions_and_prices_cannot_be_deleted(): void
    {
        $superAdmin = $this->superAdmin();
        $this->actingAs($superAdmin);

        $planId = $this->postJson('/api/admin/plans', [
            'name' => 'Stable Price Plan',
            'slug' => 'stable-price-plan',
            'prices' => [
                [
                    'billing_cycle' => 'monthly',
                    'price' => '1500',
                    'discount' => '0',
                    'duration_days' => 30,
                ],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('plan.prices.0.price', '1500.00')
            ->assertJsonPath('plan.prices.0.version', 1)
            ->json('plan.id');

        $priceId = (int) $this->getJson("/api/admin/plans/{$planId}")
            ->assertOk()
            ->json('plan.prices.0.id');

        $this->patchJson("/api/admin/plans/{$planId}", [
            'prices' => [
                [
                    'billing_cycle' => 'monthly',
                    'price' => '1500.00',
                    'discount' => '0.00',
                    'duration_days' => 30,
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('plan.prices.0.id', $priceId)
            ->assertJsonPath('plan.prices.0.version', 1);

        $this->assertDatabaseCount('plan_prices', 1);

        $price = PlanPrice::query()->findOrFail($priceId);

        $this->expectException(LogicException::class);
        $price->delete();
    }

    public function test_updating_a_plan_replaces_current_billing_cycles_feature_assignment_and_limits(): void
    {
        $superAdmin = $this->superAdmin();
        $this->actingAs($superAdmin);

        $firstFeatureId = $this->postJson('/api/admin/features', [
            'name' => 'Employee Management',
            'slug' => 'employee-management',
        ])->assertCreated()->json('feature.id');
        $secondFeatureId = $this->postJson('/api/admin/features', [
            'name' => 'Inventory Management',
            'slug' => 'inventory-management',
        ])->assertCreated()->json('feature.id');

        $planId = $this->postJson('/api/admin/plans', [
            'name' => 'Manageable Plan',
            'slug' => 'manageable-plan',
            'prices' => [
                [
                    'billing_cycle' => 'monthly',
                    'price' => '500.00',
                    'discount' => '0.00',
                    'duration_days' => 30,
                ],
                [
                    'billing_cycle' => 'quarterly',
                    'price' => '1400.00',
                    'discount' => '0.00',
                    'duration_days' => 90,
                ],
            ],
            'feature_ids' => [$firstFeatureId],
            'limits' => ['max_employees' => 20, 'max_users' => 5],
        ])->assertCreated()->json('plan.id');

        $this->patchJson("/api/admin/plans/{$planId}", [
            'feature_ids' => [$secondFeatureId],
            'limits' => ['max_employees' => 100, 'storage_limit_mb' => 2048],
            'prices' => [
                [
                    'billing_cycle' => 'yearly',
                    'price' => '5000.00',
                    'discount' => '500.00',
                    'duration_days' => 365,
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonCount(1, 'plan.prices')
            ->assertJsonPath('plan.prices.0.billing_cycle', 'yearly')
            ->assertJsonPath('plan.prices.0.version', 1)
            ->assertJsonCount(1, 'plan.features')
            ->assertJsonPath('plan.features.0.slug', 'inventory-management')
            ->assertJsonPath('plan.limits.max_employees', 100)
            ->assertJsonPath('plan.limits.storage_limit_mb', 2048)
            ->assertJsonMissingPath('plan.limits.max_users');

        $this->assertDatabaseHas('feature_plan', [
            'plan_id' => $planId,
            'feature_id' => $secondFeatureId,
        ]);
        $this->assertDatabaseMissing('feature_plan', [
            'plan_id' => $planId,
            'feature_id' => $firstFeatureId,
        ]);
        $this->assertDatabaseMissing('plan_limits', [
            'plan_id' => $planId,
            'key' => 'max_users',
        ]);
        $this->assertDatabaseHas('plan_limits', [
            'plan_id' => $planId,
            'key' => 'storage_limit_mb',
            'value' => 2048,
        ]);
        $this->assertDatabaseHas('plan_prices', [
            'plan_id' => $planId,
            'billing_cycle' => 'monthly',
            'version' => 1,
            'is_current' => false,
        ]);
        $this->assertDatabaseHas('plan_prices', [
            'plan_id' => $planId,
            'billing_cycle' => 'quarterly',
            'version' => 1,
            'is_current' => false,
        ]);
        $this->assertDatabaseHas('plan_prices', [
            'plan_id' => $planId,
            'billing_cycle' => 'yearly',
            'version' => 1,
            'is_current' => true,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'event' => 'plan.updated',
            'auditable_type' => Plan::class,
            'auditable_id' => $planId,
        ]);
    }

    public function test_plan_is_archived_through_soft_delete_only_after_deactivation(): void
    {
        $superAdmin = $this->superAdmin();
        $this->actingAs($superAdmin);

        $planId = $this->postJson('/api/admin/plans', [
            'name' => 'Archivable Plan',
            'slug' => 'archivable-plan',
            'is_active' => true,
        ])->assertCreated()->json('plan.id');

        $this->deleteJson("/api/admin/plans/{$planId}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['is_active']);

        $this->assertDatabaseHas('plans', [
            'id' => $planId,
            'deleted_at' => null,
        ]);

        $this->patchJson("/api/admin/plans/{$planId}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('plan.is_active', false);

        $this->deleteJson("/api/admin/plans/{$planId}")->assertNoContent();

        $this->assertSoftDeleted('plans', ['id' => $planId]);
        $this->assertDatabaseHas('plans', [
            'id' => $planId,
            'is_active' => false,
        ]);
        $this->getJson('/api/admin/plans')
            ->assertOk()
            ->assertJsonCount(0, 'plans');
        $this->getJson("/api/admin/plans/{$planId}")->assertNotFound();
        $this->assertDatabaseHas('activity_logs', [
            'event' => 'plan.archived',
            'auditable_type' => Plan::class,
            'auditable_id' => $planId,
        ]);
    }

    public function test_admin_plan_and_feature_endpoints_are_restricted_to_super_admin(): void
    {
        $this->postJson('/api/admin/plans', [
            'name' => 'Guest Plan',
            'slug' => 'guest-plan',
        ])->assertUnauthorized();

        $this->getJson('/api/admin/plans')->assertUnauthorized();
        $this->getJson('/api/admin/features')->assertUnauthorized();

        $member = $this->member();
        $this->actingAs($member);

        $this->getJson('/api/admin/plans')->assertForbidden();
        $this->postJson('/api/admin/plans', [
            'name' => 'Member Plan',
            'slug' => 'member-plan',
        ])->assertForbidden();
        $this->getJson('/api/admin/features')->assertForbidden();
        $this->postJson('/api/admin/features', [
            'name' => 'Member Feature',
            'slug' => 'member-feature',
        ])->assertForbidden();
    }

    public function test_feature_catalog_validates_unique_names_and_slugs_and_is_idempotently_seeded(): void
    {
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/features', [
                'name' => 'Live Location',
                'slug' => 'live-location',
            ])
            ->assertCreated();

        $this->actingAs($superAdmin)
            ->postJson('/api/admin/features', [
                'name' => 'Live Location',
                'slug' => 'live-location',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'slug']);

        $this->actingAs($superAdmin)
            ->getJson('/api/admin/features')
            ->assertOk()
            ->assertJsonPath('features.0.slug', 'live-location');

        $this->assertSame(1, DB::table('features')->count());

        $this->seed(FeatureSeeder::class);
        $this->seed(FeatureSeeder::class);

        $this->assertDatabaseCount('features', 6);
        foreach ([
            'employee-management',
            'inventory-management',
            'commission-management',
            'otp-monitor',
            'reports',
            'live-location',
        ] as $slug) {
            $this->assertDatabaseHas('features', ['slug' => $slug]);
        }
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
