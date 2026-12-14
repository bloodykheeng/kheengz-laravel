<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The part of an order one shop fulfils (D7, D34, D40): delivered by its rider or collected, paid its own way,
     * moving through its own steps (shop_order_status_changes keeps each one, with who and when). Its items' stock is
     * held at the location it ships from while it is open.
     */
    public function up(): void
    {
        Schema::create('shop_orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('order_id');
            $table->unsignedSmallInteger('sequence');              // 1, 2...: KZ12260042-1
            $table->ulid('shop_id');
            $table->ulid('location_id');                           // ships from, holds the stock
            $table->string('fulfilment', 20)->comment('Delivery, Collect (App\\Enums\\Fulfilment)');
            $table->string('payment_method', 30)->comment('App\\Enums\\PaymentMethod');
            $table->string('status', 30)->comment('App\\Enums\\ShopOrderStatus');

            $table->unsignedInteger('delivery_fee');
            $table->string('usual_time', 40)->nullable();          // the shop's promise when it was ordered
            $table->unsignedBigInteger('items_total');
            $table->unsignedBigInteger('total');

            // Who took it out (D7): saved riders are reused; the name and number are kept as they were.
            $table->ulid('rider_id')->nullable();
            $table->string('rider_name', 80)->nullable();
            $table->string('rider_phone', 20)->nullable();

            // When the shop was told: at ordering for pay on delivery, when the payment landed for a part paid online
            // (D41). Its 24 hours to confirm count from here. Null while it awaits payment.
            $table->timestamp('placed_at')->nullable();
            $table->timestamp('reminded_at')->nullable();          // the 2-hour reminder to confirm (D40)

            // Paid online (D41): when the payment landed. Cancelled or returned after that, the buyer is owed the
            // part back until the Admin records the refund sent from the wallet.
            $table->timestamp('paid_at')->nullable();
            $table->unsignedBigInteger('refund_due')->default(0);
            $table->timestamp('refunded_at')->nullable();
            $table->string('refund_reference', 80)->nullable();
            $table->ulid('refunded_by')->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'sequence']);
            $table->index(['shop_id', 'status', 'created_at']);
            $table->index(['status', 'created_at']);
            $table->index(['status', 'placed_at']);
            $table->index(['shop_id', 'updated_at', 'id']);       // the phone app's sync pages (docs/phone-app.md)

            $table->foreign('order_id')->references('id')->on('orders')->onDelete('restrict');
            $table->foreign('shop_id')->references('id')->on('shops')->onDelete('restrict');
            $table->foreign('location_id')->references('id')->on('locations')->onDelete('restrict');
            $table->foreign('rider_id')->references('id')->on('riders')->onDelete('restrict');
            $table->foreign('refunded_by')->references('id')->on('users')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_orders');
    }
};
