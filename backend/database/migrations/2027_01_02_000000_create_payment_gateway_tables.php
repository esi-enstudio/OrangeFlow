<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_gateways', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 50)->unique();
            $table->string('driver', 50);
            $table->string('merchant_id', 100)->nullable();
            $table->text('credentials');
            $table->string('mode', 20)->default('sandbox');
            $table->boolean('is_active')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });

        Schema::table('payment_submissions', function (Blueprint $table) {
            $table->string('channel', 20)->default('manual')->after('payment_method_id');
            $table->foreignId('payment_gateway_id')
                ->nullable()
                ->after('channel')
                ->constrained('payment_gateways')
                ->restrictOnDelete();
        });

        Schema::table('payment_submissions', function (Blueprint $table) {
            $table->foreignId('payment_method_id')->nullable()->change();
            $table->index(['house_id', 'channel']);
        });

        Schema::create('gateway_checkouts', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 50)->unique();
            $table->string('house_id');
            $table->foreign('house_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreignId('subscription_order_id')->constrained('subscription_orders')->restrictOnDelete();
            $table->foreignId('payment_gateway_id')->constrained('payment_gateways')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('BDT');
            $table->string('status', 20)->default('pending');
            $table->string('gateway_session_id', 100)->nullable();
            $table->string('gateway_transaction_id', 120)->nullable();
            $table->string('failure_reason', 500)->nullable();
            $table->unsignedInteger('attempt_number')->default(1);
            $table->json('request_payload')->nullable();
            $table->json('response_payload')->nullable();
            $table->foreignId('payment_submission_id')->nullable()->unique()->constrained('payment_submissions')->restrictOnDelete();
            $table->timestamp('initiated_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->index(['house_id', 'status']);
            $table->index(['subscription_order_id', 'status']);
            $table->index('gateway_transaction_id');
        });

        Schema::create('gateway_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_gateway_id')->constrained('payment_gateways')->restrictOnDelete();
            $table->string('event_id', 191);
            $table->string('event_type', 50)->nullable();
            $table->string('payload_hash', 64);
            $table->string('status', 20)->default('received');
            $table->json('payload')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['payment_gateway_id', 'event_id']);
            $table->index(['payment_gateway_id', 'status']);
        });

        Schema::create('gateway_payment_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('house_id');
            $table->foreign('house_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreignId('payment_gateway_id')->constrained('payment_gateways')->restrictOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->string('fingerprint', 64)->unique();
            $table->text('token');
            $table->string('label', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['house_id', 'payment_gateway_id', 'is_active'], 'gateway_tokens_house_gateway_idx');
        });

        Schema::create('subscription_auto_renewals', function (Blueprint $table) {
            $table->id();
            $table->string('house_id');
            $table->foreign('house_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreignId('subscription_id')->unique()->constrained('subscriptions')->restrictOnDelete();
            $table->foreignId('payment_gateway_id')->constrained('payment_gateways')->restrictOnDelete();
            $table->foreignId('gateway_payment_token_id')->nullable()->constrained('gateway_payment_tokens')->nullOnDelete();
            $table->boolean('is_enabled')->default(true);
            $table->date('next_charge_at')->nullable();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('last_failure_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_enabled', 'next_charge_at']);
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->date('grace_ends_at')->nullable()->after('end_date');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('grace_ends_at');
        });

        Schema::dropIfExists('subscription_auto_renewals');
        Schema::dropIfExists('gateway_payment_tokens');
        Schema::dropIfExists('gateway_webhook_events');
        Schema::dropIfExists('gateway_checkouts');

        Schema::table('payment_submissions', function (Blueprint $table) {
            $table->dropIndex(['house_id', 'channel']);
            $table->dropConstrainedForeignId('payment_gateway_id');
            $table->dropColumn('channel');
            $table->foreignId('payment_method_id')->nullable(false)->change();
        });

        Schema::dropIfExists('payment_gateways');
    }
};
