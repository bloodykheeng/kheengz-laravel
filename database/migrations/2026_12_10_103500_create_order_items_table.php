<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A line of a shop order, as it was when ordered: never rewritten by a later price or name change. */
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('shop_order_id');
            $table->ulid('product_id');
            $table->ulid('product_variant_id');
            $table->string('product_name', 150);
            $table->string('variant_label', 200)->nullable();      // "Red / 20 L"
            $table->string('unit_name', 40);                       // piece
            $table->string('unit_plural', 40);                     // pieces
            $table->decimal('quantity', 12, 3);
            $table->unsignedInteger('unit_price');                 // after any price break
            $table->unsignedInteger('regular_unit_price');         // the variant's price, to show a break's saving
            $table->unsignedBigInteger('line_total');
            $table->timestamps();

            $table->foreign('shop_order_id')->references('id')->on('shop_orders')->onDelete('restrict');
            $table->foreign('product_id')->references('id')->on('products')->onDelete('restrict');
            $table->foreign('product_variant_id')->references('id')->on('product_variants')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
