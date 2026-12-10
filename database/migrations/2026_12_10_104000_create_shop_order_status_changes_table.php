<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Each step of a shop order, who took it and when: the buyer's tracking page and the shop's history read these. */
    public function up(): void
    {
        Schema::create('shop_order_status_changes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('shop_order_id');
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->string('actor', 20)->comment('Buyer, Shop, Kheengz, Automatic (App\\Enums\\OrderActor)');
            $table->ulid('user_id')->nullable();                   // the shop's or Kheengz's person
            $table->string('reason', 300)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['shop_order_id', 'created_at']);

            $table->foreign('shop_order_id')->references('id')->on('shop_orders')->onDelete('restrict');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_order_status_changes');
    }
};
