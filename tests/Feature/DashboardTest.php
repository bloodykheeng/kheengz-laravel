<?php

use App\Models\Shop;
use App\Models\ShopOrder;
use App\Models\User;
use App\Support\BusinessDate;
use Illuminate\Support\Str;

/**
 * The dashboard's home (docs/dashboard.md): figures for a period, against the days just before, each counting exactly
 * the rows its card's arrow opens in the orders list; Kheengz sees every shop, a vendor's people their own.
 *
 * @return array{shop: Shop, owner: User, delivered: ShopOrder, cancelled: ShopOrder}
 */
function twoOrdersOneDeliveredOneCancelled(): array
{
    ['shop' => $shop, 'owner' => $owner, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx, onHand: '10');
    ['area' => $area] = servedArea($shop);

    foreach ([1, 2] as $_) {
        test()->withHeader('X-Buyer-Token', buyerToken())->postJson('/api/v1/public/orders', [
            'checkout_id' => (string) Str::ulid(), 'name' => 'Aisha', 'lines' => [['variant_id' => $variant->id, 'quantity' => 3]],
            'delivery_area_id' => $area->id, 'street' => 'Ntinda Road', 'shops' => [$shop->id => ['payment_method' => 'Pay on delivery']],
        ])->assertCreated();
    }
    test()->flushHeaders();
    [$delivered, $cancelled] = ShopOrder::query()->orderBy('id')->get()->all();

    test()->actingAs($owner, 'sanctum');
    test()->postJson("/api/v1/shop-orders/{$delivered->id}/status", ['status' => 'Confirmed'])->assertOk();
    test()->postJson("/api/v1/shop-orders/{$delivered->id}/status", ['status' => 'Out for delivery', 'rider_name' => 'Musa', 'rider_phone' => '0772555666'])->assertOk();
    test()->postJson("/api/v1/shop-orders/{$delivered->id}/status", ['status' => 'Delivered'])->assertOk();
    test()->postJson("/api/v1/shop-orders/{$cancelled->id}/status", ['status' => 'Cancelled', 'reason' => 'Out of red'])->assertOk();

    return ['shop' => $shop, 'owner' => $owner, 'delivered' => $delivered->refresh(), 'cancelled' => $cancelled->refresh()];
}

it('counts the period\'s orders, against the days before, the way each card\'s list counts them', function () {
    ['shop' => $shop, 'delivered' => $delivered] = twoOrdersOneDeliveredOneCancelled();
    $today = BusinessDate::calendarToday()->toDateString();
    actingAsAdmin();

    $response = $this->getJson("/api/v1/dashboard/overview?from={$today}&to={$today}")->assertOk();
    $response->assertJsonPath('data.period.days', 1)
        ->assertJsonPath('data.figures.orders', ['value' => 2, 'previous' => 0])
        ->assertJsonPath('data.figures.ordered_value.value', 2 * $delivered->total)
        ->assertJsonPath('data.figures.average_order.value', $delivered->total)
        ->assertJsonPath('data.figures.handed_over', ['value' => 1, 'previous' => 0])
        ->assertJsonPath('data.figures.handed_over_value.value', $delivered->total)
        ->assertJsonPath('data.figures.stopped.value', 1)
        // 3% of the delivered order's items, owed on pay on delivery (D23, D41).
        ->assertJsonPath('data.figures.commission.value', (int) round($delivered->items_total * 0.03))
        ->assertJsonPath('data.trend.0.orders', 2)
        ->assertJsonPath('data.top_products.0.name', 'Round Basin')
        ->assertJsonPath('data.top_shops.0.id', $shop->id);
    expect(collect($response->json('data.statuses'))->pluck('orders', 'status')->all())->toBe(['Cancelled' => 1, 'Delivered' => 1])
        ->and(collect($response->json('data.attention'))->pluck('key')->all())->not->toContain('waiting');

    // Each card's arrow: the orders list with the same window counts the same rows.
    foreach (['placed' => 2, 'handed_over' => 1, 'stopped' => 1] as $move => $count) {
        $this->getJson("/api/v1/shop-orders?filter[moved]={$move}&filter[from]={$today}&filter[to]={$today}")->assertJsonPath('meta.total', $count);
    }
    $this->getJson('/api/v1/shop-orders?filter[moved]=placed')->assertJsonValidationErrors(['filter.from', 'filter.to']);
    $this->getJson("/api/v1/shop-orders?filter[moved]=sold&filter[from]={$today}&filter[to]={$today}")->assertJsonValidationErrors('filter.moved');

    // Yesterday had nothing; the period's length is checked.
    $yesterday = BusinessDate::calendarToday()->subDay()->toDateString();
    $this->getJson("/api/v1/dashboard/overview?from={$yesterday}&to={$yesterday}")->assertJsonPath('data.figures.orders.value', 0);
    $this->getJson("/api/v1/dashboard/overview?from={$today}&to={$yesterday}")->assertJsonValidationErrors(['to' => 'The last day is before the first.']);
});

it('shows a vendor only the shops they run, and nobody else anything', function () {
    ['shop' => $shop, 'owner' => $owner] = twoOrdersOneDeliveredOneCancelled();
    $other = Shop::factory()->active()->create();

    $this->actingAs($owner, 'sanctum');
    $this->getJson('/api/v1/dashboard/overview')->assertOk()->assertJsonPath('data.figures.orders.value', 2)->assertJsonPath('data.top_shops', null);
    $this->getJson("/api/v1/dashboard/overview?shop_id={$shop->id}")->assertOk();
    $this->getJson("/api/v1/dashboard/overview?shop_id={$other->id}")->assertJsonValidationErrors(['shop_id' => 'That shop is not one you run.']);

    $this->actingAs(User::factory()->create(['status' => 'Active']), 'sanctum');
    $this->getJson('/api/v1/dashboard/overview')->assertForbidden();
});

it('lists what needs someone now, with the list that holds it', function () {
    openShop();
    $waiting = ShopOrder::query()->count();
    actingAsAdmin();

    $attention = collect($this->getJson('/api/v1/dashboard/overview')->assertOk()->json('data.attention'));
    expect($waiting)->toBe(0)
        ->and($attention->pluck('href', 'key')->all())->not->toHaveKey('waiting');
});
