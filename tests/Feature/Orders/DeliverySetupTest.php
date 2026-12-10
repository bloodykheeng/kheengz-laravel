<?php

use App\Models\DeliveryArea;
use App\Models\ShopOrder;
use Database\Seeders\DeliveryAreaSeeder;
use Illuminate\Support\Str;

it('lets the Admin keep the list of delivery areas', function () {
    actingAsAdmin();
    $region = $this->postJson('/api/v1/delivery-areas', ['name' => 'Kampala'])->assertCreated()->json('data');
    $ntinda = $this->postJson('/api/v1/delivery-areas', ['name' => 'Ntinda', 'parent_id' => $region['id']])->assertCreated()->json('data');
    $this->postJson('/api/v1/delivery-areas', ['name' => 'Kololo', 'parent_id' => $region['id']])->assertCreated();
    $this->postJson('/api/v1/delivery-areas', ['name' => 'Ntinda', 'parent_id' => $region['id']])->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/delivery-areas', ['name' => 'Deeper', 'parent_id' => $ntinda['id']])->assertJsonValidationErrors('parent_id');

    $this->postJson("/api/v1/delivery-areas/{$ntinda['id']}/move", ['direction' => 'down'])->assertOk();
    $this->getJson('/api/v1/delivery-areas')->assertJsonPath('data.0.areas.0.name', 'Kololo');

    $this->putJson("/api/v1/delivery-areas/{$ntinda['id']}", ['is_active' => false])->assertOk();
    $this->getJson('/api/v1/public/delivery-areas')->assertJsonCount(1, 'data.0.areas');

    $this->deleteJson("/api/v1/delivery-areas/{$region['id']}")->assertUnprocessable();
    $this->deleteJson("/api/v1/delivery-areas/{$ntinda['id']}")->assertOk();
});

it('keeps the area list from vendors', function () {
    actingAsRole('Vendor');
    $this->getJson('/api/v1/delivery-areas')->assertOk();
    $this->postJson('/api/v1/delivery-areas', ['name' => 'Kampala'])->assertForbidden();
});

it('seeds the first areas once, however often it runs', function () {
    $this->seed(DeliveryAreaSeeder::class);
    $this->seed(DeliveryAreaSeeder::class);

    expect(DeliveryArea::query()->whereNull('parent_id')->count())->toBe(count(DeliveryAreaSeeder::AREAS))
        ->and(DeliveryArea::query()->where('name', 'Ntinda')->sole()->fullName())->toBe('Ntinda, Kampala');
});

it('lets a shop save where it delivers, and shows it on the storefront', function () {
    ['shop' => $shop, 'owner' => $owner] = openShop();
    $this->seed(DeliveryAreaSeeder::class);
    $ntinda = DeliveryArea::query()->where('name', 'Ntinda')->sole();
    $kampala = DeliveryArea::query()->where('name', 'Kampala')->sole();
    $this->actingAs($owner, 'sanctum');

    $this->putJson("/api/v1/shops/{$shop->id}/delivery", ['allows_pickup' => false, 'areas' => []])->assertJsonValidationErrors('areas');
    $this->putJson("/api/v1/shops/{$shop->id}/delivery", ['allows_pickup' => true, 'areas' => [['delivery_area_id' => $kampala->id, 'fee' => 5000, 'usual_time' => 'Same day', 'allows_pay_on_delivery' => true]]])
        ->assertJsonValidationErrors('areas.0.delivery_area_id');

    $this->putJson("/api/v1/shops/{$shop->id}/delivery", ['allows_pickup' => false, 'areas' => [
        ['delivery_area_id' => $ntinda->id, 'fee' => 5000, 'usual_time' => 'Same day', 'allows_pay_on_delivery' => true, 'pay_on_delivery_up_to' => 200000],
    ]])->assertOk()->assertJsonPath('data.areas.0.region', 'Kampala');

    $this->getJson('/api/v1/public/shops/homenest')
        ->assertJsonPath('data.delivery.allows_pickup', false)
        ->assertJsonPath('data.delivery.areas.0.name', 'Ntinda')
        ->assertJsonPath('data.delivery.areas.0.fee', 5000);
});

it('lets a vendor\'s people keep riders, switching off the ones who carried orders', function () {
    ['shop' => $shop, 'owner' => $owner, 'location' => $location, 'fx' => $fx] = openShop();
    $this->actingAs($owner, 'sanctum');
    $vendor = $shop->vendor;

    $rider = $this->postJson("/api/v1/vendors/{$vendor->id}/riders", ['name' => 'Musa', 'phone' => '0700111222', 'plate' => 'UFA 123K'])->assertCreated()->json('data');
    $this->postJson("/api/v1/vendors/{$vendor->id}/riders", ['name' => 'Musa again', 'phone' => '0700 111 222'])->assertJsonValidationErrors('phone');
    $this->getJson("/api/v1/vendors/{$vendor->id}/riders")->assertJsonPath('data.0.phone', '256700111222');
    $this->putJson("/api/v1/riders/{$rider['id']}", ['name' => 'Musa Kato'])->assertOk()->assertJsonPath('data.name', 'Musa Kato');

    // One who carried an order stays on record, switched off; one who never did may go.
    $variant = stockedProduct($shop, $location, $fx);
    ['area' => $area] = servedArea($shop);
    $this->withHeader('X-Buyer-Token', buyerToken())->postJson('/api/v1/public/orders', [
        'checkout_id' => (string) Str::ulid(), 'name' => 'Aisha', 'street' => 'Ntinda Road', 'delivery_area_id' => $area->id,
        'lines' => [['variant_id' => $variant->id, 'quantity' => 1]],
    ])->assertCreated();
    $this->flushHeaders();
    $part = ShopOrder::query()->sole();
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Confirmed'])->assertOk();
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Out for delivery', 'rider_id' => $rider['id']])->assertOk();

    $this->deleteJson("/api/v1/riders/{$rider['id']}")->assertUnprocessable();
    $this->putJson("/api/v1/riders/{$rider['id']}", ['is_active' => false])->assertOk();
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Delivered'])->assertOk();

    $spare = $this->postJson("/api/v1/vendors/{$vendor->id}/riders", ['name' => 'Spare', 'phone' => '0700555666'])->json('data');
    $this->deleteJson("/api/v1/riders/{$spare['id']}")->assertOk();

    actingAsRole('Vendor');
    $this->postJson("/api/v1/vendors/{$vendor->id}/riders", ['name' => 'Intruder', 'phone' => '0700333444'])->assertForbidden();
});
