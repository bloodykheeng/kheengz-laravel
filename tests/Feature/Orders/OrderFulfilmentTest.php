<?php

use App\Enums\ShopOrderStatus;
use App\Jobs\SendSmsJob;
use App\Models\ProductVariant;
use App\Models\Rider;
use App\Models\Shop;
use App\Models\ShopOrder;
use App\Models\StockLevel;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\OrderCancelled;
use App\Notifications\OrderNeedsConfirming;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    Queue::fake([SendSmsJob::class]);
});

/**
 * An open shop with 10 basins, and a buyer's order of `$quantity` of them to Ntinda.
 *
 * @return array{shop: Shop, owner: User, part: ShopOrder, variant: ProductVariant}
 */
function placedOrder(string $quantity = '3', string $fulfilment = 'Delivery'): array
{
    ['shop' => $shop, 'owner' => $owner, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx, onHand: '10');
    ['area' => $area] = servedArea($shop);

    test()->withHeader('X-Buyer-Token', buyerToken())->postJson('/api/v1/public/orders', [
        'checkout_id' => (string) Str::ulid(),
        'name' => 'Aisha',
        'lines' => [['variant_id' => $variant->id, 'quantity' => $quantity]],
        'delivery_area_id' => $area->id,
        'street' => 'Ntinda Road',
        'shops' => [$shop->id => ['fulfilment' => $fulfilment]],
    ])->assertCreated();
    test()->flushHeaders();
    test()->actingAs($owner, 'sanctum');

    return ['shop' => $shop, 'owner' => $owner, 'part' => ShopOrder::query()->sole(), 'variant' => $variant];
}

function stockOf(string $variantId): array
{
    $level = StockLevel::query()->where('product_variant_id', $variantId)->sole();

    return [$level->on_hand, $level->reserved];
}

it('takes a delivery from placed to delivered, selling the stock at the end', function () {
    ['part' => $part, 'variant' => $variant, 'shop' => $shop] = placedOrder();

    $this->getJson('/api/v1/shop-orders')->assertJsonPath('data.0.id', $part->id)->assertJsonPath('waiting', 1)->assertJsonPath('statuses.Placed', 1);
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Confirmed'])->assertOk()->assertJsonPath('data.status', 'Confirmed');
    // Each status counted for the phone's tabs, filtered or not.
    $this->getJson('/api/v1/shop-orders?filter[status]=Placed')->assertJsonCount(0, 'data')->assertJsonPath('statuses.Confirmed', 1)->assertJsonMissingPath('statuses.Placed');
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => str_contains($job->message, 'confirmed your order') && str_contains($job->message, 'Usual delivery time: Same day.'));

    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Out for delivery'])->assertJsonValidationErrors('rider_id');
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Out for delivery', 'rider_name' => 'Musa', 'rider_phone' => '0700 111222'])
        ->assertOk()->assertJsonPath('data.rider.name', 'Musa');
    expect(Rider::query()->where('vendor_id', $shop->vendor_id)->value('phone'))->toBe('256700111222');
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => str_contains($job->message, 'on its way with Musa, 0700111222') && str_contains($job->message, 'Pay UGX 20,000 on delivery'));
    expect(stockOf($variant->id))->toBe(['10.000', '3.000']);

    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Delivered'])->assertOk();
    expect(stockOf($variant->id))->toBe(['7.000', '0.000'])
        ->and($part->refresh()->changes->pluck('to_status')->map->value->all())->toBe(['Placed', 'Confirmed', 'Out for delivery', 'Delivered']);

    // Nothing moves on from delivered.
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Cancelled', 'reason' => 'x'])->assertJsonValidationErrors('status');
});

it('tells the buyer a delivery is coming even when the shop gave no usual time', function () {
    ['part' => $part] = placedOrder();
    $part->forceFill(['usual_time' => null])->save();

    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Confirmed'])->assertOk();
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => str_contains($job->message, 'confirmed your order') && str_ends_with($job->message, 'We will tell you when it is on its way.'));
});

