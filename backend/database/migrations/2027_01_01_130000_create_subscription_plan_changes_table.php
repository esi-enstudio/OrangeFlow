<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plan_changes', function (Blueprint $table) {
            $table->id();
            $table->string('house_id');
            $table->foreign('house_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained('subscriptions')->restrictOnDelete();
            $table->foreignId('subscription_order_id')->nullable()->unique()->constrained('subscription_orders')->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained('payment_submissions')->restrictOnDelete();

            $table->string('change_type', 20);
            $table->string('status', 20);

            $table->foreignId('old_plan_id')->constrained('plans')->restrictOnDelete();
            $table->json('old_plan_snapshot');
            $table->json('old_price_snapshot');
            $table->foreignId('new_plan_id')->constrained('plans')->restrictOnDelete();
            $table->json('new_plan_snapshot');
            $table->json('new_price_snapshot');

            $table->string('old_billing_cycle', 20);
            $table->string('new_billing_cycle', 20);
            $table->unsignedInteger('old_duration_days');
            $table->unsignedInteger('new_duration_days');
            $table->date('effective_date')->nullable();

            $table->decimal('credit_amount', 12, 2)->default('0.00');
            $table->decimal('charge_amount', 12, 2)->default('0.00');
            $table->string('currency', 3)->default('BDT');
            $table->text('reason')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['house_id', 'status']);
            $table->index(['subscription_id', 'created_at']);
            $table->index(['status', 'effective_date']);
        });

        DB::statement(
            "CREATE UNIQUE INDEX subscriptions_one_scheduled_downgrade ON subscription_plan_changes (subscription_id) WHERE change_type = 'downgrade' AND status = 'scheduled'",
        );

        Schema::table('subscription_orders', function (Blueprint $table) {
            $table->foreignId('plan_change_id')->nullable();
        });

        Schema::table('subscription_orders', function (Blueprint $table) {
            $table->foreign('plan_change_id')
                ->references('id')
                ->on('subscription_plan_changes')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('subscription_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_change_id');
        });

        Schema::dropIfExists('subscription_plan_changes');
    }
};
