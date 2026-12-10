<?php

namespace App\Payments\Gateways;

use App\Enums\PayoutStatus;
use App\Jobs\SimulateSandboxPayment;
use App\Models\Payment;
use App\Models\Payout;
use App\Payments\Contracts\PaymentGateway;
use App\Payments\Contracts\SendsPayouts;
use App\Payments\Data\CallbackResult;
use App\Payments\Data\InitiationResult;
use App\Payments\Data\PayoutResult;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * No money moves (PAYMENT_DRIVER=sandbox; docs/payments.md). The waiting screen plays the phone (Approve, Decline),
 * a queued job approves on its own after a few seconds if nobody does, and payouts are paid at once, so the whole
 * flow runs on a laptop with no gateway keys. Stands in for whichever gateway the buyer chose.
 */
class SandboxGateway implements PaymentGateway, SendsPayouts
{
    public function initiate(Payment $payment): InitiationResult
    {
        $reference = 'SBX-'.now()->format('ymdHis').'-'.Str::upper(Str::random(4));

        $delay = (int) config('payments.sandbox.auto_approve_after', 25);
        if ($delay > 0) {
            SimulateSandboxPayment::dispatch($payment->id, 'approve')->delay(now()->addSeconds($delay));
        }

        return new InitiationResult(
            providerReference: $reference,
            request: ['phone' => $payment->phone, 'amount' => $payment->amount, 'method' => $payment->method->value],
            response: ['message' => 'OK', 'reference' => $reference, 'sandbox' => true],
        );
    }

    public function parseCallback(Request $request): CallbackResult
    {
        $approved = $request->input('outcome') === 'approve';

        return new CallbackResult(
            outcome: $approved ? CallbackResult::SUCCESSFUL : CallbackResult::FAILED,
            providerCode: $approved ? 'SANDBOX-OK' : 'SANDBOX-DECLINED',
            failureReason: $approved ? null : 'The payment was declined on the phone.',
            payload: $request->only('outcome'),
        );
    }

    public function sendPayout(Payout $payout): PayoutResult
    {
        return new PayoutResult(PayoutStatus::Paid, providerReference: 'SBX-PAYOUT-'.Str::upper(Str::random(6)), payload: ['sandbox' => true]);
    }
}
