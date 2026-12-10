<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Gateway;
use App\Http\Controllers\Controller;
use App\Jobs\SendPayout;
use App\Models\Payment;
use App\Models\Payout;
use App\Payments\Data\CallbackResult;
use App\Payments\Gateways\MarzPayGateway;
use App\Payments\Gateways\OlyCashGateway;
use App\Services\PaymentService;
use App\Services\Payouts;
use Dedoc\Scramble\Attributes\ExcludeRouteFromDocs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Results from the gateways (docs/payments.md). Each answer only goes through PaymentService or Payouts, which apply
 * it once under a lock, so a gateway retrying a callback changes nothing the second time.
 *
 *  - MarzPay signs its callbacks (X-MarzPay-Signature); an unsigned, stale or wrongly signed one is refused. One URL
 *    for collections and payouts: our reference (the UUID we sent) says which.
 *  - OlyCash does not sign: its URL carries the payment's id and its own 48-character token, and the purchase id in
 *    the body must match the one OlyCash gave us. A forged call needs both.
 */
class PaymentWebhookController extends Controller
{
    #[ExcludeRouteFromDocs]
    public function marzpay(Request $request, MarzPayGateway $marzpay, PaymentService $payments, Payouts $payouts): JsonResponse
    {
        if (! $marzpay->hasValidSignature($request)) {
            Log::warning('Rejected an unsigned or wrongly signed MarzPay callback', ['ip' => $request->ip()]);

            return response()->json(['ok' => false], 401);
        }

        $reference = $marzpay->referenceIn($request);
        $result = $marzpay->parseCallback($request);

        $payment = $reference === null ? null : Payment::query()->where('reference', $reference)->where('gateway', Gateway::MarzPay)->where('is_sandbox', false)->first();
        if ($payment !== null) {
            $payments->apply($payment, $result);

            return response()->json(['ok' => true]);
        }

        $payout = $reference === null ? null : Payout::query()->where('reference', $reference)->where('gateway', Gateway::MarzPay)->where('is_sandbox', false)->first();
        if ($payout !== null) {
            if ($result->outcome === CallbackResult::SUCCESSFUL) {
                $payouts->markPaid($payout, $result->providerReference, $result->payload);
            } elseif ($result->outcome === CallbackResult::FAILED && $payouts->tryFailed($payout, 'MarzPay could not deliver it.', $result->payload)) {
                SendPayout::dispatch($payout->id)->delay(now()->addMinutes(5));
            }

            return response()->json(['ok' => true]);
        }

        Log::warning('MarzPay callback for a reference we do not know', ['reference' => $reference]);

        return response()->json(['ok' => false], 404);
    }

    #[ExcludeRouteFromDocs]
    public function olycash(Request $request, string $paymentId, string $token, OlyCashGateway $olycash, PaymentService $payments): JsonResponse
    {
        $payment = Payment::query()->find($paymentId);
        if ($payment === null || $payment->gateway !== Gateway::OlyCash || $payment->is_sandbox || ! hash_equals($payment->callback_token, $token)) {
            Log::warning('Rejected an OlyCash callback', ['payment' => $paymentId, 'ip' => $request->ip()]);

            return response()->json(['ok' => false], 404);
        }

        $result = $olycash->parseCallback($request);
        if ($result->providerReference !== null && $payment->provider_reference !== null && $result->providerReference !== $payment->provider_reference) {
            Log::warning('OlyCash callback reference mismatch', ['payment' => $payment->id, 'expected' => $payment->provider_reference, 'received' => $result->providerReference]);

            return response()->json(['ok' => false], 409);
        }

        $payments->apply($payment, $result);

        // 200 once the callback is genuine, so OlyCash stops retrying.
        return response()->json(['ok' => true]);
    }
}
