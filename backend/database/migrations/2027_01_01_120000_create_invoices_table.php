<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number', 40)->unique();
            $table->string('house_id');
            $table->foreign('house_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->restrictOnDelete();
            $table->foreignId('subscription_order_id')->nullable()->constrained('subscription_orders')->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->unique()->constrained('payment_submissions')->restrictOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained('plans')->restrictOnDelete();
            $table->foreignId('plan_price_id')->nullable()->constrained('plan_prices')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('issued');
            $table->string('currency', 3)->default('BDT');
            $table->decimal('subtotal', 12, 2);
            $table->decimal('discount', 12, 2)->default('0.00');
            $table->decimal('tax', 12, 2)->default('0.00');
            $table->decimal('total', 12, 2);
            $table->decimal('paid_amount', 12, 2);
            $table->date('billing_period_start')->nullable();
            $table->date('billing_period_end')->nullable();
            $table->date('payment_date');
            $table->string('transaction_id', 100);
            $table->string('distributor_name', 255)->default('OrangeFlow');
            $table->json('house_snapshot');
            $table->json('plan_snapshot');
            $table->json('pricing_snapshot');
            $table->json('payment_method_snapshot');
            $table->timestamp('issued_at');
            $table->timestamps();

            $table->index(['house_id', 'issued_at']);
            $table->index(['status', 'issued_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
