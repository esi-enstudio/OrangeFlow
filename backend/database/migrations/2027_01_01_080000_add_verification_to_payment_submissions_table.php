<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('payment_submissions', function (Blueprint $table) {
            $table->unsignedBigInteger('verified_by')->nullable()->after('user_id');
            $table->timestamp('verified_at')->nullable()->after('verified_by');
            $table->text('rejection_reason')->nullable()->after('verified_at');

            $table->index('verified_by');
            $table->index(['status', 'verified_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payment_submissions', function (Blueprint $table) {
            $table->dropIndex(['verified_by']);
            $table->dropIndex(['status', 'verified_at']);
            $table->dropColumn(['verified_by', 'verified_at', 'rejection_reason']);
        });
    }
};
