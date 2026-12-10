<?php

use App\Models\DeliveryArea;
use App\Models\Shop;
use App\Models\ShopOrder;
use Database\Seeders\UgandaPlacesSeeder;
use Illuminate\Support\Str;

it('lets the Admin keep a tree of places, read a level or a search at a time', function () {
    actingAsAdmin();
    $uganda = $this->postJson('/api/v1/delivery-areas', ['name' => 'Uganda', 'level' => 'Country'])->assertCreated()->json('data');
    $kampala = $this->postJson('/api/v1/delivery-areas', ['name' => 'Kampala', 'level' => 'District', 'parent_id' => $uganda['id']])->assertCreated()->json('data');
    $ntinda = $this->postJson('/api/v1/delivery-areas', ['name' => 'Ntinda', 'level' => 'Parish', 'parent_id' => $kampala['id'], 'latitude' => 0.3542, 'longitude' => 32.6141])->assertCreated()->json('data');
    $this->postJson('/api/v1/delivery-areas', ['name' => 'Kololo', 'level' => 'Parish', 'parent_id' => $kampala['id']])->assertCreated();
    $this->postJson('/api/v1/delivery-areas', ['name' => 'Ntinda', 'level' => 'Parish', 'parent_id' => $kampala['id']])->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/delivery-areas', ['name' => 'Bukoto', 'parent_id' => $kampala['id']])->assertJsonValidationErrors('level');
    $this->postJson('/api/v1/delivery-areas', ['name' => 'Pinned', 'level' => 'Parish', 'parent_id' => $kampala['id'], 'latitude' => 0.3])->assertJsonValidationErrors('longitude');

    // A level, by name, with what is inside each; the countries without a parent.
    $this->getJson('/api/v1/delivery-areas')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.places_count', 1);
    $this->getJson("/api/v1/delivery-areas?filter[parent_id]={$kampala['id']}")
        ->assertJsonPath('data.0.name', 'Kololo')->assertJsonPath('data.1.name', 'Ntinda')
        ->assertJsonPath('data.1.ancestors.1.name', 'Kampala')->assertJsonPath('data.1.label', 'Ntinda, Kampala');
    // A search through every level, with where each is.
    $this->getJson('/api/v1/delivery-areas?filter[search]=ntin')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.depth', 3);
    $this->getJson("/api/v1/delivery-areas/{$kampala['id']}")->assertJsonPath('child_level', 'Parish')->assertJsonPath('data.ancestors.0.name', 'Uganda');
    // Best match first: the name itself, then names starting with it, then the rest, whatever the alphabet says.
    $this->postJson('/api/v1/delivery-areas', ['name' => 'Ankampala', 'level' => 'Parish', 'parent_id' => $kampala['id']])->assertCreated();
    $this->postJson('/api/v1/delivery-areas', ['name' => 'Kampala central', 'level' => 'Parish', 'parent_id' => $kampala['id']])->assertCreated();
    $this->getJson('/api/v1/delivery-areas?filter[search]=kampala')->assertJsonPath('meta.total', 3)
        ->assertJsonPath('data.0.name', 'Kampala')->assertJsonPath('data.1.name', 'Kampala central')->assertJsonPath('data.2.name', 'Ankampala');
    $this->getJson('/api/v1/public/delivery-areas?search=KAMPALA')->assertJsonPath('data.0.label', 'Kampala')->assertJsonPath('data.2.name', 'Ankampala');

    // Off: it and everything under it leave the buyer's search.
    $this->putJson("/api/v1/delivery-areas/{$kampala['id']}", ['is_active' => false])->assertOk();
    $this->getJson('/api/v1/public/delivery-areas?search=ntinda')->assertJsonPath('meta.total', 0);
    $this->getJson('/api/v1/delivery-areas?filter[search]=ntinda&filter[active]=1')->assertJsonPath('meta.total', 0);
    $this->putJson("/api/v1/delivery-areas/{$kampala['id']}", ['is_active' => true])->assertOk();
    $this->getJson('/api/v1/public/delivery-areas?search=ntinda')->assertJsonPath('data.0.label', 'Ntinda, Kampala');

    $this->putJson("/api/v1/delivery-areas/{$ntinda['id']}", ['parent_id' => $uganda['id']])->assertJsonValidationErrors('parent_id');
    $this->deleteJson("/api/v1/delivery-areas/{$kampala['id']}")->assertUnprocessable();
    $this->deleteJson("/api/v1/delivery-areas/{$ntinda['id']}")->assertOk();
});

it('keeps the list of places from vendors, who may read it', function () {
    actingAsRole('Vendor');
    $this->getJson('/api/v1/delivery-areas')->assertOk();
    $this->postJson('/api/v1/delivery-areas', ['name' => 'Kampala', 'level' => 'District'])->assertForbidden();
});

