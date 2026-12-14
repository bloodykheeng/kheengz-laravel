<?php

use App\Enums\LedgerKind;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Jobs\SendSmsJob;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\PayoutDestination;
use App\Models\Shop;
use App\Models\ShopOrder;
use App\Models\User;
use App\Notifications\MoneyNotice;
use App\Services\Payouts;
use App\Services\ShopLedger;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    Queue::fake([SendSmsJob::class]);
});

/**
 * A shop's order of three basins (15,000 of items) paid on delivery, delivered: 450 commission owed.
 *
 * @return array{shop: Shop, owner: User, part: ShopOrder}
 */
function deliveredOnDelivery(array $shop = []): array
{
    ['shop' => $model, 'owner' => $owner, 'location' => $location, 'fx' => $fx] = openShop($shop);
    $variant = stockedProduct($model, $location, $fx, onHand: '10');
    ['area' => $area] = servedArea($model);

    test()->withHeader('X-Buyer-Token', buyerToken())->postJson('/api/v1/public/orders', [
        'checkout_id' => (string) Str::ulid(), 'name' => 'Aisha', 'lines' => [['variant_id' => $variant->id, 'quantity' => 3]],
        'delivery_area_id' => $area->id, 'street' => 'Ntinda Road', 'shops' => [$model->id => ['payment_method' => 'Pay on delivery']],
    ])->assertCreated();
    test()->flushHeaders();
    $part = ShopOrder::query()->sole();

    test()->actingAs($owner, 'sanctum');
    test()->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Confirmed'])->assertOk();
    test()->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Out for delivery', 'rider_name' => 'Musa', 'rider_phone' => '0772555666'])->assertOk();
    test()->postJson("/api/v1/shop-orders/{$part->id}/status", ['status' => 'Delivered'])->assertOk();

    return ['shop' => $model->refresh(), 'owner' => $owner, 'part' => $part->refresh()];
}

it('owes the commission on a delivery paid on delivery, and gives it back if it comes back', function () {
    ['shop' => $shop, 'owner' => $owner] = deliveredOnDelivery();

    expect(app(ShopLedger::class)->balance($shop->id))->toBe(-450)
        ->and($shop->owing_since)->not->toBeNull()
        ->and($shop->debt_hidden_at)->toBeNull();

    $this->getJson("/api/v1/shops/{$shop->id}/money")->assertOk()
        ->assertJsonPath('data.owed', 450)
        // Below MarzPay's smallest prompt: asked for 500, the 50 over left as credit.
        ->assertJsonPath('data.debt_to_pay', 500)
        ->assertJsonPath('data.can', ['own' => true, 'manage' => false])
        ->assertJsonPath('data.limits.amount', 50000)
        ->assertJsonPath('data.terms.commission_bps', 300);
    $this->getJson("/api/v1/shops/{$shop->id}/ledger")->assertJsonPath('data.0.kind', 'Commission owed')->assertJsonPath('data.0.amount', -450);
    // A line by its order's number; "%" is text.
    $number = $shop->ledgerEntries()->with('shopOrder.order')->firstOrFail()->shopOrder?->order->number;
    $this->getJson("/api/v1/shops/{$shop->id}/ledger?filter[search]=".strtolower((string) $number))->assertJsonPath('meta.total', 1);
    $this->getJson("/api/v1/shops/{$shop->id}/ledger?filter[search]=%25")->assertJsonPath('meta.total', 0);
});

