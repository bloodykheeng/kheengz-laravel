<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kheengz's one list of places it delivers to (D40), kept by the Admin: a region (Kampala, Wakiso, Mukono) and
     * the areas in it (Ntinda, Kikuubo). Buyers pick an area; each shop says which areas it serves and at what fee
     * (shop_delivery_areas), so a cart from several shops always matches.
     */
    public function up(): void
    {
        Schema::create('delivery_areas', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('parent_id')->nullable();                 // null: a region; else the region it is in
            $table->string('name', 80);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();

            $table->unique(['parent_id', 'name']);
            $table->index(['parent_id', 'sort_order']);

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
