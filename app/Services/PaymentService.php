<?php

namespace App\Services;

use App\Enums\Gateway;
use App\Enums\LedgerKind;
use App\Enums\OrderActor;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\ShopOrderStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PlatformSettings;
use App\Models\Shop;
use App\Models\ShopOrder;
use App\Models\User;
use App\Notifications\MoneyNotice;
use App\Payments\Contracts\ChecksPaymentStatus;
use App\Payments\Data\CallbackResult;
use App\Payments\PaymentGatewayException;
use App\Payments\PaymentManager;
use App\Support\Phone;
use App\Traits\LoggableTrait;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Starting a payment and the only place its outcome is decided (D41; docs/payments.md). Copied from GiftNest.
 *
 * Every outcome is applied once, whoever reports it first (the gateway's callback, a status check, the sandbox
 * phone, the expiry sweep): the payment row is re-read under `lockForUpdate`, and one that is no longer Pending is
 * left as it is. An order payment that lands moves its parts from Awaiting payment to Placed, posts the money to each
 * shop's ledger, tells the buyer and the shops, then pays the shops out. Money that lands with nothing left to pay
 * for (paid twice, or after the parts were cancelled) is kept apart and flagged for the Admin to refund.
 */
class PaymentService
{
    use LoggableTrait;

    /**
     * Failures Kheengz decided without hearing from the gateway. The prompt may still be approved on the phone after,
     * so a success reported later overturns these two (the money did move). A failure the gateway reported is final.
     */
    public const TIMED_OUT = 'The prompt was not approved in time.';

    public const REPLACED = 'Replaced by a new prompt.';

    public function __construct(
        private readonly PaymentManager $gateways,
        private readonly Fees $fees,
        private readonly ShopLedger $ledger,
        private readonly ShopOrderMoney $orderMoney,
        private readonly OrderFulfilment $fulfilment,
        private readonly OrderNotices $notices,
        private readonly Payouts $payouts,
        private readonly Notifier $notifier,
    ) {}

    /**
     * Prompt the buyer for every part of the order still awaiting payment. A prompt still on its way is replaced.
     *
     * @throws ValidationException when there is nothing to pay, the way is not open, or the gateway refused
     */
    public function startForOrder(Order $order, Gateway $gateway, PaymentMethod $method, ?string $phone): Payment
    {
        $parts = $order->shopOrders()->where('status', ShopOrderStatus::AwaitingPayment)->get();
        if ($parts->isEmpty()) {
            throw ValidationException::withMessages(['payment' => ['Nothing on this order is waiting to be paid.']]);
        }
        if ($parts->contains(fn (ShopOrder $part) => $part->payment_method !== $method)) {
            throw ValidationException::withMessages(['payment' => ["Pay this order by {$parts->first()->payment_method->value}."]]);
        }

        return $this->start(PaymentPurpose::Order, $gateway, $method, $phone, (int) $parts->sum('total'), ['order_id' => $order->id]);
    }

    /**
     * Prompt the shop's phone for what it owes. Kheengz carries the gateway fee on these (D41). Below the least a
     * gateway collects (UGX 500), the prompt is for that least and the rest stays on the shop's balance as credit.
     *
     * @throws ValidationException
     */
    public function startForDebt(Shop $shop, Gateway $gateway, string $phone, User $by): Payment
    {
        $owed = max(0, -$this->ledger->balance($shop->id));
        if ($owed === 0) {
            throw ValidationException::withMessages(['payment' => ["{$shop->name} owes nothing."]]);
        }

        $amount = max($owed, (int) config('payments.min_amount'));
        $payment = $this->start(PaymentPurpose::Debt, $gateway, PaymentMethod::MobileMoney, $phone, $amount, ['shop_id' => $shop->id]);
        $this->logActivity('debt_payment_started', "{$by->name} asked for UGX ".number_format($amount)." from {$phone} for what {$shop->name} owes.", ['snapshot' => $this->buildModelSnapshot($payment)], $payment);

        return $payment;
    }

    /**
     * Ask the gateway what became of a Pending payment whose callback has not come, and apply a clear answer. True
     * when the payment settled.
     */
    public function reconcile(Payment $payment): bool
    {
        if (! $payment->isPending()) {
            return false;
        }
        $gateway = $this->gateways->for($payment);
        if (! $gateway instanceof ChecksPaymentStatus) {
            return false;
        }
        $result = $gateway->checkStatus($payment);
        if ($result === null || ! $result->isFinal()) {
            return false;
        }
        $this->apply($payment, $result);

        return ! $payment->refresh()->isPending();
    }

