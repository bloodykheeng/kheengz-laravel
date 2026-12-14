<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each step of a shop order, who took it and when: the buyer's tracking page, the shop's history and the
     * dashboard's figures read these. A step taken on the phone app offline (D45) keeps the phone's id and the time it
     * happened (`moved_at`); `created_at` is when it reached Kheengz.
     */
    public function up(): void
    {
        Schema::create('shop_order_status_changes', function (Blueprint $table) {
            $table->ulid('id')->primary();                         // made on the phone for a step sent from the app
            $table->ulid('shop_order_id');
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->string('actor', 20)->comment('Buyer, Shop, Kheengz, Automatic (App\\Enums\\OrderActor)');
            $table->ulid('user_id')->nullable();                   // the shop's or Kheengz's person
            $table->string('reason', 300)->nullable();

            $table->timestamp('moved_at')->useCurrent();          // when it happened (the phone's time, clamped)
            $table->string('device', 255)->nullable();            // the app's token name when sent from a phone
            $table->timestamp('created_at')->useCurrent();        // when it reached Kheengz

            $table->index(['shop_order_id', 'moved_at']);
            $table->index(['to_status', 'moved_at']);

            $table->foreign('shop_order_id')->references('id')->on('shop_orders')->onDelete('restrict');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_order_status_changes');
    }
};