it('warns a shop near its amount limit, hides it past the limit, and shows it again once it pays', function () {
    ['shop' => $shop, 'owner' => $owner] = deliveredOnDelivery(['debt_limit_amount' => 500]);

    // 450 of 500 is past 80%: warned once.
    expect($shop->debt_warned_at)->not->toBeNull()->and($shop->debt_hidden_at)->toBeNull();
    Notification::assertSentTo($owner, MoneyNotice::class, fn (MoneyNotice $n) => $n->toArray($owner)['title'] === 'Home Nest owes UGX 450');

    $shop->update(['debt_limit_amount' => 400]);
    $this->artisan('shops:check-debts')->expectsOutput('Checked 1 shop(s).');
    expect($shop->refresh()->debt_hidden_at)->not->toBeNull()->and($shop->isSelling())->toBeFalse();
    $this->getJson('/api/v1/public/shops/homenest')->assertNotFound();
    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => str_contains($job->message, 'is hidden from buyers until it pays the UGX 450'));

    // The vendor pays by Mobile Money; Kheengz carries the gateway fee. 450 is under the 500 a prompt can be, so the
    // prompt is for 500 and the 50 over stays on the shop's balance.
    $this->postJson("/api/v1/shops/{$shop->id}/pay-debt", ['gateway' => 'MarzPay', 'phone' => '0772 999 000'])->assertCreated()
        ->assertJsonPath('data.amount', 500)->assertJsonPath('data.purpose', 'Debt')->assertJsonPath('data.status', 'Pending');
    $payment = Payment::query()->sole();
    $this->postJson("/api/v1/shops/{$shop->id}/payments/{$payment->id}/sandbox", ['outcome' => 'approve'])->assertOk()->assertJsonPath('data.status', 'Successful');

    $shop->refresh();
    expect(app(ShopLedger::class)->balance($shop->id))->toBe(50)
        ->and($shop->debt_hidden_at)->toBeNull()->and($shop->owing_since)->toBeNull()->and($shop->debt_warned_at)->toBeNull()
        ->and((int) $shop->ledgerEntries()->where('kind', LedgerKind::DebtPaid)->sum('amount'))->toBe(500);
    $this->getJson('/api/v1/public/shops/homenest')->assertOk();
    $this->postJson("/api/v1/shops/{$shop->id}/pay-debt", ['gateway' => 'MarzPay', 'phone' => '0772999000'])->assertJsonValidationErrors(['payment' => 'Home Nest owes nothing.']);
});

it('warns three days before the day limit and hides the shop when it passes', function () {
    ['shop' => $shop] = deliveredOnDelivery();
    expect($shop->debt_warned_at)->toBeNull();

    $this->travel(11)->days();
    $this->artisan('shops:check-debts');
    expect($shop->refresh()->debt_warned_at)->not->toBeNull()->and($shop->debt_hidden_at)->toBeNull();

    $this->travel(3)->days();
    $this->artisan('shops:check-debts');
    expect($shop->refresh()->debt_hidden_at)->not->toBeNull();
});

it('takes a sale paid online toward what the shop owes before paying it out', function () {
    ['shop' => $shop] = deliveredOnDelivery();
    $shop->update(['payout_destination_id' => PayoutDestination::factory()->create(['vendor_id' => $shop->vendor_id])->id]);

    // A second order, paid online: 5,000 + 5,000 delivery.
    $variant = $shop->products()->sole()->variants()->sole();
    $this->withHeader('X-Buyer-Token', buyerToken('256772000222'))->postJson('/api/v1/public/orders', [
        'checkout_id' => (string) Str::ulid(), 'name' => 'Brian', 'lines' => [['variant_id' => $variant->id, 'quantity' => 1]],
        'delivery_area_id' => $shop->deliveryAreas()->value('delivery_area_id'), 'street' => 'Kira Road',
        'shops' => [$shop->id => ['payment_method' => 'Mobile Money']], 'gateway' => 'OlyCash',
    ])->assertCreated();
    $order = Order::query()->latest('id')->firstOrFail();
    $payment = Payment::query()->sole();
    $this->withHeader('X-Buyer-Token', buyerToken('256772000222'))->postJson("/api/v1/public/orders/{$order->number}/payments/{$payment->id}/sandbox", ['outcome' => 'approve'])->assertOk();

    // 10,000 - 300 OlyCash fee - 150 commission - 450 owed = 9,100; less the 1,000 payout fee.
    expect($shop->payouts()->sole()->amount)->toBe(8100)
        ->and(app(ShopLedger::class)->balance($shop->id))->toBe(0)
        ->and($shop->refresh()->owing_since)->toBeNull();
});

