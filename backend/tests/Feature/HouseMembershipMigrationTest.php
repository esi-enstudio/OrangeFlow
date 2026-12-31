<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HouseMembershipMigrationTest extends TestCase
{
    public function test_legacy_house_membership_backfill_is_idempotent(): void
    {
        $connection = 'house_membership_migration_test';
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
            });

            Schema::create('users', function (Blueprint $table): void {
                $table->id();
                $table->string('tenant_id')->nullable();
                $table->string('role')->default('member');
            });

            Schema::create('roles', function (Blueprint $table): void {
                $table->id();
                $table->string('house_id')->nullable();
                $table->string('name');
                $table->string('guard_name');
                $table->timestamps();
                $table->unique(['house_id', 'name', 'guard_name']);
            });

            Schema::create('house_user', function (Blueprint $table): void {
                $table->string('house_id');
                $table->unsignedBigInteger('role_id');
                $table->unsignedBigInteger('user_id');
                $table->string('model_type');
                $table->primary(['house_id', 'role_id', 'user_id', 'model_type']);
            });

            DB::table('tenants')->insert(['id' => 'house-1']);
            DB::table('users')->insert([
                'id' => 1,
                'tenant_id' => 'house-1',
                'role' => 'member',
            ]);

            $migration = require database_path('migrations/2026_12_31_084300_backfill_house_user_memberships.php');
            $migration->up();
            $migration->up();

            $this->assertDatabaseHas('house_user', [
                'user_id' => 1,
                'house_id' => 'house-1',
                'role_id' => 1,
                'model_type' => 'App\\Models\\User',
            ], $connection);
            $this->assertSame(1, DB::table('house_user')->count());
        } finally {
            DB::setDefaultConnection($previousConnection);
            DB::purge($connection);
        }
    }
}