    public function apply(Payment $payment, CallbackResult $result): Payment
    {
        return match ($result->outcome) {
            CallbackResult::SUCCESSFUL => $this->markSuccessful($payment, $result),
            CallbackResult::FAILED => $this->markFailed($payment, $result->failureReason ?? 'The payment did not go through.', $result->payload),
            default => $this->recordInterim($payment, $result->payload),
        };
    }

    public function markSuccessful(Payment $payment, CallbackResult $result): Payment
    {
        $outcome = DB::transaction(function () use ($payment, $result) {
            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $late = $this->settledLocally($locked);
            if (! $locked->isPending() && ! $late) {
                return null;
            }

            $fee = $result->fee ?? $this->fees->gatewayEstimate($locked->gateway, $locked->method, $locked->amount);
            $locked->forceFill([
                'status' => PaymentStatus::Successful,
                'gateway_fee' => $fee,
                'provider_reference' => $result->providerReference ?: $locked->provider_reference,
                'provider_code' => $result->providerCode,
                'callback_payload' => $result->payload ?: $locked->callback_payload,
                'failure_reason' => null,
                'paid_at' => now(),
            ]);

            if ($locked->purpose === PaymentPurpose::Debt) {
                $locked->save();
                $this->ledger->post((string) $locked->shop_id, LedgerKind::DebtPaid, $locked->amount, ['payment_id' => $locked->id], 'Paid by '.Phone::local($locked->phone));

                return ['kind' => 'debt', 'parts' => collect(), 'late' => $late];
            }

            // The parts this payment is for, as they are now. If they no longer add up to what was paid (paid twice,
            // or cancelled while the prompt was out), nothing is applied: the money waits for the Admin to refund.
            $parts = ShopOrder::query()->where('order_id', $locked->order_id)->where('status', ShopOrderStatus::AwaitingPayment)
                ->orderBy('sequence')->lockForUpdate()->get();
            if ($parts->isEmpty() || (int) $parts->sum('total') !== $locked->amount) {
                $locked->forceFill(['is_duplicate' => true])->save();

                return ['kind' => 'duplicate', 'parts' => collect(), 'late' => $late];
            }
            $locked->save();

            $shares = $this->fees->split($fee, $parts->mapWithKeys(fn (ShopOrder $p) => [$p->id => $p->total])->all());
            foreach ($parts as $part) {
                $this->fulfilment->move($part, ShopOrderStatus::Placed, OrderActor::Automatic, quiet: true);
                $part->forceFill(['paid_at' => $locked->paid_at])->save();
                $this->orderMoney->paid($part, $locked, $shares[$part->id]);
            }

            return ['kind' => 'order', 'parts' => $parts, 'late' => $late];
        });

        $payment->refresh();
        if ($outcome === null) {
            return $payment;
        }

        match ($outcome['kind']) {
            'duplicate' => $this->duplicate($payment),
            'debt' => $this->logActivity('debt_paid', 'UGX '.number_format($payment->amount).' paid for what '.$payment->shop?->name.' owed.', ['snapshot' => $this->buildModelSnapshot($payment)], $payment),
            default => $this->orderPaid($payment, $outcome['parts'], $outcome['late']),
        };

        return $payment;
    }

    /** @param  array<string, mixed>  $payload */
    public function markFailed(Payment $payment, string $reason, array $payload = []): Payment
    {
        $changed = DB::transaction(function () use ($payment, $reason, $payload) {
            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isPending()) {
                return false;
            }
            $locked->forceFill([
                'status' => PaymentStatus::Failed,
                'failure_reason' => mb_substr($reason, 0, 250),
                'callback_payload' => $payload ?: $locked->callback_payload,
            ])->save();

            return true;
        });

        $payment->refresh();
        if ($changed) {
            $this->logActivity('payment_failed', 'UGX '.number_format($payment->amount)." by {$payment->method->value} did not go through: {$reason}", ['snapshot' => $this->buildModelSnapshot($payment)], $payment);
        }

