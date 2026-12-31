<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $morphKey = (string) config('permission.column_names.model_morph_key', 'user_id');
        $rolePivotTable = (string) config('permission.table_names.model_has_roles', 'house_user');
        $permissionPivotTable = (string) config('permission.table_names.model_has_permissions', 'model_has_permissions');

        Schema::table($rolePivotTable, function (Blueprint $table) use ($morphKey): void {
            $table->foreign($morphKey)
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
        });

        Schema::table($permissionPivotTable, function (Blueprint $table) use ($morphKey): void {
            $table->foreign($morphKey)
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        $morphKey = (string) config('permission.column_names.model_morph_key', 'user_id');
        $rolePivotTable = (string) config('permission.table_names.model_has_roles', 'house_user');
        $permissionPivotTable = (string) config('permission.table_names.model_has_permissions', 'model_has_permissions');

        Schema::table($rolePivotTable, function (Blueprint $table) use ($morphKey): void {
            $table->dropForeign([$morphKey]);
        });

        Schema::table($permissionPivotTable, function (Blueprint $table) use ($morphKey): void {
            $table->dropForeign([$morphKey]);
        });
    }
};
