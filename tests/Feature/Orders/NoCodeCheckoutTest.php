<?php

/**
 * Buying with a name and a phone, no account and no code (D47): the order is placed for that phone, the device that
 * placed it follows, pays and cancels it with the key it kept (its checkout_id, X-Order-Key), and nothing it typed
 * changes what a buyer who confirmed that phone has saved. Seeing every order of a phone still needs the code.
 */

use App\Models\Buyer;
use App\Models\Order;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
});

it('places an order with a name and a phone, and lets the device that placed it follow it, and no one else', function () {
    ['shop' => $shop, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx, onHand: '10');
    ['area' => $area] = servedArea($shop);
    $key = (string) Str::ulid();
    $body = ['checkout_id' => $key, 'name' => 'Aisha Nansubuga', 'phone' => '0772 123456', 'lines' => [['variant_id' => $variant->id, 'quantity' => 2]],
        'delivery_area_id' => $area->id, 'street' => 'Plot 4, Ntinda Road'];

    $number = $this->postJson('/api/v1/public/orders', $body)->assertCreated()->json('data.number');
    expect(Order::query()->sole()->buyer_phone)->toBe('256772123456');
    // A second tap, or a retry after a dropped answer: the same order.
    $this->postJson('/api/v1/public/orders', $body)->assertOk()->assertJsonPath('data.number', $number);

    // The device follows its order with the key it kept; without it, or with another, nothing shows.
    $this->withHeader('X-Order-Key', $key)->getJson("/api/v1/public/orders/{$number}")->assertOk()->assertJsonPath('data.street', 'Plot 4, Ntinda Road');
    $this->flushHeaders()->getJson("/api/v1/public/orders/{$number}")->assertUnauthorized();
    $this->flushHeaders()->withHeader('X-Order-Key', (string) Str::ulid())->getJson("/api/v1/public/orders/{$number}")->assertNotFound();
    // Every order of the phone still needs the code (D47: someone typing your number must not read your orders).
    $this->flushHeaders()->withHeader('X-Order-Key', $key)->getJson('/api/v1/public/orders')->assertUnauthorized();

    // It can cancel its own order while the shop has not confirmed it.
    $this->flushHeaders()->withHeader('X-Order-Key', $key)->postJson("/api/v1/public/orders/{$number}/parts/1/cancel", ['reason' => 'Ordered twice'])
        ->assertOk()->assertJsonPath('data.parts.0.status', 'Cancelled');
});

it('changes nothing a confirmed buyer saved when someone orders with their phone and no code', function () {
    ['shop' => $shop, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx, onHand: '10');
    ['area' => $area] = servedArea($shop);
    buyerToken('256772123456');
    $buyer = Buyer::query()->where('phone', '256772123456')->sole();
    $buyer->forceFill(['name' => 'Aisha Nansubuga', 'email' => 'aisha@example.com'])->save();

    $this->postJson('/api/v1/public/orders', ['checkout_id' => (string) Str::ulid(), 'name' => 'Someone Else', 'email' => 'other@example.com', 'phone' => '0772123456',
        'lines' => [['variant_id' => $variant->id, 'quantity' => 1]], 'delivery_area_id' => $area->id, 'street' => 'Another street'])->assertCreated();

    // The order keeps what was typed; the buyer's own details and saved places stay theirs.
    expect(Order::query()->sole()->buyer_name)->toBe('Someone Else')
        ->and($buyer->refresh()->name)->toBe('Aisha Nansubuga')
        ->and($buyer->email)->toBe('aisha@example.com')
        ->and($buyer->addresses()->count())->toBe(0);
});
