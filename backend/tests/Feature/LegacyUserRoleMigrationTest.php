<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LegacyUserRoleMigrationTest extends TestCase
{
    public function test_legacy_user_roles_are_preserved_when_the_role_column_is_renamed(): void
    {
        $connection = 'legacy_role_migration_test';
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
            Schema::create('users', function (Blueprint $table): void {
                $table->id();
                $table->string('role')->default('member')->index();
            });

            DB::table('users')->insert([
                ['id' => 1, 'role' => 'member'],
                ['id' => 2, 'role' => 'super_admin'],
            ]);

            $migration = require database_path('migrations/2026_12_31_085959_preserve_legacy_user_roles.php');
            $migration->up();

            $this->assertFalse(Schema::hasColumn('users', 'role'));
            $this->assertSame('member', DB::table('users')->where('id', 1)->value('legacy_role'));
            $this->assertSame('super_admin', DB::table('users')->where('id', 2)->value('legacy_role'));

            $migration->down();

            $this->assertTrue(Schema::hasColumn('users', 'role'));
            $this->assertSame('member', DB::table('users')->where('id', 1)->value('role'));
            $this->assertSame('super_admin', DB::table('users')->where('id', 2)->value('role'));
        } finally {
            DB::setDefaultConnection($previousConnection);
            DB::purge($connection);
        }
    }
}
