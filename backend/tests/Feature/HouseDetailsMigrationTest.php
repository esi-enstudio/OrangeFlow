<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HouseDetailsMigrationTest extends TestCase
{
    public function test_existing_tenant_details_are_backfilled_and_preserved_on_rollback(): void
    {
        $connection = 'house_details_migration_test';
        $previousConnection = DB::getDefaultConnection();

        config([
            "database.connections.{$connection}" => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);

        DB::purge($connection);
        DB::setDefaultConnection($connection);

        try {
            Schema::create('tenants', function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('name');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->json('data')->nullable();
            });

            DB::table('tenants')->insert([
                [
                    'id' => 'house-1',
                    'name' => 'Existing House',
                    'is_active' => true,
                    'data' => json_encode(['code' => 'DIST-001', 'cluster' => 'North'], JSON_THROW_ON_ERROR),
                ],
                [
                    'id' => 'house-2',
                    'name' => 'Legacy House',
                    'is_active' => false,
                    'data' => json_encode([], JSON_THROW_ON_ERROR),
                ],
            ]);

            $migration = require database_path('migrations/2026_12_31_090537_add_house_details_to_tenants_table.php');
            $migration->up();

            $existingHouse = DB::table('tenants')->where('id', 'house-1')->first();
            $legacyHouse = DB::table('tenants')->where('id', 'house-2')->first();

            $this->assertSame('DIST-001', $existingHouse->code);
            $this->assertSame('North', $existingHouse->cluster);
            $this->assertStringStartsWith('LEGACY-', $legacyHouse->code);
            $this->assertNotSame($existingHouse->code, $legacyHouse->code);
            $this->assertFalse((bool) $legacyHouse->is_active);

            DB::table('tenants')->where('id', 'house-1')->update([
                'code' => 'DIST-002',
                'cluster' => 'South',
            ]);
            $migration->down();

            $this->assertFalse(Schema::hasColumn('tenants', 'code'));
            $data = json_decode(
                DB::table('tenants')->where('id', 'house-1')->value('data'),
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            $this->assertSame('DIST-002', $data['code']);
            $this->assertSame('South', $data['cluster']);
            $this->assertSame(2, DB::table('tenants')->count());
        } finally {
            DB::setDefaultConnection($previousConnection);
            DB::purge($connection);
        }
    }
}