it('tries a refused payout three times, then posts it back and tells the vendor and the Admin', function () {
    config(['payments.driver' => 'live']);
    config(['services.marzpay.api_key' => 'k', 'services.marzpay.api_secret' => 's']);
    $refused = ['status' => 'error', 'message' => 'Insufficient balance'];
    Http::fake(['*/send-money' => Http::sequence()->push($refused, 400)->push($refused, 400)->push($refused, 400)
        ->push(['status' => 'success', 'data' => ['transaction' => ['uuid' => 'mz-out-1', 'status' => 'processing']]], 201)]);
    ['shop' => $shop, 'owner' => $owner] = openShop();
    $shop->update(['payout_destination_id' => PayoutDestination::factory()->create(['vendor_id' => $shop->vendor_id])->id]);
    $admin = User::factory()->create(['status' => 'Active', 'phone' => '256700999888']);
    $admin->assignRole('Admin');
    app(ShopLedger::class)->post($shop->id, LedgerKind::Adjustment, 20000, note: 'Opening balance');

    $payout = app(Payouts::class)->queueFor($shop->refresh());

    $payout->refresh();
    expect($payout->status)->toBe(PayoutStatus::Failed)
        ->and($payout->attempts)->toBe(3)
        ->and($payout->failure_reason)->toBe('Insufficient balance')
        ->and($payout->fee)->toBe(1000)
        ->and(app(ShopLedger::class)->balance($shop->id))->toBe(20000);
    expect(Http::recorded(fn ($request) => str_ends_with($request->url(), '/send-money')))->toHaveCount(3);
    Notification::assertSentTo($owner, MoneyNotice::class, fn (MoneyNotice $n) => str_contains($n->toArray($owner)['title'], 'failed'));
    Notification::assertSentTo($admin, MoneyNotice::class);

    // The Admin sends it again once the wallet is topped up.
    $this->actingAs($admin, 'sanctum');
    $this->postJson("/api/v1/payouts/{$payout->id}/retry")->assertCreated()->assertJsonPath('data.status', 'Sent')->assertJsonPath('data.amount', 19000);
    $this->postJson("/api/v1/payouts/{$payout->id}/retry")->assertJsonValidationErrors('payout');
    expect(Payout::query()->where('status', PayoutStatus::Sent)->sole()->provider_reference)->toBe('mz-out-1');

    // Both payouts found by the shop, here and on the shop's own Money page; "%" is text.
    $this->getJson('/api/v1/payouts?filter[search]='.urlencode($shop->name))->assertJsonPath('meta.total', 2);
    $this->getJson("/api/v1/payouts?filter[search]={$payout->reference}")->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/payouts?filter[search]=%25')->assertJsonPath('meta.total', 0);
    $this->getJson("/api/v1/shops/{$shop->id}/payouts?filter[search]={$payout->reference}")->assertJsonPath('meta.total', 1);
});

it('takes only signed MarzPay results, once, with MarzPay\'s own fee', function () {
    config(['payments.driver' => 'live']);
    config(['services.marzpay.api_key' => 'k', 'services.marzpay.api_secret' => 's']);
    Http::fake(['*/collect-money' => Http::response(['status' => 'success', 'data' => ['transaction' => ['uuid' => 'mz-in-1', 'status' => 'processing']]], 201)]);
    ['shop' => $shop, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx, onHand: '10');
    ['area' => $area] = servedArea($shop);
    $this->withHeader('X-Buyer-Token', buyerToken())->postJson('/api/v1/public/orders', [
        'checkout_id' => (string) Str::ulid(), 'name' => 'Aisha', 'lines' => [['variant_id' => $variant->id, 'quantity' => 2]],
        'delivery_area_id' => $area->id, 'street' => 'Ntinda Road', 'shops' => [$shop->id => ['payment_method' => 'Mobile Money']], 'gateway' => 'MarzPay',
    ])->assertCreated()->assertJsonPath('data.payment.is_sandbox', false);
    $payment = Payment::query()->sole();
    expect($payment->provider_reference)->toBe('mz-in-1');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/collect-money') && $request['phone_number'] === '+256772123456' && $request['reference'] === $payment->reference && $request['amount'] === 15000);

    $body = json_encode(['event_type' => 'collection.completed', 'transaction' => ['uuid' => 'mz-in-1', 'reference' => $payment->reference, 'status' => 'completed', 'charge' => ['raw' => 525]]]);
    $send = fn (array $headers) => $this->call('POST', '/api/v1/webhooks/marzpay', [], [], [], ['CONTENT_TYPE' => 'application/json', ...$headers], $body);
    $ts = (string) time();

    $send([])->assertUnauthorized();
    $send(['HTTP_X_MARZPAY_SIGNATURE' => "t={$ts},v1=".hash_hmac('sha256', "{$ts}.{$body}", 'wrong')])->assertUnauthorized();
    $old = (string) (time() - 3600);
    $send(['HTTP_X_MARZPAY_SIGNATURE' => "t={$old},v1=".hash_hmac('sha256', "{$old}.{$body}", 'test-signing-secret')])->assertUnauthorized();
    expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);

    $signed = ['HTTP_X_MARZPAY_SIGNATURE' => "t={$ts},v1=".hash_hmac('sha256', "{$ts}.{$body}", 'test-signing-secret')];
    $send($signed)->assertOk();
    $send($signed)->assertOk();

    expect($payment->refresh()->status)->toBe(PaymentStatus::Successful)
        ->and($payment->gateway_fee)->toBe(525)
        ->and($shop->ledgerEntries()->where('kind', LedgerKind::Sale)->count())->toBe(1)
        ->and(ShopOrder::query()->sole()->status->value)->toBe('Placed');
});

