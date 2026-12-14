<?php

use App\Enums\LedgerKind;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Enums\ShopOrderStatus;
use App\Jobs\SendSmsJob;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PayoutDestination;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopLedgerEntry;
use App\Models\ShopOrder;
use App\Models\User;
use App\Notifications\MoneyNotice;
use App\Notifications\OrderPlaced;
use App\Payments\Data\CallbackResult;
use App\Services\PaymentService;
use App\Services\ShopLedger;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Notification::fake();
    Queue::fake([SendSmsJob::class]);
});

/**
 * An open shop paid to a Verified MTN number, and a buyer's order of two basins (10,000) delivered to Ntinda (5,000),
 * paid by Mobile Money through MarzPay: 15,000 awaiting payment, a sandbox prompt out.
 *
 * @return array{shop: Shop, owner: User, order: Order, part: ShopOrder, payment: Payment, variant: ProductVariant}
 */
function orderPaidOnline(array $body = [], bool $destination = true): array
{
    ['shop' => $shop, 'owner' => $owner, 'location' => $location, 'fx' => $fx] = openShop();
    if ($destination) {
        $shop->update(['payout_destination_id' => PayoutDestination::factory()->create(['vendor_id' => $shop->vendor_id, 'account_number' => '256772000111'])->id]);
    }
    $variant = stockedProduct($shop, $location, $fx, onHand: '10');
    ['area' => $area] = servedArea($shop);

    test()->withHeader('X-Buyer-Token', buyerToken())->postJson('/api/v1/public/orders', [
        'checkout_id' => (string) Str::ulid(),
        'name' => 'Aisha',
        'lines' => [['variant_id' => $variant->id, 'quantity' => 2]],
        'delivery_area_id' => $area->id,
        'street' => 'Ntinda Road',
        'shops' => [$shop->id => ['fulfilment' => 'Delivery', 'payment_method' => 'Mobile Money']],
        'gateway' => 'MarzPay',
        ...$body,
    ])->assertCreated()->assertJsonPath('payment_error', null);

    $order = Order::query()->sole();

    return ['shop' => $shop, 'owner' => $owner, 'order' => $order, 'part' => ShopOrder::query()->sole(), 'payment' => Payment::query()->latest('id')->firstOrFail(), 'variant' => $variant];
}

function sandboxAnswer(Order $order, Payment $payment, string $outcome): TestResponse
{
    return test()->withHeader('X-Buyer-Token', buyerToken())->postJson("/api/v1/public/orders/{$order->number}/payments/{$payment->id}/sandbox", ['outcome' => $outcome]);
}

/** @return array<string, int> */
function ledgerOf(Shop $shop): array
{
    return ShopLedgerEntry::query()->where('shop_id', $shop->id)->orderBy('id')->get()
        ->groupBy(fn (ShopLedgerEntry $e) => $e->kind->value)->map(fn ($rows) => (int) $rows->sum('amount'))->all();
}

it('holds a part paid online back from the shop until the money lands', function () {
    ['shop' => $shop, 'owner' => $owner, 'order' => $order, 'part' => $part, 'payment' => $payment] = orderPaidOnline();

    expect($part->status)->toBe(ShopOrderStatus::AwaitingPayment)
        ->and($part->placed_at)->toBeNull()
        ->and($payment->status)->toBe(PaymentStatus::Pending)
        ->and($payment->is_sandbox)->toBeTrue()
        ->and($payment->amount)->toBe(15000)
        ->and($payment->phone)->toBe('256772123456');
    Notification::assertNothingSent();
    Queue::assertNotPushed(SendSmsJob::class);

    $this->actingAs($owner, 'sanctum');
    $this->getJson('/api/v1/shop-orders')->assertJsonPath('meta.total', 0);
    $this->getJson("/api/v1/shop-orders/{$part->id}")->assertForbidden();
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Confirmed'])->assertForbidden();

    $this->withHeader('X-Buyer-Token', buyerToken())->getJson("/api/v1/public/orders/{$order->number}")
        ->assertJsonPath('data.status', 'Awaiting payment')
        ->assertJsonPath('data.to_pay_online', 15000)
        ->assertJsonPath('data.pay_gateways', ['MarzPay', 'OlyCash'])
        ->assertJsonPath('data.payment.status', 'Pending')
        ->assertJsonPath('data.payment.is_sandbox', true)
        ->assertJsonPath('data.parts.0.can_cancel', true);
});

