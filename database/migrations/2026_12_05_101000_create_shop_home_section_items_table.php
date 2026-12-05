<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The questions and answers of a Questions block: rows, never a JSON list.
     */
    public function up(): void
    {
        Schema::create('shop_home_section_items', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('shop_home_section_id');
            $table->string('question', 200);
            $table->text('answer');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['shop_home_section_id', 'position']);

            $table->foreign('shop_home_section_id')->references('id')->on('shop_home_sections')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_home_section_items');
    }
};
