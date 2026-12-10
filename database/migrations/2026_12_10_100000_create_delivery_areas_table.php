<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kheengz's one list of places (D40, D42): a tree as deep as each country needs, kept by the Admin. Uganda is
     * seeded from the official register: Uganda › region › district › county › sub-county › parish › village
     * (UgandaPlacesSeeder); Kenya or anywhere else gets its own levels. Buyers find their place by search; each
     * shop sets its terms on any place, covering everything under it (shop_delivery_areas), so a cart from several
     * shops always prices the same place.
     */
    public function up(): void
    {
        Schema::create('delivery_areas', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('parent_id')->nullable();                 // null: a country; else the place it is in
            $table->string('name', 80);
            $table->string('level', 40);                           // this place's level, as its country names it: "District", "Parish"
            $table->decimal('latitude', 10, 7)->nullable();        // an optional pin (D42), for the map
            $table->decimal('longitude', 10, 7)->nullable();
            $table->boolean('is_active')->default(true);           // off: it and everything under it leave checkout
            $table->timestamps();
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();

            $table->unique(['parent_id', 'name']);
            $table->index('name');                                 // the buyer's search
            $table->index('is_active');                            // the few places that are off (DeliveryArea::scopeUsable)

            $table->foreign('parent_id')->references('id')->on('delivery_areas')->onDelete('restrict');
            $table->foreign('created_by')->references('id')->on('users')->onDelete('restrict');
            $table->foreign('updated_by')->references('id')->on('users')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_areas');
    }
};
