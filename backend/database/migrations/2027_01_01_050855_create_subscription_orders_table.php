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
        Schema::create('subscription_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number', 40)->unique();
            $table->string('house_id');
            $table->foreign('house_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('plan_id')->constrained('plans')->restrictOnDelete();
            $table->foreignId('plan_price_id')->constrained('plan_prices')->restrictOnDelete();
            $table->foreignId('coupon_id')->nullable()->constrained('coupons')->nullOnDelete();
            $table->string('status', 20)->default('pending_payment');
            $table->string('billing_cycle', 20);
            $table->unsignedInteger('duration_days');
            $table->string('currency', 3)->default('BDT');
            $table->decimal('plan_price', 12, 2);
            $table->decimal('plan_discount', 12, 2)->default(0);
            $table->decimal('subtotal', 12, 2);
            $table->string('coupon_code', 64)->nullable();
            $table->decimal('coupon_discount', 12, 2)->default(0);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2);
            $table->json('plan_snapshot');
            $table->json('pricing_snapshot');
            $table->timestamps();

            $table->index(['house_id', 'status']);
            $table->index(['plan_id', 'status']);
            $table->index('coupon_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscription_orders');
    }
};
