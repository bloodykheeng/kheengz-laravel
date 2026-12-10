<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Money sent to a shop's payout destination (D12, D22, D41; docs/payments.md). The destination is copied as it was
     * when sent, so a later change never rewrites where money went. Sent at most once: App\Services\Payouts claims it
     * under a lock before calling the gateway.
     */
    public function up(): void
    {
        Schema::create('payouts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->uuid('reference')->unique();                   // ours, sent to the gateway
            $table->ulid('shop_id');
            $table->ulid('payout_destination_id')->nullable();

            $table->string('gateway', 20)->comment('MarzPay, OlyCash (App\\Enums\\Gateway)');
            $table->boolean('is_sandbox')->default(false);
            $table->string('method', 20)->comment('Mobile Money, Bank (App\\Enums\\PayoutMethod)');
            $table->string('network', 10)->nullable();
            $table->string('bank_name', 120)->nullable();
            $table->string('bank_code', 20)->nullable();
            $table->string('account_number', 40);
            $table->string('account_name', 160);

            $table->unsignedBigInteger('amount');                  // what reaches the shop
            $table->unsignedBigInteger('fee');                     // the payout fee, from the shop's share (D22)
            $table->string('status', 20)->default('Queued')->comment('Queued, Sent, Paid, Failed (App\\Enums\\PayoutStatus)');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('provider_reference', 100)->nullable();
            $table->string('failure_reason', 250)->nullable();
            $table->json('callback_payload')->nullable();

            $table->timestamp('sent_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->ulid('retried_by')->nullable();                // the Admin who sent a failed one again
            $table->timestamps();

            $table->index(['shop_id', 'status']);
            $table->index(['status', 'created_at']);
            $table->index('provider_reference');

            $table->foreign('shop_id')->references('id')->on('shops')->onDelete('restrict');
            $table->foreign('payout_destination_id')->references('id')->on('payout_destinations')->onDelete('restrict');
            $table->foreign('retried_by')->references('id')->on('users')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payouts');
    }
};