        return $payment;
    }

    /**
     * @param  array{order_id?: string, shop_id?: string}  $for
     *
     * @throws ValidationException
     */
    private function start(PaymentPurpose $purpose, Gateway $gateway, PaymentMethod $method, ?string $phone, int $amount, array $for): Payment
    {
        $settings = PlatformSettings::current();
        $card = $method === PaymentMethod::Card;
        $gateway = $card ? Gateway::MarzPay : $gateway;
        $open = match (true) {
            $card => $settings->card_enabled && $settings->marzpay_enabled,
            $gateway === Gateway::MarzPay => $settings->marzpay_enabled,
            default => $settings->olycash_enabled,
        };
        if (! $open) {
            throw ValidationException::withMessages(['gateway' => [$card ? 'Card payments are off just now.' : "{$gateway->value} is off just now. Choose another way to pay."]]);
        }
        if (! $card && Phone::international((string) $phone) === null) {
            throw ValidationException::withMessages(['phone' => ['Give the Mobile Money number to prompt.']]);
        }
        if ($amount < (int) config('payments.min_amount') || $amount > (int) config('payments.max_amount')) {
            throw ValidationException::withMessages(['payment' => ['One online payment is UGX '.number_format((int) config('payments.min_amount')).' to '.number_format((int) config('payments.max_amount')).'.']]);
        }

        // A prompt still on its way is replaced, so the newest is the one the screen waits for. If the old one is
        // approved after all, it lands as paid twice and is refunded.
        Payment::query()->where($for)->where('status', PaymentStatus::Pending)->get()
            ->each(fn (Payment $old) => $this->markFailed($old, self::REPLACED));

        $payment = Payment::query()->create([
            ...$for,
            'purpose' => $purpose,
            'gateway' => $gateway,
            'is_sandbox' => $this->gateways->isSandbox(),
            'method' => $method,
            'phone' => $card ? null : Phone::international((string) $phone),
            'amount' => $amount,
            'status' => PaymentStatus::Pending,
        ]);

        try {
            $started = $this->gateways->for($payment)->initiate($payment);
        } catch (PaymentGatewayException $e) {
            Log::warning('Payment prompt refused', ['payment' => $payment->id, 'context' => $e->context]);
            $this->markFailed($payment, $e->getMessage(), $e->context);

            throw ValidationException::withMessages(['payment' => [$e->getMessage()]]);
        }

        // A sandbox phone may already have answered (the queue runs at once in tests): only fill what is still empty.
        $payment->refresh()->forceFill([
            'provider_reference' => $payment->provider_reference ?? $started->providerReference,
            'request_payload' => $started->request,
            'redirect_url' => $started->redirectUrl,
        ])->save();

        return $payment;
    }

    /** @param  Collection<int, ShopOrder>  $parts */
    private function orderPaid(Payment $payment, Collection $parts, bool $late): void
    {
        $order = $payment->order()->with('shopOrders.shop.vendor', 'shopOrders.items')->firstOrFail();
        $paidIds = $parts->pluck('id')->all();
        $this->notices->paid($order, $order->shopOrders->whereIn('id', $paidIds)->values(), $payment);

        $this->logActivity('payment_successful', 'UGX '.number_format($payment->amount)." for order {$order->number} paid by {$payment->method->value} ({$payment->gateway->value}).", [
            'snapshot' => $this->buildModelSnapshot($payment),
            'confirmed_after_timeout' => $late,
        ], $payment);

        foreach ($order->shopOrders->whereIn('id', $paidIds)->pluck('shop')->unique('id') as $shop) {
            $this->payouts->queueFor($shop);
        }
    }

    private function duplicate(Payment $payment): void
    {
        $payment->loadMissing('order');
        $what = $payment->order === null ? 'a shop debt' : "order {$payment->order->number}";
        $amount = 'UGX '.number_format($payment->amount);
        $this->logActivity('payment_duplicate', "{$amount} from ".Phone::local($payment->phone)." landed for {$what} with nothing left to pay. Refund due.", ['snapshot' => $this->buildModelSnapshot($payment)], $payment);
        $this->notifier->admins(new MoneyNotice('warning', "Refund {$amount}: nothing left to pay", "It landed for {$what} after it was paid or cancelled. Send it back to ".Phone::local($payment->phone).' and record it on Payments.', '/dashboard/payments?refund_due=1'));
        $this->notifier->smsAdmins("Kheengz: {$amount} from ".Phone::local($payment->phone)." landed for {$what} with nothing left to pay. Refund it and record it on Payments.");
    }

    private function settledLocally(Payment $payment): bool
    {
        return $payment->status === PaymentStatus::Failed && in_array($payment->failure_reason, [self::TIMED_OUT, self::REPLACED], true);
    }

    /** @param  array<string, mixed>  $payload */
    private function recordInterim(Payment $payment, array $payload): Payment
    {
        if ($payment->isPending() && $payload !== []) {
            $payment->forceFill(['callback_payload' => $payload])->save();
        }

        return $payment;
    }
}
