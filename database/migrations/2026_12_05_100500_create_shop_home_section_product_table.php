<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The products a "Chosen" Products row shows, in the vendor's order.
     */
    public function up(): void
    {
        Schema::create('shop_home_section_product', function (Blueprint $table) {
            $table->ulid('shop_home_section_id');
            $table->ulid('product_id');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->primary(['shop_home_section_id', 'product_id']);

            $table->foreign('shop_home_section_id')->references('id')->on('shop_home_sections')->onDelete('restrict');
            $table->foreign('product_id')->references('id')->on('products')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_home_section_product');
    }
};