it('takes an OlyCash result only with the payment\'s own token and purchase id', function () {
    config(['payments.driver' => 'live', 'payments.olycash.id' => 'kheengz', 'payments.olycash.password' => 'p']);
    Http::fake([
        '*/authorize' => Http::response(['key' => 'session-key']),
        '*/purchases/pay' => Http::response(['message' => 'OK', 'purchase_id' => 'oly-77']),
    ]);
    ['shop' => $shop, 'location' => $location, 'fx' => $fx] = openShop();
    $variant = stockedProduct($shop, $location, $fx, onHand: '10');
    ['area' => $area] = servedArea($shop);
    $this->withHeader('X-Buyer-Token', buyerToken())->postJson('/api/v1/public/orders', [
        'checkout_id' => (string) Str::ulid(), 'name' => 'Aisha', 'lines' => [['variant_id' => $variant->id, 'quantity' => 2]],
        'delivery_area_id' => $area->id, 'street' => 'Ntinda Road', 'shops' => [$shop->id => ['payment_method' => 'Mobile Money']], 'gateway' => 'OlyCash',
    ])->assertCreated();
    $payment = Payment::query()->sole();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/purchases/pay') && $request['fee_paid_by'] === 'payee' && str_contains($request['post_response_url'], "/webhooks/olycash/{$payment->id}/{$payment->callback_token}"));

    $this->post("/api/v1/webhooks/olycash/{$payment->id}/wrong-token", ['purchase_id' => 'oly-77', 'message' => 'success'])->assertNotFound();
    $this->post("/api/v1/webhooks/olycash/{$payment->id}/{$payment->callback_token}", ['purchase_id' => 'oly-99', 'message' => 'success'])->assertStatus(409);
    $this->post("/api/v1/webhooks/olycash/{$payment->id}/{$payment->callback_token}", ['purchase_id' => 'oly-77', 'message' => 'initiated'])->assertOk();
    expect($payment->refresh()->status)->toBe(PaymentStatus::Pending);

    $this->post("/api/v1/webhooks/olycash/{$payment->id}/{$payment->callback_token}", ['purchase_id' => 'oly-77', 'message' => 'success', 'code' => 'TX1'])->assertOk();
    expect($payment->refresh()->status)->toBe(PaymentStatus::Successful)->and($payment->gateway_fee)->toBe(450);
});

it('shows a shop\'s money to its Owners and to Kheengz, and the rest of the money only to Kheengz', function () {
    ['shop' => $shop, 'owner' => $owner] = deliveredOnDelivery();
    $staff = User::factory()->create();
    $staff->assignRole('Vendor');
    $shop->vendor->members()->attach($staff->id, ['role' => 'Staff']);
    $shop->staff()->attach($staff->id);

    $this->actingAs($staff, 'sanctum');
    $this->getJson("/api/v1/shops/{$shop->id}/money")->assertForbidden();
    $this->getJson('/api/v1/payments')->assertForbidden();

    $this->actingAs($owner, 'sanctum');
    $this->putJson("/api/v1/shops/{$shop->id}/payment-methods", ['accepts_mobile_money' => false, 'accepts_card' => true])->assertOk()
        ->assertJsonPath('data.accepts_card', true)->assertJsonPath('data.platform.card_enabled', false);
    $this->getJson('/api/v1/money/overview')->assertForbidden();

    actingAsRole('Staff');
    $this->getJson("/api/v1/shops/{$shop->id}/money")->assertOk()->assertJsonPath('data.can', ['own' => false, 'manage' => false]);
    $this->getJson('/api/v1/money/overview')->assertOk()->assertJsonPath('data.owed_by_shops', 450)->assertJsonPath('data.shops_owing', 1)->assertJsonPath('data.commission_earned', 450);
    $this->getJson('/api/v1/money/shops?owing=1')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.balance', -450);
    $this->postJson("/api/v1/shops/{$shop->id}/ledger/adjustments", ['amount' => 450, 'note' => 'Waived'])->assertForbidden();

    actingAsAdmin();
    $this->postJson("/api/v1/shops/{$shop->id}/ledger/adjustments", ['amount' => 450, 'note' => 'Waived for the launch'])->assertCreated();
    expect(app(ShopLedger::class)->balance($shop->id))->toBe(0)->and($shop->refresh()->owing_since)->toBeNull();
});
