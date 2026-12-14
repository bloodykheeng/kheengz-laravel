<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Gateway;
use App\Enums\LedgerKind;
use App\Enums\PaymentPurpose;
use App\Enums\PayoutStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Http\Resources\PayoutResource;
use App\Http\Resources\ShopLedgerEntryResource;
use App\Models\Payment;
use App\Models\PlatformSettings;
use App\Models\Shop;
use App\Models\User;
use App\Payments\Data\CallbackResult;
use App\Services\Fees;
use App\Services\PaymentService;
use App\Services\Payouts;
use App\Services\ShopDebt;
use App\Services\ShopLedger;
use App\Support\BusinessDate;
use App\Support\Like;
use App\Support\PerPage;
use App\Support\Phone;
use App\Traits\LoggableTrait;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * A shop's money (D41; docs/payments.md): its balance and what it owes, every ledger line, its payouts, the ways it
 * takes payment online, and paying what it owes by Mobile Money. Seen by the vendor's Owners and by Kheengz
 * (`view payments`); changed by the Owners.
 */
#[Group('Money', 'Shop balances, payouts and payments.', weight: 11)]
class ShopMoneyController extends Controller
{
    use LoggableTrait;

    public function __construct(
        private readonly ShopLedger $ledger,
        private readonly ShopDebt $debt,
        private readonly Payouts $payouts,
        private readonly Fees $fees,
        private readonly PaymentService $payments,
    ) {}

    public function show(Request $request, Shop $shop): JsonResponse
    {
        return response()->json(['data' => $this->summary($shop, $request->user())]);
    }

    /** @return array<string, mixed> */
    private function summary(Shop $shop, User $user): array
    {
        $shop->load('payoutDestination');
        $settings = PlatformSettings::current();
        $balance = $this->ledger->balance($shop->id);
        [$limitAmount, $limitDays] = $this->debt->limits($shop);
        $inFlight = $shop->payouts()->whereIn('status', [PayoutStatus::Queued, PayoutStatus::Sent])->latest('id')->first();
        $debtPayment = Payment::query()->where('shop_id', $shop->id)->where('purpose', PaymentPurpose::Debt)->latest('id')->first();

        return [
            'shop' => ['id' => $shop->id, 'name' => $shop->name, 'phone' => Phone::local($shop->phone)],
            'balance' => $balance,
            'owed' => max(0, -$balance),
            // What a debt prompt asks for: at least the gateway's minimum, the rest staying as credit.
            'debt_to_pay' => $balance < 0 ? max(-$balance, (int) config('payments.min_amount')) : 0,
            'held' => max(0, $balance),
            'limits' => ['amount' => $limitAmount, 'days' => $limitDays],
            'owing_since' => $shop->owing_since,
            'pay_by' => $shop->owing_since?->copy()->addDays($limitDays),
            'hidden_at' => $shop->debt_hidden_at,
            'warned_at' => $shop->debt_warned_at,
            'destination' => $shop->payoutDestination === null ? null : ['label' => $shop->payoutDestination->label(), 'status' => $shop->payoutDestination->status->value],
            'payout_blocker' => $inFlight === null && $balance > 0 ? $this->payouts->blocker($shop) : null,
            'payout_in_flight' => $inFlight === null ? null : new PayoutResource($inFlight),
            'debt_payment' => $debtPayment === null ? null : new PaymentResource($debtPayment),
            'accepts_mobile_money' => $shop->accepts_mobile_money,
            'accepts_card' => $shop->accepts_card,
            'terms' => [
                'commission_bps' => $this->fees->commissionBps($shop),
                'fixed_fee_per_order' => $settings->fixed_fee_per_order,
                'service_fee_per_order' => $settings->service_fee_per_order,
            ],
            'platform' => [
                'gateways' => $settings->onlineGateways(),
                'card_enabled' => $settings->card_enabled && $settings->marzpay_enabled,
                'sandbox' => config('payments.driver') !== 'live',
            ],
            // What the reader may do here: the shop's Owners pay debts and choose payment methods; Kheengz adjusts and pays out.
            'can' => ['own' => $user->can('own', $shop), 'manage' => $user->can('manage payments')],
        ];
    }

