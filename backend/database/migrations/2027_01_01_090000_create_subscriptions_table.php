<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->string('house_id');
            $table->foreign('house_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreignId('subscription_order_id')->nullable()->unique()->constrained('subscription_orders')->restrictOnDelete();
            $table->foreignId('plan_id')->constrained('plans')->restrictOnDelete();
            $table->foreignId('plan_price_id')->nullable()->constrained('plan_prices')->restrictOnDelete();
            $table->string('status', 20)->default('pending');
            $table->string('billing_cycle', 20);
            $table->unsignedInteger('duration_days');
            $table->string('currency', 3)->default('BDT');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->json('plan_snapshot');
            $table->json('price_snapshot');
            $table->timestamps();

            $table->index(['house_id', 'status']);
            $table->index(['status', 'end_date']);
            $table->index('plan_id');
        });

        // Enforce the "one active subscription per House" invariant at the database level.
        DB::statement(
            "CREATE UNIQUE INDEX subscriptions_one_active_per_house ON subscriptions (house_id) WHERE status = 'active'",
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};