it('names a place as buyers read it: most specific first, the country left out, a repeated name once', function () {
    expect(DeliveryArea::labelFrom(['Uganda', 'Buganda', 'Kampala', 'Nakawa division', 'Nakawa division', 'Ntinda', 'Village 1']))
        ->toBe('Village 1, Ntinda, Nakawa division, Kampala')
        ->and(DeliveryArea::labelFrom(['Uganda', 'Buganda', 'Kampala']))->toBe('Kampala, Buganda')
        ->and(DeliveryArea::labelFrom(['Uganda']))->toBe('Uganda');
});

it('imports the Uganda register once, however often it runs', function () {
    $file = 'storage/framework/testing/places-'.Str::random(6).'.csv.gz';
    @mkdir(base_path('storage/framework/testing'), 0777, true);
    file_put_contents(base_path($file), gzencode(implode("\n", [
        'region,district,county,sub_county,parish,village',
        'Buganda,Kampala,Nakawa division,Nakawa division,Ntinda,Village 1',
        'Buganda,Kampala,Nakawa division,Nakawa division,Ntinda,Village 2',
        'Buganda,Kampala,Nakawa division,Nakawa division,Kiwatule,Kiwatule Central',
        'Busoga,Jinja,Jinja municipality,Central division,Main Street,Village 1',
    ])."\n"));

    try {
        $seeder = new UgandaPlacesSeeder;
        $seeder->file = $file;
        $seeder->run();
        $seeder->run();
    } finally {
        @unlink(base_path($file));
    }

    // Uganda, 2 regions, 2 districts, 2 counties, 2 sub-counties, 3 parishes, 4 villages.
    expect(DeliveryArea::query()->count())->toBe(16)
        ->and(DeliveryArea::query()->where('level', 'Village')->count())->toBe(4)
        ->and(DeliveryArea::query()->where('name', 'Village 2')->sole()->label())->toBe('Village 2, Ntinda, Nakawa division, Kampala');
});

it('lets a shop set terms on any place, the nearest place with terms winning at checkout', function () {
    ['shop' => $shop, 'owner' => $owner, 'location' => $location, 'fx' => $fx] = openShop();
    $uganda = place('Uganda', 'Country');
    $kampala = place('Kampala', 'District', $uganda);
    $nakawa = place('Nakawa division', 'Sub-county', $kampala);
    $ntinda = place('Ntinda', 'Parish', $nakawa);
    $kololo = place('Kololo', 'Parish', place('Central division', 'Sub-county', $kampala));
    $jinja = place('Jinja', 'District', $uganda);
    $this->actingAs($owner, 'sanctum');

    // Collection off needs somewhere delivered to.
    $this->putJson("/api/v1/shops/{$shop->id}/delivery", ['allows_pickup' => false])->assertJsonValidationErrors('allows_pickup');

    $terms = ['delivers' => true, 'fee' => 5000, 'usual_time' => 'Same day', 'allows_pay_on_delivery' => true, 'pay_on_delivery_up_to' => 200000];
    $this->postJson("/api/v1/shops/{$shop->id}/delivery-areas", ['delivery_area_id' => $nakawa->id, 'delivers' => false])->assertJsonValidationErrors('delivers');
    $this->postJson("/api/v1/shops/{$shop->id}/delivery-areas", [...$terms, 'delivery_area_id' => $kampala->id])->assertCreated()->assertJsonPath('data.place.label', 'Kampala');
    $this->postJson("/api/v1/shops/{$shop->id}/delivery-areas", [...$terms, 'delivery_area_id' => $kampala->id])->assertJsonValidationErrors('delivery_area_id');
    $this->postJson("/api/v1/shops/{$shop->id}/delivery-areas", [...$terms, 'delivery_area_id' => $nakawa->id, 'fee' => 7000, 'usual_time' => 'Next day'])->assertCreated();
    $kololoTerms = $this->postJson("/api/v1/shops/{$shop->id}/delivery-areas", ['delivery_area_id' => $kololo->id, 'delivers' => false, 'fee' => 1])->assertCreated()
        ->assertJsonPath('data.fee', null)->json('data');
    $this->putJson("/api/v1/shops/{$shop->id}/delivery", ['allows_pickup' => false])->assertOk()->assertJsonPath('data.delivering_count', 2);

    $this->getJson("/api/v1/shops/{$shop->id}/delivery-areas")->assertJsonPath('meta.total', 3)->assertJsonPath('data.0.place.name', 'Kampala');
    $this->getJson("/api/v1/shops/{$shop->id}/delivery-areas?filter[search]=kolo")->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.delivers', false);

    // Ntinda is priced by Nakawa's terms, a place elsewhere in Kampala by Kampala's; Kololo and Jinja are not delivered to.
    $variant = stockedProduct($shop, $location, $fx);
    $lines = [['variant_id' => $variant->id, 'quantity' => 1]];
    $this->flushHeaders();
    $this->postJson('/api/v1/public/checkout/quote', ['lines' => $lines, 'delivery_area_id' => $ntinda->id])
        ->assertJsonPath('data.area.name', 'Ntinda, Nakawa division, Kampala')
        ->assertJsonPath('data.shops.0.delivery.fee', 7000)->assertJsonPath('data.shops.0.delivery.usual_time', 'Next day');
    $this->postJson('/api/v1/public/checkout/quote', ['lines' => $lines, 'delivery_area_id' => place('Makindye', 'Sub-county', $kampala)->id])
        ->assertJsonPath('data.shops.0.delivery.fee', 5000);
    $this->postJson('/api/v1/public/checkout/quote', ['lines' => $lines, 'delivery_area_id' => $kololo->id])
        ->assertJsonPath('data.shops.0.delivery.available', false)->assertJsonPath('data.can_place', false);
    $this->postJson('/api/v1/public/checkout/quote', ['lines' => $lines, 'delivery_area_id' => $jinja->id])
        ->assertJsonPath('data.shops.0.delivery.available', false);

    // Buyers start from the places shops deliver to; a search finds any place.
    $this->getJson('/api/v1/public/delivery-areas')->assertJsonPath('meta.total', 2);
    $this->getJson('/api/v1/public/delivery-areas?search=jin')->assertJsonPath('data.0.label', 'Jinja');

    // Without collection, the last place delivered to stays.
    $this->actingAs($owner, 'sanctum');
    $nakawaTerms = $this->getJson("/api/v1/shops/{$shop->id}/delivery-areas?filter[search]=nakawa")->json('data.0');
    $kampalaTerms = $this->getJson("/api/v1/shops/{$shop->id}/delivery-areas?filter[search]=kampala")->json('data.0');
    $this->deleteJson("/api/v1/shops/{$shop->id}/delivery-areas", ['ids' => [$nakawaTerms['id'], $kampalaTerms['id']]])->assertJsonValidationErrors('ids');
    $this->putJson("/api/v1/shops/{$shop->id}/delivery-areas/{$kampalaTerms['id']}", ['delivers' => true, 'fee' => 6000, 'usual_time' => 'Same day', 'allows_pay_on_delivery' => false])
        ->assertOk()->assertJsonPath('data.fee', 6000)->assertJsonPath('data.pay_on_delivery_up_to', null);
    $this->deleteJson("/api/v1/shops/{$shop->id}/delivery-areas", ['ids' => [$nakawaTerms['id'], $kololoTerms['id']]])->assertOk();

    // Another shop's terms are not this shop's to change.
    $other = Shop::factory()->active()->create(['slug' => 'othershop']);
    $this->putJson("/api/v1/shops/{$other->id}/delivery-areas/{$kampalaTerms['id']}", ['delivers' => true, 'fee' => 1, 'usual_time' => 'x', 'allows_pay_on_delivery' => false])->assertForbidden();
});

