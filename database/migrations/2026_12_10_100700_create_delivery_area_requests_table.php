<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A shop asks for a place the list lacks (D42), from its Delivery page, naming the place it is in. The Admin adds
     * it (or points to one that exists) or declines with a reason, and the shop is told. Asking rather than adding
     * keeps one name per place (D40).
     */
    public function up(): void
    {
        Schema::create('delivery_area_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('shop_id');
            $table->string('name', 80);                            // what they asked for
            $table->ulid('parent_id');                             // the place they say it is in
            $table->string('note', 500)->nullable();               // how buyers know it, a landmark
            $table->string('status', 20)->default('Pending')->index()->comment('Pending, Added, Declined (App\\Enums\\DeliveryAreaRequestStatus)');
            $table->ulid('delivery_area_id')->nullable();          // the place that answers it
            $table->string('answer', 500)->nullable();             // the Admin's words to the shop
            $table->dateTime('decided_at')->nullable();
            $table->ulid('decided_by')->nullable();

            $table->timestamps();
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();

            $table->index(['shop_id', 'status']);

            $table->foreign('shop_id')->references('id')->on('shops')->onDelete('restrict');
            $table->foreign('parent_id')->references('id')->on('delivery_areas')->onDelete('restrict');
            $table->foreign('delivery_area_id')->references('id')->on('delivery_areas')->onDelete('restrict');
            $table->foreign('decided_by')->references('id')->on('users')->onDelete('restrict');

            $table->foreign('created_by')->references('id')->on('users')->onDelete('restrict');
            $table->foreign('updated_by')->references('id')->on('users')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_area_requests');
    }
};