    public function ledger(Request $request, Shop $shop): AnonymousResourceCollection
    {
        $entries = QueryBuilder::for($shop->ledgerEntries()->getQuery())
            ->allowedFilters(
                // A line by its note ("Paid by MTN prompt", an adjustment's reason) or its order's number.
                AllowedFilter::callback('search', function (Builder $q, $value) {
                    $term = (string) $value;
                    $q->where(function (Builder $w) use ($term) {
                        Like::contains($w, 'shop_ledger_entries.note', $term);
                        $w->orWhereHas('shopOrder.order', fn (Builder $o) => Like::contains($o, 'orders.number', mb_strtoupper($term)));
                    });
                }),
                AllowedFilter::callback('kind', fn (Builder $q, $value) => $q->whereIn('kind', (array) $value)),
                AllowedFilter::callback('start_date', fn (Builder $q, $value) => $q->where('created_at', '>=', BusinessDate::rangeStartUtc((string) $value))),
                AllowedFilter::callback('end_date', fn (Builder $q, $value) => $q->where('created_at', '<=', BusinessDate::rangeEndUtc((string) $value))),
            )
            ->defaultSort('-created_at')
            ->orderBy('id', 'desc')
            ->with('shopOrder.order')
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return ShopLedgerEntryResource::collection($entries);
    }

    public function payouts(Request $request, Shop $shop): AnonymousResourceCollection
    {
        $payouts = QueryBuilder::for($shop->payouts()->getQuery())
            ->allowedFilters(AllowedFilter::exact('status'), AllowedFilter::scope('search'))
            ->defaultSort('-created_at')
            ->orderBy('id', 'desc')
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return PayoutResource::collection($payouts);
    }

    /** Which ways buyers may pay this shop online. Pay on delivery is set per delivery area. */
    public function paymentMethods(Request $request, Shop $shop): JsonResponse
    {
        $validated = $request->validate([
            'accepts_mobile_money' => ['required', 'boolean'],
            'accepts_card' => ['required', 'boolean'],
        ]);
        $before = $this->captureOriginal($shop);
        $shop->forceFill($validated + ['updated_by' => $request->user()->id])->save();
        $this->logActivity('shop_payment_methods_updated', "{$shop->name} now takes: ".collect(['Mobile Money' => $shop->accepts_mobile_money, 'card' => $shop->accepts_card])->filter()->keys()->implode(', ').'.', [
            'changes' => $this->buildChanges($shop, $before),
        ], $shop);

        return response()->json(['message' => 'Payment methods saved.', 'data' => $this->summary($shop, $request->user())]);
    }

    /** Pay what the shop owes: a Mobile Money prompt for exactly that. */
    public function payDebt(Request $request, Shop $shop): JsonResponse
    {
        $validated = $request->validate([
            'gateway' => ['required', Rule::enum(Gateway::class)],
            'phone' => ['required', 'string', 'max:20'],
        ]);
        $payment = $this->payments->startForDebt($shop, Gateway::from($validated['gateway']), (string) Phone::international($validated['phone']), $request->user());

        return response()->json(['message' => 'Check the phone to approve the payment.', 'data' => new PaymentResource($payment)], 201);
    }

    /** The sandbox phone for a debt payment (PAYMENT_DRIVER=sandbox): no money moves. */
    public function sandbox(Request $request, Shop $shop, Payment $payment): JsonResponse
    {
        abort_unless($payment->is_sandbox && $payment->shop_id === $shop->id, 404);
        $outcome = $request->validate(['outcome' => ['required', Rule::in(['approve', 'decline'])]])['outcome'];

        $this->payments->apply($payment, new CallbackResult(
            outcome: $outcome === 'approve' ? CallbackResult::SUCCESSFUL : CallbackResult::FAILED,
            providerCode: $outcome === 'approve' ? 'SANDBOX-OK' : 'SANDBOX-DECLINED',
            failureReason: $outcome === 'approve' ? null : 'The payment was declined on the phone.',
            payload: ['outcome' => $outcome, 'sandbox' => true],
        ));

        return response()->json(['data' => new PaymentResource($payment->refresh())]);
    }

    /** Kheengz puts a mistake right with a signed line of its own (never by editing one). */
    public function adjust(Request $request, Shop $shop): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'not_in:0', 'between:-100000000,100000000'],
            'note' => ['required', 'string', 'min:5', 'max:255'],
        ]);
        $entry = $this->ledger->post($shop->id, LedgerKind::Adjustment, (int) $validated['amount'], [], $validated['note'], $request->user());
        $this->logActivity('shop_ledger_adjusted', 'UGX '.number_format((int) $validated['amount'])." put on {$shop->name}'s balance: {$validated['note']}", [
            'amount' => (int) $validated['amount'], 'note' => $validated['note'],
        ], $shop);

        return response()->json(['message' => 'Adjustment posted.', 'data' => new ShopLedgerEntryResource($entry)], 201);
    }

    /** Kheengz sends the shop's balance now, when nothing stops it. */
    public function payOut(Request $request, Shop $shop): JsonResponse
    {
        $payout = $this->payouts->queueFor($shop, $request->user());
        if ($payout === null) {
            throw ValidationException::withMessages(['payout' => [$this->payouts->blocker($shop) ?? 'Nothing to pay out.']]);
        }

        return response()->json(['message' => 'Payout on its way.', 'data' => new PayoutResource($payout->refresh())], 201);
    }
}
