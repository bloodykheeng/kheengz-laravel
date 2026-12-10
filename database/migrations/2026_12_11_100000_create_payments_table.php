<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One attempt to collect money through a gateway (D15, D41; docs/payments.md): an order's online parts, or what a
     * shop owes. A declined prompt and its retry are two rows. Its outcome is applied only by App\Services\PaymentService,
     * under a row lock, so a callback, a status check and the expiry sweep can never apply it twice.
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->uuid('reference')->unique();                   // ours, sent to the gateway (MarzPay wants a UUID)
            $table->string('purpose', 20)->comment('Order, Debt (App\\Enums\\PaymentPurpose)');
            $table->ulid('order_id')->nullable();                  // purpose Order: its parts paid online
            $table->ulid('shop_id')->nullable();                   // purpose Debt: the shop paying what it owes

            $table->string('gateway', 20)->comment('MarzPay, OlyCash (App\\Enums\\Gateway)');
            $table->boolean('is_sandbox')->default(false);         // no money moved (PAYMENT_DRIVER=sandbox)
            $table->string('method', 30)->comment('Mobile Money, Card (App\\Enums\\PaymentMethod)');
            $table->string('phone', 20)->nullable();               // the number prompted, digits with 256

            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('gateway_fee')->default(0); // the gateway's charge, or the published rate
            $table->string('status', 20)->default('Pending')->comment('Pending, Successful, Failed (App\\Enums\\PaymentStatus)');

            $table->string('provider_reference', 100)->nullable();
            $table->string('provider_code', 100)->nullable();
            $table->string('failure_reason', 250)->nullable();
            $table->char('callback_token', 48);                    // in OlyCash's callback URL, which is unsigned
            $table->string('redirect_url', 500)->nullable();       // card: the gateway's card page
            $table->json('request_payload')->nullable();           // what was sent, secrets removed, for support
            $table->json('callback_payload')->nullable();          // the gateway's last answer, for support

            // Paid a second time for an order already paid (a retried prompt approved late): refunded by the Admin.
            $table->boolean('is_duplicate')->default(false);
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->string('refund_reference', 80)->nullable();
            $table->ulid('refunded_by')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'status']);
            $table->index(['shop_id', 'status']);
            $table->index(['status', 'created_at']);
            $table->index('provider_reference');

            $table->foreign('order_id')->references('id')->on('orders')->onDelete('restrict');
            $table->foreign('shop_id')->references('id')->on('shops')->onDelete('restrict');
            $table->foreign('refunded_by')->references('id')->on('users')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
