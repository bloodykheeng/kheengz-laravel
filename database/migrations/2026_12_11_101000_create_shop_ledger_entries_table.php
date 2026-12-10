<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One line of a shop's money (D12, D14, D22, D41; docs/payments.md). Signed: above zero is the shop's (a sale, a
     * returned payout), below zero comes off it (fees, commission, a payout, a refund). The shop's balance is the sum,
     * never a stored figure: positive, Kheengz holds money for it; negative, it owes. Rows are never edited or
     * deleted; a mistake is put right with an Adjustment.
     */
    public function up(): void
    {
        Schema::create('shop_ledger_entries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('shop_id');
            $table->string('kind', 30)->comment('App\\Enums\\LedgerKind');
            $table->bigInteger('amount');                          // UGX, signed

            // What it came from.
            $table->ulid('shop_order_id')->nullable();
            $table->ulid('payment_id')->nullable();
            $table->ulid('payout_id')->nullable();
            $table->string('note', 255)->nullable();

            $table->ulid('created_by')->nullable();                // null: the system
            $table->timestamp('created_at')->useCurrent();

            $table->index(['shop_id', 'created_at']);
            $table->index('shop_order_id');

            $table->foreign('shop_id')->references('id')->on('shops')->onDelete('restrict');
            $table->foreign('shop_order_id')->references('id')->on('shop_orders')->onDelete('restrict');
            $table->foreign('payment_id')->references('id')->on('payments')->onDelete('restrict');
            $table->foreign('payout_id')->references('id')->on('payouts')->onDelete('restrict');
            $table->foreign('created_by')->references('id')->on('users')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_ledger_entries');
    }
};
