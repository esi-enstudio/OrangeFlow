<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('subscription_orders', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable()->after('total_amount');

            $table->index(['status', 'expires_at'], 'subscription_orders_status_expires_at_index');
        });

        $expiryHours = max(1, (int) config('billing.order_expiry_hours', 24));

        DB::table('subscription_orders')
            ->orderBy('id')
            ->chunkById(100, function ($orders) use ($expiryHours): void {
                foreach ($orders as $order) {
                    $status = $order->status === 'pending' ? 'pending_payment' : $order->status;
                    $expiresAt = $order->expires_at;

                    if (
                        $expiresAt === null
                        && in_array($status, ['pending_payment', 'payment_submitted'], true)
                        && $order->created_at !== null
                    ) {
                        $expiresAt = Carbon::parse($order->created_at)->addHours($expiryHours);
                    }

                    DB::table('subscription_orders')
                        ->where('id', $order->id)
                        ->update([
                            'status' => $status,
                            'expires_at' => $expiresAt,
                        ]);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('subscription_orders')
            ->whereIn('status', ['pending_payment', 'payment_submitted'])
            ->update(['status' => 'pending']);

        Schema::table('subscription_orders', function (Blueprint $table) {
            $table->dropIndex('subscription_orders_status_expires_at_index');
            $table->dropColumn('expires_at');
        });
    }
};
