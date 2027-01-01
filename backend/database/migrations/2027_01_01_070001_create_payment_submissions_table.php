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
        Schema::create('payment_submissions', function (Blueprint $table) {
            $table->id();
            $table->string('house_id');
            $table->foreign('house_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreignId('subscription_order_id')->constrained('subscription_orders')->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained('payment_methods')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 30)->default('pending_verification');
            $table->string('currency', 3)->default('BDT');
            $table->decimal('amount', 12, 2);
            $table->string('sender_number', 50)->nullable();
            $table->string('transaction_id', 100)->unique();
            $table->date('payment_date');
            $table->text('note')->nullable();
            $table->string('proof_path')->nullable();
            $table->unsignedInteger('proof_size')->nullable();
            $table->string('proof_mime', 50)->nullable();
            $table->json('payment_method_snapshot');
            $table->timestamps();

            $table->index(['house_id', 'status']);
            $table->index(['house_id', 'created_at']);
            $table->index('subscription_order_id');
            $table->index('payment_method_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_submissions');
    }
};
