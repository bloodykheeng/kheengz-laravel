<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\LedgerKind;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Http\Resources\PayoutResource;
use App\Http\Resources\ShopOrderResource;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Shop;
use App\Models\ShopLedgerEntry;
use App\Models\ShopOrder;
use App\Payments\GatewayUnavailable;
use App\Payments\MarzPay\MarzPayClient;
use App\Services\Payouts;
use App\Support\BusinessDate;
use App\Support\PerPage;
use App\Traits\LoggableTrait;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Kheengz's money (D41; docs/payments.md): what it holds for shops and what they owe, every payment attempt and
 * payout, and the refunds it owes buyers. Seen with `view payments`; refunds and payout retries need `manage payments`.
 */
#[Group('Money', 'Shop balances, payouts and payments.', weight: 11)]
class MoneyController extends Controller
{
    use LoggableTrait;

    public function overview(MarzPayClient $marzpay): JsonResponse
    {
        $balances = ShopLedgerEntry::query()->select('shop_id', DB::raw('SUM(amount) as balance'))->groupBy('shop_id')->pluck('balance', 'shop_id')->map(fn ($b) => (int) $b);
        $earned = -(int) ShopLedgerEntry::query()->whereIn('kind', [LedgerKind::Commission, LedgerKind::CommissionOwed, LedgerKind::ServiceFee, LedgerKind::CommissionReturned])->sum('amount');

        $wallet = null;
        $walletError = null;
        if (config('payments.driver') === 'live') {
            try {
                $wallet = $marzpay->balance();
            } catch (GatewayUnavailable $e) {
                $walletError = $e->getMessage();
            }
        }

        return response()->json(['data' => [
            'held_for_shops' => $balances->filter(fn (int $b) => $b > 0)->sum(),
            'owed_by_shops' => -$balances->filter(fn (int $b) => $b < 0)->sum(),
            'shops_owing' => $balances->filter(fn (int $b) => $b < 0)->count(),
            'shops_hidden' => Shop::query()->whereNotNull('debt_hidden_at')->count(),
            'commission_earned' => $earned,
            'refunds_due' => [
                'count' => ShopOrder::query()->where('refund_due', '>', 0)->whereNull('refunded_at')->count() + Payment::query()->where('is_duplicate', true)->whereNull('refunded_at')->count(),
                'amount' => (int) ShopOrder::query()->where('refund_due', '>', 0)->whereNull('refunded_at')->sum('refund_due') + (int) Payment::query()->where('is_duplicate', true)->whereNull('refunded_at')->sum('amount'),
            ],
            'payouts_failed' => Payout::query()->where('status', PayoutStatus::Failed)->whereNull('retried_by')->count(),
            'payouts_in_flight' => Payout::query()->whereIn('status', [PayoutStatus::Queued, PayoutStatus::Sent])->count(),
            'payments_pending' => Payment::query()->where('status', PaymentStatus::Pending)->count(),
            'marzpay_balance' => $wallet,
            'marzpay_balance_error' => $walletError,
            'sandbox' => config('payments.driver') !== 'live',
        ]]);
    }

    /** Every shop with money on its ledger, with its balance, most owed first. */
    public function shops(Request $request): JsonResponse
    {
        $balance = ShopLedgerEntry::query()->selectRaw('COALESCE(SUM(amount), 0)')->whereColumn('shop_ledger_entries.shop_id', 'shops.id');
        $shops = Shop::query()
            ->select(['shops.id', 'shops.name', 'shops.slug', 'shops.owing_since', 'shops.debt_hidden_at', 'shops.debt_warned_at'])
            ->selectSub($balance, 'balance')
            ->whereHas('ledgerEntries')
            ->when($request->filled('search'), fn (Builder $q) => $q->where('shops.name', 'like', '%'.$request->string('search').'%'))
            ->when($request->boolean('owing'), fn (Builder $q) => $q->whereRaw('('.$balance->toSql().') < 0', $balance->getBindings()))
            ->orderBy('balance')->orderBy('shops.id', 'desc')
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return response()->json($shops->through(fn (Shop $shop) => [
            'id' => $shop->id,
            'name' => $shop->name,
            'slug' => $shop->slug,
            'balance' => (int) $shop->getAttribute('balance'),
            'owing_since' => $shop->owing_since,
            'hidden_at' => $shop->debt_hidden_at,
            'warned_at' => $shop->debt_warned_at,
        ]));
    }