it('places the part, posts the money and pays the shop out when the payment lands', function () {
    ['shop' => $shop, 'owner' => $owner, 'order' => $order, 'part' => $part, 'payment' => $payment] = orderPaidOnline();

    sandboxAnswer($order, $payment, 'approve')->assertOk()
        ->assertJsonPath('data.status', 'In progress')
        ->assertJsonPath('data.payment.status', 'Successful')
        ->assertJsonPath('data.parts.0.status', 'Placed')
        ->assertJsonPath('data.parts.0.can_cancel', false);

    $part->refresh();
    expect($part->paid_at)->not->toBeNull()->and($part->placed_at)->not->toBeNull()
        ->and($payment->refresh()->gateway_fee)->toBe(450);

    // 15,000 sale; 3% MarzPay fee 450; 3% commission on the 10,000 of items 300; then the 14,250 balance out to
    // Mobile Money, less the 1,000 fee of the first band.
    expect(ledgerOf($shop))->toBe([
        'Sale' => 15000, 'Gateway fee' => -450, 'Commission' => -300,
        'Payout fee' => -1000, 'Payout' => -13250,
    ])->and(app(ShopLedger::class)->balance($shop->id))->toBe(0);
    $payout = $shop->payouts()->sole();
    expect($payout->status)->toBe(PayoutStatus::Paid)->and($payout->amount)->toBe(13250)->and($payout->account_number)->toBe('256772000111');

    Notification::assertSentTo($owner, OrderPlaced::class);
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => $job->phone === '256772123456' && str_contains($job->message, 'we got your payment of UGX 15,000'));
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => str_contains($job->message, 'Paid online. Confirm it within 24 hours'));
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => str_contains($job->message, 'UGX 13,250 sent to MTN Mobile Money'));

    $this->actingAs($owner, 'sanctum');
    $this->getJson("/api/v1/shop-orders/{$part->id}")->assertOk()->assertJsonPath('data.status', 'Placed')->assertJsonPath('data.payment.gateway', 'MarzPay');
});

it('applies a payment once, however many times it is reported', function () {
    ['order' => $order, 'payment' => $payment, 'shop' => $shop] = orderPaidOnline(destination: false);

    sandboxAnswer($order, $payment, 'approve')->assertOk();
    sandboxAnswer($order, $payment, 'approve')->assertOk();
    app(PaymentService::class)->apply($payment, new CallbackResult(CallbackResult::SUCCESSFUL));

    expect(ShopLedgerEntry::query()->where('kind', LedgerKind::Sale)->count())->toBe(1)
        ->and(app(ShopLedger::class)->balance($shop->id))->toBe(14250)
        ->and($payment->refresh()->is_duplicate)->toBeFalse();
});

