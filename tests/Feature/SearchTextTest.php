<?php

use App\Models\Rider;
use App\Models\Shop;
use App\Models\Vendor;

/*
 * What a person types into a list's search is text, never a pattern (App\Support\Like, docs/lessons.md 14 Dec 2026).
 * Before: "%" matched every row; and a name searched vendors' and riders' phones with no digits, `like '%%'`, so a
 * search for "Aisha" returned everyone.
 */

it('finds vendors by name without matching every phone, and treats % as text', function () {
    actingAsAdmin();
    Vendor::factory()->create(['name' => 'Aisha Plastics', 'phone' => '256772111222']);
    Vendor::factory()->create(['name' => 'Kato Hardware', 'phone' => '256772333444']);

    $this->getJson('/api/v1/vendors?filter[search]=Aisha')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Aisha Plastics');
    $this->getJson('/api/v1/vendors?filter[search]='.urlencode('0772 333444'))->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Kato Hardware');
    $this->getJson('/api/v1/vendors?filter[search]=%25')->assertJsonPath('meta.total', 0);
});

it('finds riders by name without matching every phone', function () {
    ['shop' => $shop, 'owner' => $owner] = openShop();
    Rider::query()->create(['vendor_id' => $shop->vendor_id, 'name' => 'Musa Kato', 'phone' => '256772555666', 'is_active' => true]);
    Rider::query()->create(['vendor_id' => $shop->vendor_id, 'name' => 'Peter Okello', 'phone' => '256772777888', 'is_active' => true]);
    $this->actingAs($owner, 'sanctum');

    $this->getJson("/api/v1/vendors/{$shop->vendor_id}/riders?search=Musa")->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson("/api/v1/vendors/{$shop->vendor_id}/riders?search=".urlencode('0772 777888'))->assertJsonPath('data.0.name', 'Peter Okello');
});

it('treats % and _ as text in the shops and units lists', function () {
    actingAsAdmin();
    Shop::factory()->create(['name' => 'Home Nest']);

    $this->getJson('/api/v1/shops?filter[search]=%25')->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson('/api/v1/shops?filter[search]=_')->assertJsonPath('meta.total', 0);
    $this->getJson('/api/v1/shops?filter[search]=nest')->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/units?filter[search]=%25')->assertOk()->assertJsonCount(0, 'data');
});
