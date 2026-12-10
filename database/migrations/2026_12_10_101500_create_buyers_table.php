<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A buyer is a phone number (no password, CLAUDE.md): made the first time a number is confirmed with a code
     * (D40). The name and email are the last ones given; each order keeps its own copy.
     */
    public function up(): void
    {
        Schema::create('buyers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('phone', 20)->unique();                 // digits with the country code
            $table->string('name', 120)->nullable();
            $table->string('email')->nullable();
            $table->timestamp('phone_confirmed_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('buyers');
    }
};
