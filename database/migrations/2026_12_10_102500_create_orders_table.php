<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One checkout: one number for the buyer, split into a shop order per shop (data model, section 5). The buyer's
     * details and address are copied as they were. Totals are the sum of its shop orders at the time of ordering;
     * its status is read from them, never stored. Where the buyer came from is kept as plain columns (D29).
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 20)->unique();                // KZ12260042 (SerialCounter, never reused)
            $table->ulid('checkout_id')->unique();                 // the browser's id for one checkout: a double tap places it once
            $table->ulid('buyer_id')->nullable();                  // none for a walk-in who gave no phone (D49)
            $table->string('buyer_name', 120);
            $table->string('buyer_phone', 20)->nullable();
            $table->string('buyer_email')->nullable();

            // Where it goes; null when every part is collected from the shop.
            $table->ulid('delivery_area_id')->nullable();
            $table->string('delivery_area_name', 400)->nullable(); // "Ntinda, Nakawa division, Kampala" as it was (DeliveryArea::label)
            $table->string('street', 160)->nullable();
            $table->string('directions', 300)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('note', 500)->nullable();

            $table->unsignedBigInteger('items_total');
            $table->unsignedBigInteger('delivery_total');
            $table->unsignedBigInteger('total');

            // Where the buyer came from (D29): filled from the request; the place by a queued lookup.
            $table->string('ip', 45)->nullable();
            $table->string('country', 80)->nullable();
            $table->string('region', 80)->nullable();
            $table->string('city', 80)->nullable();
            $table->string('device', 20)->nullable();              // phone, tablet, desktop
            $table->string('platform', 40)->nullable();
            $table->string('browser', 40)->nullable();
            $table->string('source', 40)->nullable();              // the share link's source: whatsapp, tiktok, qr
            $table->string('referrer', 255)->nullable();

            // How it came (D49): the marketplace, or a sale the shop recorded on the phone app, by whom, when it
            // happened (the phone's time, clamped) and on which device; created_at is when it reached Kheengz.
            $table->string('channel', 20)->default('Marketplace')->comment('Marketplace, Walk-in, Phone call, WhatsApp (App\\Enums\\OrderChannel)');
            $table->ulid('recorded_by')->nullable();
            $table->timestamp('recorded_at')->nullable();
            $table->string('recorded_device', 255)->nullable();

            $table->timestamps();

            $table->index(['buyer_id', 'created_at']);
            $table->index('buyer_phone');

            $table->foreign('buyer_id')->references('id')->on('buyers')->onDelete('restrict');
            $table->foreign('recorded_by')->references('id')->on('users')->onDelete('restrict');
            $table->foreign('delivery_area_id')->references('id')->on('delivery_areas')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
