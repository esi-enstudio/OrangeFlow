<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE activity_logs ALTER COLUMN auditable_id TYPE varchar(64) USING auditable_id::text');
        } else {
            Schema::table('activity_logs', function (Blueprint $table): void {
                $table->string('auditable_id', 64)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE activity_logs ALTER COLUMN auditable_id TYPE bigint USING auditable_id::bigint');
        } else {
            Schema::table('activity_logs', function (Blueprint $table): void {
                $table->unsignedBigInteger('auditable_id')->nullable()->change();
            });
        }
    }
};
