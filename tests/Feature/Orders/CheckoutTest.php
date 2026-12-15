<?php

use App\Enums\ShopOrderStatus;
use App\Jobs\SendSmsJob;
use App\Models\Order;
use App\Models\Shop;
use App\Models\StockLevel;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\OrderPlaced;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
});

/** @return array<string, mixed> */
function orderBody(array $lines, ?string $areaId, array $extra = []): array
{
    return [
        'checkout_id' => (string) Str::ulid(),
        'name' => 'Aisha Nansubuga',
        'lines' => $lines,
        'delivery_area_id' => $areaId,
        'street' => 'Plot 4, Ntinda Road, blue gate',
        ...$extra,
    ];
}

it('prices a cart with its price break and the delivery fee, without writing anything', function () {
    ['shop' => $shop, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx, price: 5000, onHand: '30');
    $variant->priceBreaks()->create(['min_quantity' => 12, 'unit_price' => 4500]);
    ['area' => $area] = servedArea($shop);

    $quote = $this->postJson('/api/v1/public/checkout/quote', ['lines' => [['variant_id' => $variant->id, 'quantity' => 12]], 'delivery_area_id' => $area->id])
        ->assertOk()->json('data');

    expect($quote['can_place'])->toBeTrue()
        ->and($quote['items_total'])->toBe(54000)
        ->and($quote['delivery_total'])->toBe(5000)
        ->and($quote['total'])->toBe(59000)
        ->and($quote['shops'][0]['fulfilment'])->toBe('Delivery')
        ->and($quote['shops'][0]['items'][0]['unit_price'])->toBe(4500)
        ->and(Order::query()->count())->toBe(0)
        ->and(StockLevel::query()->value('reserved'))->toBe('0.000');
});

it('says why a shop cannot get the cart to the buyer', function () {
    ['shop' => $shop, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx, onHand: '2');
    servedArea($shop);
    ['area' => $elsewhere] = servedArea(Shop::factory()->for(Vendor::factory()->approved())->active()->create(), name: 'Gulu');
    $shop->update(['allows_pickup' => false]);

    $quote = $this->postJson('/api/v1/public/checkout/quote', ['lines' => [['variant_id' => $variant->id, 'quantity' => 3]], 'delivery_area_id' => $elsewhere->id])->json('data');

    expect($quote['can_place'])->toBeFalse()
        ->and($quote['shops'][0]['problems'])->toContain('Round Basin: only 2 left.')
        ->and($quote['shops'][0]['problems'])->toContain('Home Nest does not deliver to Gulu yet.');
});

it('offers pay on delivery only up to the area limit, and always at collection', function () {
    ['shop' => $shop, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx, price: 100000, onHand: '10');
    ['area' => $area] = servedArea($shop, podUpTo: 150000);
    $line = [['variant_id' => $variant->id, 'quantity' => 2]];

    // Over the limit, a buyer who asked for nothing is offered the first way open online instead.
    $delivered = $this->postJson('/api/v1/public/checkout/quote', ['lines' => $line, 'delivery_area_id' => $area->id])->json('data.shops.0');
    expect($delivered['payment_methods'][0]['available'])->toBeFalse()
        ->and($delivered['payment_method'])->toBe('Mobile Money')
        ->and($delivered['problems'])->toBe([]);

    $asked = $this->postJson('/api/v1/public/checkout/quote', ['lines' => $line, 'delivery_area_id' => $area->id, 'shops' => [$shop->id => ['payment_method' => 'Pay on delivery']]])->json('data.shops.0');
    expect($asked['problems'][0])->toContain('up to UGX 150,000');

    $collected = $this->postJson('/api/v1/public/checkout/quote', ['lines' => $line, 'delivery_area_id' => $area->id, 'shops' => [$shop->id => ['fulfilment' => 'Collect']]])->json('data');
    expect($collected['can_place'])->toBeTrue()
        ->and($collected['delivery_total'])->toBe(0)
        ->and($collected['shops'][0]['location']['name'])->toBe('Main shop');
});

it('keeps collect only items out of delivery', function () {
    ['shop' => $shop, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx, attributes: ['collect_only' => true]);
    ['area' => $area] = servedArea($shop);

    $part = $this->postJson('/api/v1/public/checkout/quote', ['lines' => [['variant_id' => $variant->id, 'quantity' => 1]], 'delivery_area_id' => $area->id])->json('data.shops.0');

    expect($part['fulfilment'])->toBe('Collect')
        ->and($part['delivery']['reason'])->toBe('Some items here are for collection only.');
});

