<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id']);
            $table->dropIndex(['tenant_id']);
            $table->renameColumn('tenant_id', 'legacy_tenant_id');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->index('legacy_tenant_id', 'users_legacy_tenant_id_index');
            $table->foreign('legacy_tenant_id')
                ->references('id')
                ->on('tenants')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign(['legacy_tenant_id']);
            $table->dropIndex(['legacy_tenant_id']);
            $table->renameColumn('legacy_tenant_id', 'tenant_id');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->index('tenant_id', 'users_tenant_id_index');
            $table->foreign('tenant_id')
                ->references('id')
                ->on('tenants')
                ->restrictOnDelete();
        });
    }
};
