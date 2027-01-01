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
        Schema::create('subscription_renewals', function (Blueprint $table) {
            $table->id();
            $table->string('house_id');
            $table->foreign('house_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained('subscriptions')->restrictOnDelete();
            $table->foreignId('subscription_order_id')->unique()->constrained('subscription_orders')->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained('payment_submissions')->restrictOnDelete();
            $table->string('renewal_type', 20);
            $table->string('previous_status', 20);
            $table->date('previous_start_date')->nullable();
            $table->date('previous_end_date')->nullable();
            $table->date('new_start_date');
            $table->date('new_end_date');
            $table->unsignedInteger('duration_days');
            $table->string('billing_cycle', 20);
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('BDT');
            $table->json('plan_snapshot');
            $table->json('price_snapshot');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at');
            $table->timestamps();

            $table->index(['house_id', 'approved_at']);
            $table->index(['subscription_id', 'approved_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscription_renewals');
    }
};
