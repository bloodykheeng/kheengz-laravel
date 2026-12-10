<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Where a buyer has had things delivered, so the next order is two taps (data model, section 5). */
    public function up(): void
    {
        Schema::create('buyer_addresses', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('buyer_id');
            $table->ulid('delivery_area_id');
            $table->string('street', 160);                         // street, building or landmark
            $table->string('directions', 300)->nullable();         // "Blue gate opposite Shell"
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index(['buyer_id', 'last_used_at']);

            $table->foreign('buyer_id')->references('id')->on('buyers')->onDelete('restrict');
            $table->foreign('delivery_area_id')->references('id')->on('delivery_areas')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('buyer_addresses');
    }
};