    public function payments(Request $request): AnonymousResourceCollection
    {
        $payments = QueryBuilder::for(Payment::query())
            ->allowedFilters(
                AllowedFilter::scope('search'),
                AllowedFilter::exact('status'),
                AllowedFilter::exact('gateway'),
                AllowedFilter::exact('purpose'),
                AllowedFilter::exact('method'),
                AllowedFilter::callback('refund_due', fn (Builder $q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('is_duplicate', true)->whereNull('refunded_at') : $q),
                AllowedFilter::callback('start_date', fn (Builder $q, $v) => $q->where('created_at', '>=', BusinessDate::rangeStartUtc((string) $v))),
                AllowedFilter::callback('end_date', fn (Builder $q, $v) => $q->where('created_at', '<=', BusinessDate::rangeEndUtc((string) $v))),
            )
            ->allowedSorts('created_at', 'amount', 'status', 'paid_at')
            ->defaultSort('-created_at')
            ->orderBy('id', 'desc')
            ->with(['order', 'shop', 'refundedBy'])
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return PaymentResource::collection($payments);
    }

    /**
     * Record that money which landed with nothing to pay for was given back. Sent outside Kheengz, from the wallet;
     * nothing is posted to a ledger, because it never reached a shop.
     */
    public function refundPayment(Request $request, Payment $payment): JsonResponse
    {
        $validated = $this->refundRules($request);
        $payment = DB::transaction(function () use ($payment, $validated, $request) {
            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if (! $locked->refundDue()) {
                throw ValidationException::withMessages(['refund_reference' => [$locked->is_duplicate ? 'This payment was already refunded.' : 'Only money that landed with nothing to pay for is refunded here.']]);
            }
            $locked->forceFill(['refund_reference' => $validated['refund_reference'], 'refunded_at' => $validated['refunded_at'] ?? now(), 'refunded_by' => $request->user()->id])->save();

            return $locked;
        });

        $this->logActivity('payment_refunded', 'UGX '.number_format($payment->amount)." refunded to {$payment->phone} (reference {$payment->refund_reference}).", ['snapshot' => $this->buildModelSnapshot($payment)], $payment);

        return response()->json(['message' => 'Refund recorded.', 'data' => new PaymentResource($payment->load(['order', 'shop', 'refundedBy']))]);
    }

    public function payouts(Request $request): AnonymousResourceCollection
    {
        $payouts = QueryBuilder::for(Payout::query())
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::exact('shop_id'),
                AllowedFilter::exact('method'),
                AllowedFilter::callback('search', fn (Builder $q, $v) => $q->where(fn (Builder $w) => $w->where('reference', 'like', "%{$v}%")->orWhere('account_number', 'like', "%{$v}%")->orWhereHas('shop', fn (Builder $s) => $s->where('name', 'like', "%{$v}%")))),
                AllowedFilter::callback('start_date', fn (Builder $q, $v) => $q->where('created_at', '>=', BusinessDate::rangeStartUtc((string) $v))),
                AllowedFilter::callback('end_date', fn (Builder $q, $v) => $q->where('created_at', '<=', BusinessDate::rangeEndUtc((string) $v))),
            )
            ->allowedSorts('created_at', 'amount', 'status')
            ->defaultSort('-created_at')
            ->orderBy('id', 'desc')
            ->with(['shop', 'retriedBy'])
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return PayoutResource::collection($payouts);
    }

    /** Send a failed payout's money again: a new payout of the shop's balance, which holds it again. */
    public function retryPayout(Request $request, Payout $payout, Payouts $payouts): JsonResponse
    {
        if ($payout->status !== PayoutStatus::Failed || $payout->retried_by !== null) {
            throw ValidationException::withMessages(['payout' => ['Only a failed payout not yet retried can be sent again.']]);
        }
        $new = $payouts->retry($payout, $request->user());
        if ($new === null) {
            throw ValidationException::withMessages(['payout' => [$payouts->blocker($payout->shop) ?? 'Nothing to pay out.']]);
        }

        return response()->json(['message' => 'Payout sent again.', 'data' => new PayoutResource($new->refresh()->load('shop'))], 201);
    }

    /** Shop orders paid online that were cancelled or came back: the buyer is owed the part's total. */
    public function refunds(Request $request): AnonymousResourceCollection
    {
        $orders = QueryBuilder::for(ShopOrder::query()->where('refund_due', '>', 0))
            ->allowedFilters(
                AllowedFilter::callback('pending', fn (Builder $q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereNull('refunded_at') : $q->whereNotNull('refunded_at')),
                AllowedFilter::exact('shop_id'),
            )
            ->defaultSort('-updated_at')
            ->orderBy('id', 'desc')
            ->with(['order.latestPayment', 'shop', 'location', 'refundedBy'])
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return ShopOrderResource::collection($orders);
    }

    public function recordRefund(Request $request, ShopOrder $shopOrder): JsonResponse
    {
        $validated = $this->refundRules($request);
        $shopOrder = DB::transaction(function () use ($shopOrder, $validated, $request) {
            /** @var ShopOrder $locked */
            $locked = ShopOrder::query()->whereKey($shopOrder->id)->lockForUpdate()->firstOrFail();
            if ($locked->refund_due === 0 || $locked->refunded_at !== null) {
                throw ValidationException::withMessages(['refund_reference' => [$locked->refunded_at !== null ? 'This refund was already recorded.' : 'Nothing is owed back on this order.']]);
            }
            $locked->forceFill(['refund_reference' => $validated['refund_reference'], 'refunded_at' => $validated['refunded_at'] ?? now(), 'refunded_by' => $request->user()->id])->save();

            return $locked;
        });
        $shopOrder->load(['order.latestPayment', 'shop', 'location', 'refundedBy']);

        $this->logActivity('order_refunded', 'UGX '.number_format($shopOrder->refund_due)." refunded to the buyer of {$shopOrder->reference()} (reference {$shopOrder->refund_reference}).", [
            'refund_reference' => $shopOrder->refund_reference,
        ], $shopOrder);

        return response()->json(['message' => 'Refund recorded.', 'data' => new ShopOrderResource($shopOrder)]);
    }

    /** @return array{refund_reference: string, refunded_at?: string|null} */
    private function refundRules(Request $request): array
    {
        /** @var array{refund_reference: string, refunded_at?: string|null} */
        return $request->validate([
            'refund_reference' => ['required', 'string', 'max:80'],
            'refunded_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);
    }
}