it('places an order: one per shop, stock held, the shop and the buyer told', function () {
    Queue::fake([SendSmsJob::class]);
    ['shop' => $shop, 'owner' => $owner, 'location' => $location, 'fx' => $fx] = openShop();
    $basin = stockedProduct($shop, $location, $fx, onHand: '10');
    ['area' => $area] = servedArea($shop);

    ['shop' => $other, 'location' => $otherLocation] = (function () {
        $owner = User::factory()->create();
        $shop = Shop::factory()->for(Vendor::factory()->approved()->ownedBy($owner))->active()->create(['name' => 'Kitchen Corner', 'slug' => 'kitchen-corner']);

        return ['shop' => $shop, 'location' => $shop->locations()->create(['name' => 'Store', 'address' => 'Plot 9', 'area' => 'Ntinda', 'is_default' => true])];
    })();
    $pan = stockedProduct($other, $otherLocation, $fx, name: 'Frying Pan', price: 30000, onHand: '4');
    servedArea($other, fee: 3000);

    $response = $this->withHeader('X-Buyer-Token', buyerToken())->postJson('/api/v1/public/orders', orderBody(
        [['variant_id' => $basin->id, 'quantity' => 3], ['variant_id' => $pan->id, 'quantity' => 1]],
        $area->id,
        ['email' => 'aisha@example.com', 'source' => 'WhatsApp'],
    ))->assertCreated();

    $order = Order::query()->with('shopOrders.items', 'shopOrders.changes')->sole();
    expect($order->number)->toStartWith('KZ')
        ->and($order->total)->toBe(15000 + 5000 + 30000 + 3000)
        ->and($order->source)->toBe('whatsapp')
        ->and($order->shopOrders)->toHaveCount(2)
        ->and($order->shopOrders[0]->status)->toBe(ShopOrderStatus::Placed)
        ->and($order->shopOrders[0]->changes)->toHaveCount(1)
        ->and(StockLevel::query()->where('product_variant_id', $basin->id)->value('reserved'))->toBe('3.000')
        ->and($response->json('data.parts.1.shop.name'))->toBe('Kitchen Corner');

    Notification::assertSentTo($owner, OrderPlaced::class);
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => $job->phone === '256772123456' && str_contains($job->message, $order->number));
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => $job->phone === $shop->phone && str_contains($job->message, "{$order->number}-1"));

    // The buyer's name and address are kept for next time.
    $this->withHeader('X-Buyer-Token', buyerToken())->getJson('/api/v1/public/buyer')
        ->assertJsonPath('data.name', 'Aisha Nansubuga')
        ->assertJsonPath('data.addresses.0.area', 'Ntinda, Kampala');
});

it('places a checkout once, however many times it is sent', function () {
    ['shop' => $shop, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx, onHand: '10');
    ['area' => $area] = servedArea($shop);
    $body = orderBody([['variant_id' => $variant->id, 'quantity' => 2]], $area->id);

    $first = $this->withHeader('X-Buyer-Token', buyerToken())->postJson('/api/v1/public/orders', $body)->assertCreated()->json('data.number');
    $again = $this->withHeader('X-Buyer-Token', buyerToken())->postJson('/api/v1/public/orders', $body)->assertOk()->json('data.number');

    expect($again)->toBe($first)
        ->and(Order::query()->count())->toBe(1)
        ->and(StockLevel::query()->value('reserved'))->toBe('2.000');

    // Someone else cannot read it by reusing the id.
    $this->withHeader('X-Buyer-Token', buyerToken('256701111111'))->postJson('/api/v1/public/orders', $body)->assertJsonValidationErrors('checkout_id');
});

it('refuses to place without a phone, an address, or stock', function () {
    ['shop' => $shop, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx, onHand: '1');
    ['area' => $area] = servedArea($shop);

    // No code is needed (D47), but a phone is: the rider calls it.
    $this->postJson('/api/v1/public/orders', orderBody([['variant_id' => $variant->id, 'quantity' => 1]], $area->id))->assertJsonValidationErrors('phone');

    $this->withHeader('X-Buyer-Token', buyerToken())->postJson('/api/v1/public/orders', orderBody([['variant_id' => $variant->id, 'quantity' => 1]], $area->id, ['street' => '']))
        ->assertJsonValidationErrors('street');

    $this->withHeader('X-Buyer-Token', buyerToken())->postJson('/api/v1/public/orders', orderBody([['variant_id' => $variant->id, 'quantity' => 2]], $area->id))
        ->assertJsonPath('errors.lines.0', 'Round Basin: only 1 left.');

    expect(Order::query()->count())->toBe(0);
});

it('lets a buyer follow their orders, and anyone with the phone and number track one', function () {
    ['shop' => $shop, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx);
    ['area' => $area] = servedArea($shop);
    $number = $this->withHeader('X-Buyer-Token', buyerToken())->postJson('/api/v1/public/orders', orderBody([['variant_id' => $variant->id, 'quantity' => 1]], $area->id))->json('data.number');

    $this->withHeader('X-Buyer-Token', buyerToken())->getJson('/api/v1/public/orders')->assertJsonPath('data.0.number', $number)->assertJsonPath('meta.total', 1);
    $this->withHeader('X-Buyer-Token', buyerToken())->getJson("/api/v1/public/orders/{$number}")->assertJsonPath('data.street', 'Plot 4, Ntinda Road, blue gate');
    $this->withHeader('X-Buyer-Token', buyerToken('256701111111'))->getJson("/api/v1/public/orders/{$number}")->assertNotFound();

    $this->flushHeaders();
    $tracked = $this->postJson('/api/v1/public/orders/track', ['phone' => '0772 123456', 'number' => strtolower($number)])->assertOk();
    expect($tracked->json('data'))->not->toHaveKey('street')
        ->and($tracked->json('data.buyer_phone'))->toBe('07** *** 456')
        ->and($tracked->json('data.parts.0.status'))->toBe('Placed')
        ->and($tracked->json('data.parts.0.can_cancel'))->toBeFalse();

    $this->postJson('/api/v1/public/orders/track', ['phone' => '0701111111', 'number' => $number])->assertJsonValidationErrors('number');
});