it('lets a shop ask for a missing place, and the Admin add it or say why not', function () {
    ['shop' => $shop, 'owner' => $owner] = openShop();
    $kampala = place('Kampala', 'District', place('Uganda', 'Country'));
    place('Ntinda', 'Parish', $kampala);
    $this->actingAs($owner, 'sanctum');

    $this->postJson("/api/v1/shops/{$shop->id}/delivery-area-requests", ['name' => 'ntinda', 'parent_id' => $kampala->id])->assertJsonValidationErrors('name');
    $asked = $this->postJson("/api/v1/shops/{$shop->id}/delivery-area-requests", ['name' => 'Kiwatule', 'parent_id' => $kampala->id, 'note' => 'Near the Shell'])->assertCreated()->json('data');
    $this->postJson("/api/v1/shops/{$shop->id}/delivery-area-requests", ['name' => 'Kiwatule', 'parent_id' => $kampala->id])->assertJsonValidationErrors('name');
    $declined = $this->postJson("/api/v1/shops/{$shop->id}/delivery-area-requests", ['name' => 'Moon', 'parent_id' => $kampala->id])->assertCreated()->json('data');
    $this->getJson('/api/v1/delivery-area-requests')->assertJsonPath('meta.total', 2);
    $this->postJson("/api/v1/delivery-area-requests/{$asked['id']}/add", ['name' => 'Kiwatule', 'level' => 'Parish', 'parent_id' => $kampala->id])->assertForbidden();

    $admin = actingAsAdmin();
    $this->getJson('/api/v1/delivery-area-requests?filter[status]=Pending')->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.parent.label', 'Kampala');
    $this->postJson("/api/v1/delivery-area-requests/{$asked['id']}/add", ['name' => 'Kiwatule', 'level' => 'Parish', 'parent_id' => $kampala->id])
        ->assertOk()->assertJsonPath('data.status', 'Added')->assertJsonPath('data.area.label', 'Kiwatule, Kampala');
    $this->postJson("/api/v1/delivery-area-requests/{$asked['id']}/add", ['delivery_area_id' => $kampala->id])->assertJsonValidationErrors('status');
    $this->postJson("/api/v1/delivery-area-requests/{$declined['id']}/decline", [])->assertJsonValidationErrors('answer');
    $this->postJson("/api/v1/delivery-area-requests/{$declined['id']}/decline", ['answer' => 'Not a place in Kampala.'])->assertOk();

    expect($owner->notifications()->count())->toBe(2)
        ->and(DeliveryArea::query()->where('name', 'Kiwatule')->sole()->parent_id)->toBe($kampala->id)
        ->and($admin->id)->not->toBeNull();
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