it('releases the stock when a shop cancels, and makes it say why', function () {
    ['part' => $part, 'variant' => $variant] = placedOrder();

    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Cancelled'])->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Cancelled', 'reason' => 'Out of red ones'])->assertOk();

    expect(stockOf($variant->id))->toBe(['10.000', '0.000']);
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => str_contains($job->message, 'Reason: Out of red ones'));
});

it('lets a collection go ready, then collected', function () {
    ['part' => $part, 'variant' => $variant] = placedOrder('2', 'Collect');

    foreach (['Confirmed', 'Ready for collection', 'Collected'] as $step) {
        $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => $step])->assertOk();
    }
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => str_contains($job->message, 'ready to collect at Home Nest, Main shop, Plot 12'));
    expect(stockOf($variant->id))->toBe(['8.000', '0.000']);
});

it('lets the buyer cancel only until the shop confirms', function () {
    ['part' => $part, 'owner' => $owner, 'variant' => $variant] = placedOrder();
    $number = $part->order->number;

    $this->withHeader('X-Buyer-Token', buyerToken('256701111111'))->postJson("/api/v1/public/orders/{$number}/parts/1/cancel")->assertNotFound();
    $this->withHeader('X-Buyer-Token', buyerToken())->postJson("/api/v1/public/orders/{$number}/parts/1/cancel", ['reason' => 'Ordered twice'])
        ->assertOk()->assertJsonPath('data.status', 'Cancelled');

    expect(stockOf($variant->id))->toBe(['10.000', '0.000']);
    Notification::assertSentTo($owner, OrderCancelled::class);
});

it('refuses a buyer cancel once confirmed', function () {
    ['part' => $part] = placedOrder();
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Confirmed'])->assertOk();

    $this->withHeader('X-Buyer-Token', buyerToken())->postJson("/api/v1/public/orders/{$part->order->number}/parts/1/cancel")
        ->assertJsonValidationErrors('status');
});

it('keeps other vendors out, and lets Kheengz only see and cancel', function () {
    ['part' => $part] = placedOrder();

    $stranger = User::factory()->create();
    $stranger->assignRole('Vendor');
    Vendor::factory()->approved()->ownedBy($stranger)->create();
    $this->actingAs($stranger, 'sanctum');
    $this->getJson('/api/v1/shop-orders')->assertJsonPath('meta.total', 0);
    $this->getJson("/api/v1/shop-orders/{$part->id}")->assertForbidden();

    actingAsRole('Staff');
    $this->getJson("/api/v1/shop-orders/{$part->id}")->assertOk();
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Cancelled', 'reason' => 'x'])->assertForbidden();

    actingAsAdmin();
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Confirmed'])->assertForbidden();
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Cancelled', 'reason' => 'Shop unreachable'])->assertOk()
        ->assertJsonPath('data.changes.1.actor', 'Kheengz')
        ->assertJsonPath('data.shop.phone', $part->shop->phone);
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => str_contains($job->message, 'we cancelled your order') && str_ends_with($job->message, 'Reason: Shop unreachable'));
});

it('reminds a shop at two hours and cancels at twenty four', function () {
    ['part' => $part, 'owner' => $owner, 'variant' => $variant] = placedOrder();

    $this->travel(1)->hours();
    $this->artisan('orders:follow-up')->expectsOutput('Reminded 0, cancelled 0 not confirmed and 0 not paid.');

    $this->travel(2)->hours();
    $this->artisan('orders:follow-up')->expectsOutput('Reminded 1, cancelled 0 not confirmed and 0 not paid.');
    $this->artisan('orders:follow-up')->expectsOutput('Reminded 0, cancelled 0 not confirmed and 0 not paid.');
    Notification::assertSentTo($owner, OrderNeedsConfirming::class);

    $this->travel(ShopOrder::CANCEL_AFTER_HOURS)->hours();
    $this->artisan('orders:follow-up')->expectsOutput('Reminded 0, cancelled 1 not confirmed and 0 not paid.');

    expect($part->refresh()->status)->toBe(ShopOrderStatus::Cancelled)
        ->and($part->changes->last()->actor->value)->toBe('Automatic')
        ->and(stockOf($variant->id))->toBe(['10.000', '0.000']);
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => str_contains($job->message, 'did not confirm your order'));
});
