<?php

/**
 * Sales a shop records itself on the phone app (D49): walk-ins handed over and paid at once, orders by phone call or
 * WhatsApp; the phone's id makes a repeat the same sale; commission only where D49 says.
 */

use App\Enums\LedgerKind;
use App\Jobs\SendSmsJob;
use App\Models\Order;
use App\Models\ProductOption;
use App\Models\ProductOptionValue;
use App\Models\ShopLedgerEntry;
use App\Models\ShopOrder;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    Queue::fake([SendSmsJob::class]);
});

function recordingShop(): array
{
    ['shop' => $shop, 'owner' => $owner, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx, onHand: '10', price: 5000);
    test()->actingAs($owner, 'sanctum');

    return ['shop' => $shop, 'owner' => $owner, 'variant' => $variant];
}

function levelOf(string $variantId): array
{
    $level = StockLevel::query()->where('product_variant_id', $variantId)->sole();

    return [$level->on_hand, $level->reserved];
}

it('records a walk-in as handed over and paid, sells the stock, and takes no commission', function () {
    ['shop' => $shop, 'variant' => $variant] = recordingShop();
    $id = strtolower((string) Str::ulid());
    $sale = ['id' => $id, 'channel' => 'Walk-in', 'payment_method' => 'Cash', 'recorded_at' => now()->subMinutes(40)->toIso8601ZuluString(),
        'lines' => [['variant_id' => $variant->id, 'quantity' => '2', 'unit_price' => 4500]]];

    $this->postJson("/api/v1/shops/{$shop->id}/recorded-orders", $sale)
        ->assertCreated()
        ->assertJsonPath('data.status', 'Collected')
        ->assertJsonPath('data.channel', 'Walk-in')
        ->assertJsonPath('data.buyer.name', 'Walk-in buyer')
        ->assertJsonPath('data.total', 9000)
        // Paid there and then (it was silently dropped before, found recording a sale on the website, 15 Dec 2026).
        ->assertJsonPath('data.paid_at', fn (?string $at) => $at !== null);
    expect(levelOf($variant->id))->toBe(['8.000', '0.000']);

    // Sent again (the phone never heard the answer): the same sale, not a second one.
    $this->postJson("/api/v1/shops/{$shop->id}/recorded-orders", [...$sale, 'id' => strtoupper($id)])->assertOk()->assertJsonPath('message', fn (string $m) => str_starts_with($m, 'Already saved'));
    expect(Order::query()->count())->toBe(1)->and(levelOf($variant->id))->toBe(['8.000', '0.000']);

    $order = Order::query()->sole();
    expect($order->recorded_at->lessThan(now()->subMinutes(30)))->toBeTrue()
        ->and(ShopLedgerEntry::query()->whereIn('kind', [LedgerKind::CommissionOwed, LedgerKind::ServiceFee])->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('records a phone order as confirmed, tells the buyer, and owes the commission when delivered', function () {
    ['shop' => $shop, 'variant' => $variant] = recordingShop();

    $this->postJson("/api/v1/shops/{$shop->id}/recorded-orders", ['id' => (string) Str::ulid(), 'channel' => 'Phone call', 'payment_method' => 'Pay on delivery', 'fulfilment' => 'Delivery',
        'lines' => [['variant_id' => $variant->id, 'quantity' => '3']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['name', 'phone']);

    $made = $this->postJson("/api/v1/shops/{$shop->id}/recorded-orders", ['id' => (string) Str::ulid(), 'channel' => 'Phone call', 'payment_method' => 'Pay on delivery', 'fulfilment' => 'Delivery',
        'name' => 'Aisha', 'phone' => '0772 123456', 'delivery_fee' => 3000, 'street' => 'Ntinda Road',
        'lines' => [['variant_id' => $variant->id, 'quantity' => '3']]])
        ->assertCreated()
        ->assertJsonPath('data.status', 'Confirmed')
        ->assertJsonPath('data.total', 18000)
        ->assertJsonPath('data.buyer.phone', '256772123456')
        ->assertJsonPath('data.paid_at', null);
    expect(levelOf($variant->id))->toBe(['10.000', '3.000']);
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => $job->phone === '256772123456' && str_contains($job->message, 'recorded your order'));

    $part = ShopOrder::query()->sole();
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Out for delivery', 'rider_name' => 'Musa', 'rider_phone' => '0700 111222'])->assertOk();
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Delivered'])->assertOk();
    expect(ShopLedgerEntry::query()->where('kind', LedgerKind::CommissionOwed)->count())->toBe(1)
        ->and(ShopLedgerEntry::query()->where('kind', LedgerKind::ServiceFee)->count())->toBe(0);
    expect($made->json('data.channel'))->toBe('Phone call');
});

it('refuses a sale short of stock with how many Kheengz has, another shop\'s product, and strangers', function () {
    ['shop' => $shop, 'variant' => $variant] = recordingShop();
    $sale = fn (array $over = []) => ['id' => (string) Str::ulid(), 'channel' => 'Walk-in', 'payment_method' => 'Cash', 'lines' => [['variant_id' => $variant->id, 'quantity' => '12']], ...$over];

    $this->postJson("/api/v1/shops/{$shop->id}/recorded-orders", $sale())
        ->assertUnprocessable()->assertJsonPath('errors.lines.0', fn (string $m) => str_contains($m, 'only 10.000') || str_contains($m, 'only 10'));
    $this->postJson("/api/v1/shops/{$shop->id}/recorded-orders", $sale(['lines' => [['variant_id' => strtolower((string) Str::ulid()), 'quantity' => '1']]]))
        ->assertUnprocessable()->assertJsonValidationErrors('lines.0.variant_id');
    // A walk-in is paid there and then: never "pay on delivery".
    $this->postJson("/api/v1/shops/{$shop->id}/recorded-orders", $sale(['payment_method' => 'Pay on delivery', 'lines' => [['variant_id' => $variant->id, 'quantity' => '1']]]))
        ->assertUnprocessable()->assertJsonValidationErrors('payment_method');

    $this->actingAs(User::factory()->create(), 'sanctum');
    $this->postJson("/api/v1/shops/{$shop->id}/recorded-orders", $sale(['lines' => [['variant_id' => $variant->id, 'quantity' => '1']]]))->assertForbidden();
    expect(Order::query()->count())->toBe(0);
});

it('lets the phone download the shop\'s products to sell from, with prices and free stock', function () {
    ['shop' => $shop, 'variant' => $variant] = recordingShop();
    // A variant with an option (its label reads the option values: the phone found this missing, 14 Dec 2026).
    $colour = ProductOption::query()->create(['product_id' => $variant->product_id, 'name' => 'Colour', 'position' => 0]);
    $variant->optionValues()->attach(ProductOptionValue::query()->create(['product_option_id' => $colour->id, 'value' => 'Blue', 'position' => 0]));

    $this->getJson('/api/v1/sync/changes')->assertOk()->assertJsonPath('kinds', ['shop_orders', 'products'])->assertJsonPath('counts.products', 1);
    $this->getJson('/api/v1/sync/products')->assertOk()
        ->assertJsonPath('data.0.id', $variant->product_id)
        ->assertJsonPath('data.0.shop_name', $shop->name)
        ->assertJsonPath('data.0.variants.0.id', $variant->id)
        ->assertJsonPath('data.0.variants.0.label', 'Blue')
        ->assertJsonPath('data.0.variants.0.price', 5000)
        ->assertJsonPath('data.0.variants.0.free', '10');

    $this->actingAs(User::factory()->create(), 'sanctum');
    $this->getJson('/api/v1/sync/changes')->assertJsonPath('kinds', []);
    $this->getJson('/api/v1/sync/products')->assertForbidden();
});

it('sends a product to the phone again when its stock changes, so its free count stays true', function () {
    ['shop' => $shop, 'variant' => $variant] = recordingShop();
    $this->travel(2)->seconds();
    $since = now()->toIso8601ZuluString();
    $this->travel(2)->seconds();
    $this->getJson('/api/v1/sync/changes?since='.urlencode($since))->assertJsonPath('changed', []);

    $this->postJson("/api/v1/shops/{$shop->id}/recorded-orders", ['id' => (string) Str::ulid(), 'channel' => 'Walk-in', 'payment_method' => 'Cash', 'lines' => [['variant_id' => $variant->id, 'quantity' => '4']]])->assertCreated();

    $this->getJson('/api/v1/sync/changes?since='.urlencode($since))->assertJsonPath('changed', ['shop_orders', 'products']);
    $this->getJson('/api/v1/sync/products?since='.urlencode($since))->assertJsonPath('data.0.variants.0.free', '6');
});

it('takes a stock change made on the phone once, at the phone\'s time, and the phone gets the new figures', function () {
    ['shop' => $shop, 'variant' => $variant] = recordingShop();
    $location = $shop->locations()->sole();
    $id = strtolower((string) Str::ulid());
    $change = ['id' => $id, 'variant_id' => $variant->id, 'location_id' => $location->id, 'reason' => 'Received', 'quantity' => '5', 'recorded_at' => now()->subHour()->toIso8601ZuluString(), 'note' => 'Delivery from the depot'];

    $this->postJson("/api/v1/products/{$variant->product_id}/stock", $change)->assertCreated();
    $this->postJson("/api/v1/products/{$variant->product_id}/stock", [...$change, 'id' => strtoupper($id)])->assertOk()->assertJsonPath('message', 'Already saved.');
    expect(levelOf($variant->id))->toBe(['15.000', '0.000']);

    $movement = StockMovement::query()->findOrFail($id);
    expect($movement->recorded_at->lessThan(now()->subMinutes(50)))->toBeTrue()
        ->and($movement->created_at->greaterThan($movement->recorded_at))->toBeTrue();

    // The phone's products carry the figures per place and the shop's places.
    $this->getJson('/api/v1/sync/products')->assertOk()
        ->assertJsonPath('data.0.variants.0.on_hand', '15')
        ->assertJsonPath('data.0.variants.0.levels.0.location_id', $location->id)
        ->assertJsonPath('data.0.locations.0.id', $location->id);
});

it('lists what the shop can sell for a sale recorded on the website: products on sale, searched, with stock', function () {
    ['shop' => $shop, 'variant' => $variant] = recordingShop();
    $variant->product->update(['name' => 'Round Basin']);
    $hidden = stockedProduct($shop, $shop->locations()->firstOrFail(), ['basins' => $variant->product->category, 'piece' => $variant->unit], name: 'Hidden Bucket');
    $hidden->product->update(['status' => 'Hidden']);

    $this->getJson("/api/v1/shops/{$shop->id}/sale-products")->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Round Basin')
        ->assertJsonPath('data.0.variants.0.price', 5000)
        ->assertJsonPath('data.0.variants.0.free', '10');
    $this->getJson("/api/v1/shops/{$shop->id}/sale-products?search=basin")->assertJsonCount(1, 'data');
    $this->getJson("/api/v1/shops/{$shop->id}/sale-products?search=bucket")->assertJsonCount(0, 'data');

    // Only the shop's own people.
    $this->actingAs(User::factory()->create(['status' => 'Active']), 'sanctum');
    $this->getJson("/api/v1/shops/{$shop->id}/sale-products")->assertForbidden();
});
