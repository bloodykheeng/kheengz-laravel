<?php

use App\Jobs\SendSmsJob;
use App\Models\Buyer;
use App\Models\DeliveryArea;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\PayoutDestination;
use App\Models\Rider;
use App\Models\Shop;
use App\Models\ShopLedgerEntry;
use App\Models\ShopOrder;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    Queue::fake([SendSmsJob::class]);
});

it('removes a throwaway shop with its orders, riders and delivery terms, and only buyers left with nothing', function () {
    ['shop' => $shop, 'owner' => $owner, 'location' => $location, 'fx' => $fx] = openShop();
    $owner->forceFill(['email' => 'e2e-seller-1@example.com'])->save();
    $variant = stockedProduct($shop, $location, $fx);
    ['area' => $area] = servedArea($shop);

    $place = fn (string $phone) => test()->withHeader('X-Buyer-Token', buyerToken($phone))->postJson('/api/v1/public/orders', [
        'checkout_id' => (string) Str::ulid(),
        'name' => 'Aisha',
        'lines' => [['variant_id' => $variant->id, 'quantity' => '1']],
        'delivery_area_id' => $area->id,
        'street' => 'Ntinda Road',
        'shops' => [$shop->id => ['fulfilment' => 'Delivery']],
    ])->assertCreated();
    $place('256772000001');

    // An order paid online and paid out: its payment, payout and ledger lines go with the shop.
    $shop->update(['payout_destination_id' => PayoutDestination::factory()->create(['vendor_id' => $shop->vendor_id])->id]);
    test()->withHeader('X-Buyer-Token', buyerToken('256772000003'))->postJson('/api/v1/public/orders', [
        'checkout_id' => (string) Str::ulid(), 'name' => 'Carol', 'lines' => [['variant_id' => $variant->id, 'quantity' => '1']],
        'delivery_area_id' => $area->id, 'street' => 'Ntinda Road', 'shops' => [$shop->id => ['payment_method' => 'Mobile Money']], 'gateway' => 'MarzPay',
    ])->assertCreated();
    $paid = Order::query()->where('buyer_phone', '256772000003')->sole();
    test()->postJson("/api/v1/public/orders/{$paid->number}/payments/".Payment::query()->sole()->id.'/sandbox', ['outcome' => 'approve'])->assertOk();
    expect(Payout::query()->count())->toBe(1);

    // A buyer who also ordered from a real shop keeps that order and their account.
    $real = Shop::factory()->for(Vendor::factory()->approved()->ownedBy(User::factory()->create()))->active()->create(['slug' => 'real-shop']);
    $realLocation = $real->locations()->create(['name' => 'Main', 'address' => 'Plot 1', 'area' => 'Kikuubo', 'is_default' => true]);
    $realVariant = stockedProduct($real, $realLocation, $fx, name: 'Bucket');
    $real->deliveryAreas()->create(['delivery_area_id' => $area->id, 'fee' => 3000, 'usual_time' => 'Same day', 'allows_pay_on_delivery' => true]);
    $place('256772000002');
    test()->withHeader('X-Buyer-Token', buyerToken('256772000002'))->postJson('/api/v1/public/orders', [
        'checkout_id' => (string) Str::ulid(),
        'name' => 'Brian',
        'lines' => [['variant_id' => $realVariant->id, 'quantity' => '1']],
        'delivery_area_id' => $area->id,
        'street' => 'Ntinda Road',
        'shops' => [$real->id => ['fulfilment' => 'Delivery']],
    ])->assertCreated();
    test()->flushHeaders();

    $this->actingAs($owner, 'sanctum')->postJson('/api/v1/shop-orders/'.ShopOrder::query()->where('shop_id', $shop->id)->value('id').'/status', [
        'status' => 'Confirmed',
    ])->assertOk();
    Rider::query()->create(['vendor_id' => $shop->vendor_id, 'name' => 'Musa', 'phone' => '256700111222']);

    $this->artisan('e2e:cleanup')->assertSuccessful();

    expect(Shop::query()->whereKey($shop->id)->exists())->toBeFalse()
        ->and(ShopOrder::query()->where('shop_id', $real->id)->count())->toBe(1)
        ->and(Order::query()->count())->toBe(1)
        ->and(Rider::query()->count())->toBe(0)
        ->and(Buyer::query()->pluck('phone')->all())->toBe(['256772000002'])
        ->and(DeliveryArea::query()->whereKey($area->id)->exists())->toBeTrue()
        ->and(Payment::query()->count())->toBe(0)
        ->and(Payout::query()->count())->toBe(0)
        ->and(ShopLedgerEntry::query()->count())->toBe(0);
});
