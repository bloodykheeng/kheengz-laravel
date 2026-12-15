<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A shop's own groups, named as the vendor likes (D32): "Back to school", "Wedding sets", "Under 10k". A
     * product is in none, one or several; they make the shop's menu and homepage sections.
     */
    public function up(): void
    {
        Schema::create('shop_sections', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('shop_id');
            // The section it sits in (D53): Audio › Earphones, as deep as config/catalogue.php allows; null at the top.
            $table->ulid('parent_id')->nullable();
            $table->string('name');
            $table->string('slug');                            // homenest.kheengz.com/s/back-to-school
            $table->string('photo_path')->nullable();              // public disk, WebP
            // Its place in the shop's menu, chosen with Up / Down (App\Models\Concerns\HasSortOrder).
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);

            $table->timestamps();
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();

            $table->unique(['shop_id', 'slug']);
            // A name once among its siblings ("Clothing" under Women and under Men); the API checks the top level,
            // where a null parent never collides in a unique index.
            $table->unique(['shop_id', 'parent_id', 'name']);
            $table->index(['shop_id', 'parent_id', 'sort_order']);

            $table->foreign('shop_id')->references('id')->on('shops')->onDelete('restrict');
            $table->foreign('parent_id')->references('id')->on('shop_sections')->onDelete('restrict');

            $table->foreign('created_by')->references('id')->on('users')->onDelete('restrict');
            $table->foreign('updated_by')->references('id')->on('users')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_sections');
    }
};
