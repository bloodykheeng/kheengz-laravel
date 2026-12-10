<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A shop's terms on a place (D7, D34, D40, D42), covering everything under it: its fee there, how long it usually
     * takes, and whether the buyer may pay on delivery, up to what order total. The nearest place with terms wins, so
     * "Kampala at 5,000, Nakawa at 7,000" is two rows, and a place inside a covered one can say "not delivered".
     */
    public function up(): void
    {
        Schema::create('shop_delivery_areas', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('shop_id');
            $table->ulid('delivery_area_id');
            $table->boolean('delivers')->default(true);            // false: not delivered here, though a place above is
            $table->unsignedInteger('fee')->nullable();            // whole shillings; 0 = free; null when not delivered
            $table->string('usual_time', 40)->nullable();          // as the shop says it: "Same day", "1 to 2 days"
            $table->boolean('allows_pay_on_delivery')->default(true);
            $table->unsignedInteger('pay_on_delivery_up_to')->nullable(); // the largest shop order paid on delivery; null = any
            $table->timestamps();
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();

            $table->unique(['shop_id', 'delivery_area_id']);
            $table->index('delivery_area_id');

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
