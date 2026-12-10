<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The areas a shop delivers to (D7, D34, D40): its fee there, how long it usually takes, and whether the buyer
     * may pay on delivery there, up to what order total.
     */
    public function up(): void
    {
        Schema::create('shop_delivery_areas', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('shop_id');
            $table->ulid('delivery_area_id');
            $table->unsignedInteger('fee');                        // whole shillings; 0 = free
            $table->string('usual_time', 40);                      // as the shop says it: "Same day", "1 to 2 days"
            $table->boolean('allows_pay_on_delivery')->default(true);
            $table->unsignedInteger('pay_on_delivery_up_to')->nullable(); // the largest shop order paid on delivery; null = any
            $table->timestamps();
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();

            $table->unique(['shop_id', 'delivery_area_id']);

            $table->foreign('shop_id')->references('id')->on('shops')->onDelete('restrict');
            $table->foreign('delivery_area_id')->references('id')->on('delivery_areas')->onDelete('restrict');
            $table->foreign('created_by')->references('id')->on('users')->onDelete('restrict');
            $table->foreign('updated_by')->references('id')->on('users')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_delivery_areas');
    }
};