it('lets the buyer pay again after a decline, and flags a late approval of the old prompt for a refund', function () {
    ['order' => $order, 'payment' => $first, 'part' => $part] = orderPaidOnline(destination: false);

    sandboxAnswer($order, $first, 'decline')->assertOk()->assertJsonPath('data.payment.status', 'Failed');
    expect($part->refresh()->status)->toBe(ShopOrderStatus::AwaitingPayment);

    $this->withHeader('X-Buyer-Token', buyerToken())->postJson("/api/v1/public/orders/{$order->number}/pay", ['gateway' => 'OlyCash', 'pay_phone' => '0701 234567'])
        ->assertOk()->assertJsonPath('data.payment.status', 'Pending')->assertJsonPath('data.payment.gateway', 'OlyCash')->assertJsonPath('data.payment.phone', '0701234567');
    $second = Payment::query()->latest('id')->firstOrFail();

    // A third prompt replaces the second; the second is then approved late and still places the order.
    $this->withHeader('X-Buyer-Token', buyerToken())->postJson("/api/v1/public/orders/{$order->number}/pay", ['gateway' => 'MarzPay'])->assertOk();
    $third = Payment::query()->latest('id')->firstOrFail();
    expect($second->refresh()->failure_reason)->toBe(PaymentService::REPLACED);

    $admin = User::factory()->create(['status' => 'Active', 'phone' => '256700999888']);
    $admin->assignRole('Admin');

    sandboxAnswer($order, $second, 'approve')->assertOk()->assertJsonPath('data.parts.0.status', 'Placed');
    sandboxAnswer($order, $third, 'approve')->assertOk();

    expect($third->refresh()->status)->toBe(PaymentStatus::Successful)->and($third->is_duplicate)->toBeTrue()
        ->and(ShopLedgerEntry::query()->where('kind', LedgerKind::Sale)->count())->toBe(1);
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => $job->phone === '256700999888' && str_contains($job->message, 'with nothing left to pay'));
    Notification::assertSentTo($admin, MoneyNotice::class);

    $this->withHeader('X-Buyer-Token', buyerToken())->postJson("/api/v1/public/orders/{$order->number}/pay", ['gateway' => 'MarzPay'])
        ->assertJsonValidationErrors(['payment' => 'Nothing on this order is waiting to be paid.']);

    // Kheengz finds the money that landed twice by the payer's number, typed the local way, and records its refund.
    actingAsRole('Admin');
    $this->getJson('/api/v1/payments?filter[search]=0701 234567&filter[refund_due]=1')->assertJsonPath('meta.total', 0);
    $this->getJson('/api/v1/payments?filter[refund_due]=1')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $third->id);
    $this->getJson('/api/v1/payments?filter[search]=0701 234567')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $second->id);
    // What was typed is text, never a pattern: "%" used to match every payment.
    $this->getJson('/api/v1/payments?filter[search]=%25')->assertJsonPath('meta.total', 0);
    $this->postJson("/api/v1/payments/{$third->id}/refund", ['refund_reference' => 'MP-REF-1'])->assertOk()->assertJsonPath('data.refund_due', false);
    $this->postJson("/api/v1/payments/{$third->id}/refund", ['refund_reference' => 'MP-REF-2'])->assertJsonValidationErrors(['refund_reference' => 'This payment was already refunded.']);
});

it('cancels parts still unpaid after an hour and releases their stock, telling only the buyer', function () {
    ['order' => $order, 'payment' => $payment, 'part' => $part, 'variant' => $variant, 'owner' => $owner] = orderPaidOnline();

    $this->travel(50)->minutes();
    $this->artisan('orders:follow-up')->expectsOutput('Reminded 0, cancelled 0 not confirmed and 0 not paid.');

    // The prompt still counts as out until the expiry sweep fails it.
    $this->travel(15)->minutes();
    $this->artisan('orders:follow-up')->expectsOutput('Reminded 0, cancelled 0 not confirmed and 0 not paid.');
    $this->artisan('payments:expire-stale')->expectsOutput('Expired 1 unanswered payment(s); 0 settled by asking the gateway.');
    $this->artisan('orders:follow-up')->expectsOutput('Reminded 0, cancelled 0 not confirmed and 1 not paid.');

    expect($part->refresh()->status)->toBe(ShopOrderStatus::Cancelled)
        ->and($variant->stockLevels()->sole()->reserved)->toBe('0.000');
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => str_contains($job->message, 'was not paid within the hour'));
    Notification::assertNothingSentTo($owner);

    // Approved on the phone after all: the money is kept apart for a refund, the order stays cancelled.
    sandboxAnswer($order, $payment, 'approve')->assertOk();
    expect($payment->refresh()->is_duplicate)->toBeTrue()->and(ShopLedgerEntry::query()->count())->toBe(0);
});

