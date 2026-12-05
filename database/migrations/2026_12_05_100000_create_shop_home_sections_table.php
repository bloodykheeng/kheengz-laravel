<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The blocks of a shop's homepage, in the vendor's order (D19, D38): a hero, the shop's sections, a row of
     * products, a promo banner with a countdown, their story, where to find them, a WhatsApp button, questions.
     * The kinds are a fixed list in code (HomeSectionKind), so no vendor can add code or scripts. docs/storefront.md.
     */
    public function up(): void
    {
        Schema::create('shop_home_sections', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('shop_id');
            $table->string('kind', 30)->comment('Hero, Shop sections, Products, Promo banner, Our story, Visit us, WhatsApp, Questions (App\\Enums\\HomeSectionKind)');

            // What it says and shows (each kind uses the fields it needs).
            $table->string('title', 80)->nullable();
            $table->text('body')->nullable();
            $table->string('image_path')->nullable();               // public disk, WebP
            // A Products row: which products. A Promo banner: the shop section it opens.
            $table->string('product_source', 20)->nullable()->comment('Newest, Section, Chosen (App\\Enums\\HomeProductSource)');
            $table->ulid('shop_section_id')->nullable();
            $table->timestamp('ends_at')->nullable();               // a promo's countdown end (UTC)

            // Its place on the page, chosen with Up / Down (App\\Models\\Concerns\\HasSortOrder).
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);

            $table->timestamps();
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();

            $table->index(['shop_id', 'sort_order']);

            $table->foreign('shop_id')->references('id')->on('shops')->onDelete('restrict');
            $table->foreign('shop_section_id')->references('id')->on('shop_sections')->onDelete('restrict');
            $table->foreign('created_by')->references('id')->on('users')->onDelete('restrict');
            $table->foreign('updated_by')->references('id')->on('users')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_home_sections');
    }
};
