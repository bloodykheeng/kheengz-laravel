<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A shop: what buyers see and buy from. A vendor can run several, each approved on its own (D31).
     * Its look (logo, colours, homepage sections) arrives with step 4. docs/vendors-and-shops.md.
     */
    public function up(): void
    {
        Schema::create('shops', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('vendor_id');

            $table->string('name')->index();
            // The shop's address name: `homenest` → homenest.kheengz.com (D26). Never reused while it exists.
            $table->string('slug', 40)->unique();
            $table->string('shop_type', 40)->comment('Household & home, Electronics & phones, Groceries & fresh produce, Fashion & beauty, Hardware & building, General (App\\Enums\\ShopType)');
            $table->string('description', 1000)->nullable();
            $table->string('phone', 20);                           // digits with 256; on the shop page
            $table->string('email')->nullable();
            // When the business began, not when it joined Kheengz (D42): the first moment of that business day, in
            // UTC, through the Moment cast. Optional; shown to buyers as "In business since 2019".
            $table->dateTime('in_business_since')->nullable();

            $table->string('status', 30)->default('Draft')->index()->comment('Draft, Pending review, Changes requested, Active, Rejected, Suspended, Closed (App\\Enums\\ShopStatus)');
            $table->string('status_reason', 500)->nullable();      // the Admin's latest reason, shown to the vendor
            $table->timestamp('approved_at')->nullable();
            $table->ulid('approved_by')->nullable();

            // Where this shop's money is paid (D12): one of its vendor's payout destinations. Needed to
            // send the shop for review, and Verified to approve it.
            $table->ulid('payout_destination_id')->nullable();

            // Its look (D19, D38): chosen from short lists, never code. Empty = the shop type's default, so one
            // click goes back to it. Contrast is checked when saved (App\Support\Contrast).
            $table->string('logo_path')->nullable();               // public disk, WebP, square
            $table->string('banner_path')->nullable();             // public disk, WebP, wide
            $table->char('brand_primary', 7)->nullable();          // #0E5E45: buttons, links, prices
            $table->char('brand_accent', 7)->nullable();           // #D9A21B: badges, highlights
            $table->string('font_pair', 20)->nullable()->comment('Modern, Classic, Friendly, Bold (App\\Enums\\FontPair)');
            $table->string('corner_style', 20)->nullable()->comment('Rounded, Soft, Square (App\\Enums\\CornerStyle)');
            $table->string('tagline', 120)->nullable();            // one line under the name

            // Buyers may collect from the shop's location instead of a delivery (D7, D40); its delivery areas are
            // in shop_delivery_areas.
            $table->boolean('allows_pickup')->default(true);
            // How buyers may pay it online (D34, D41); pay on delivery is set per delivery area.
            $table->boolean('accepts_mobile_money')->default(true);
            $table->boolean('accepts_card')->default(false);

            // This shop's own terms when they differ from the platform's (D23, D28); null = the platform's.
            $table->unsignedInteger('commission_bps')->nullable();
            $table->unsignedInteger('debt_limit_amount')->nullable();
            $table->unsignedSmallInteger('debt_limit_days')->nullable();
            // Since when its ledger has been below zero (the day limit counts from here), hidden from buyers for what
            // it owes (D28, D41), and when it was warned: App\Services\ShopDebt keeps all three.
            $table->timestamp('owing_since')->nullable();
            $table->timestamp('debt_hidden_at')->nullable();
            $table->timestamp('debt_warned_at')->nullable();

            $table->timestamps();
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();

            $table->index(['vendor_id', 'status']);

            // Restrict: a shop with orders and payouts is closed, never deleted.
            $table->foreign('vendor_id')->references('id')->on('vendors')->onDelete('restrict');
            $table->foreign('payout_destination_id')->references('id')->on('payout_destinations')->onDelete('restrict');
            $table->foreign('approved_by')->references('id')->on('users')->onDelete('restrict');
            $table->foreign('created_by')->references('id')->on('users')->onDelete('restrict');
            $table->foreign('updated_by')->references('id')->on('users')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shops');
    }
};
