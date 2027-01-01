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
        Schema::table('subscription_orders', function (Blueprint $table) {
            $table->string('order_type', 20)->default('new')->after('status');
            $table->foreignId('renewal_subscription_id')
                ->nullable()
                ->after('order_type')
                ->constrained('subscriptions')
                ->restrictOnDelete();
            $table->index(['house_id', 'order_type'], 'subscription_orders_house_type_index');
            $table->index('renewal_subscription_id', 'subscription_orders_renewal_subscription_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscription_orders', function (Blueprint $table) {
            $table->dropForeign(['renewal_subscription_id']);
            $table->dropIndex('subscription_orders_house_type_index');
            $table->dropIndex('subscription_orders_renewal_subscription_index');
            $table->dropColumn(['order_type', 'renewal_subscription_id']);
        });
    }
};
