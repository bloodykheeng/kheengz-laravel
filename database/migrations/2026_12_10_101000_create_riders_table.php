<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A vendor's boda riders (D7): saved once, picked when an order goes out, by any of the vendor's shops. No rider
     * accounts yet; the buyer is sent the rider's number.
     */
    public function up(): void
    {
        Schema::create('riders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('vendor_id');
            $table->string('name', 80);
            $table->string('phone', 20);                           // digits with 256
            $table->string('plate', 20)->nullable();               // UEK 123A
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();

            $table->unique(['vendor_id', 'phone']);

            $table->foreign('vendor_id')->references('id')->on('vendors')->onDelete('restrict');
            $table->foreign('created_by')->references('id')->on('users')->onDelete('restrict');
            $table->foreign('updated_by')->references('id')->on('users')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('riders');
    }
};