it('refuses mixing card and Mobile Money in one order, and card where the shop does not take it', function () {
    ['shop' => $shop, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx, onHand: '10');
    ['area' => $area] = servedArea($shop);
    $line = [['variant_id' => $variant->id, 'quantity' => 1]];

    $quote = $this->postJson('/api/v1/public/checkout/quote', ['lines' => $line, 'delivery_area_id' => $area->id, 'shops' => [$shop->id => ['payment_method' => 'Card']]])->json('data');
    expect($quote['can_place'])->toBeFalse()
        ->and($quote['shops'][0]['problems'][0])->toBe('Home Nest does not take cards.')
        ->and($quote['pay_online']['gateways'])->toBe(['MarzPay', 'OlyCash'])
        ->and($quote['pay_online']['total'])->toBe(10000);

    $this->withHeader('X-Buyer-Token', buyerToken())->postJson('/api/v1/public/orders', [
        'checkout_id' => (string) Str::ulid(), 'name' => 'Aisha', 'lines' => $line, 'delivery_area_id' => $area->id, 'street' => 'Ntinda Road',
        'shops' => [$shop->id => ['payment_method' => 'Mobile Money']],
    ])->assertJsonValidationErrors(['gateway' => 'Choose MarzPay or OlyCash to pay by Mobile Money.']);
    expect(Order::query()->count())->toBe(0);
});

it('stops the buyer cancelling a paid part, and owes them the whole part when the shop cancels it', function () {
    ['shop' => $shop, 'owner' => $owner, 'order' => $order, 'part' => $part, 'payment' => $payment] = orderPaidOnline();
    sandboxAnswer($order, $payment, 'approve')->assertOk();

    $this->withHeader('X-Buyer-Token', buyerToken())->postJson("/api/v1/public/orders/{$order->number}/parts/1/cancel")
        ->assertJsonValidationErrors(['status' => 'It is paid, so it can no longer be cancelled here. Call the shop.']);
    $this->flushHeaders();

    $this->actingAs($owner, 'sanctum');
    $this->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Cancelled', 'reason' => 'Out of red'])->assertOk()
        ->assertJsonPath('data.refund_due', 15000);
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => str_contains($job->message, 'Kheengz will send UGX 15,000 back to you'));

    // The shop was paid out, so the refund puts it 15,000 in debt; the commission comes back, the fees stay with it.
    expect(app(ShopLedger::class)->balance($shop->id))->toBe(-15000 + 300)
        ->and(ledgerOf($shop)['Commission returned'])->toBe(300)
        ->and($shop->refresh()->owing_since)->not->toBeNull();

    actingAsAdmin();
    $this->getJson('/api/v1/refunds?filter[pending]=1')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.refund_due', 15000);
    // Found by the order's number (any case), the buyer's phone typed the local way, or the shop; "%" is text.
    $this->getJson('/api/v1/refunds?filter[search]='.strtolower($order->number))->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/refunds?filter[search]='.urlencode('0772 123456'))->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/refunds?filter[search]='.urlencode($shop->name))->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/refunds?filter[search]=%25')->assertJsonPath('meta.total', 0);
    $this->getJson('/api/v1/refunds?filter[search]=nobody-at-all')->assertJsonPath('meta.total', 0);
    $this->postJson("/api/v1/shop-orders/{$part->id}/refund", ['refund_reference' => 'MTN-RF-1'])->assertOk()->assertJsonPath('data.refund_reference', 'MTN-RF-1');
    $this->postJson("/api/v1/shop-orders/{$part->id}/refund", ['refund_reference' => 'MTN-RF-1'])->assertJsonValidationErrors(['refund_reference' => 'This refund was already recorded.']);
    $this->getJson('/api/v1/refunds?filter[pending]=1')->assertJsonPath('meta.total', 0);
});
