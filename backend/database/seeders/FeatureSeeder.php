<?php

namespace Database\Seeders;

use App\Models\Feature;
use Illuminate\Database\Seeder;

class FeatureSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $features = [
            [
                'name' => 'Employee Management',
                'slug' => 'employee-management',
                'description' => 'Manage employees and their assignments.',
                'sort_order' => 1,
            ],
            [
                'name' => 'Inventory Management',
                'slug' => 'inventory-management',
                'description' => 'Track stock and inventory movements.',
                'sort_order' => 2,
            ],
            [
                'name' => 'Commission Management',
                'slug' => 'commission-management',
                'description' => 'Configure and calculate commissions.',
                'sort_order' => 3,
            ],
            [
                'name' => 'OTP Monitor',
                'slug' => 'otp-monitor',
                'description' => 'Monitor one-time password delivery.',
                'sort_order' => 4,
            ],
            [
                'name' => 'Reports',
                'slug' => 'reports',
                'description' => 'Access operational reports.',
                'sort_order' => 5,
            ],
            [
                'name' => 'Live Location',
                'slug' => 'live-location',
                'description' => 'View live employee locations.',
                'sort_order' => 6,
            ],
        ];

        foreach ($features as $feature) {
            Feature::query()->updateOrCreate(
                ['slug' => $feature['slug']],
                [...$feature, 'is_active' => true],
            );
        }
    }
}
