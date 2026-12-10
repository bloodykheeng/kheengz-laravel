<?php

namespace App\Jobs;

use App\Models\Payment;
use App\Payments\Data\CallbackResult;
use App\Services\PaymentService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The sandbox phone answering on its own: approves a prompt nobody answered on screen. Harmless when someone did,
 * because PaymentService leaves a payment that is no longer Pending as it is.
 */
class SimulateSandboxPayment implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $paymentId,
        public readonly string $outcome = 'approve',
    ) {}

    public function handle(PaymentService $payments): void
    {
        $payment = Payment::query()->find($this->paymentId);
        if ($payment === null || ! $payment->isPending() || ! $payment->is_sandbox) {
            return;
        }

        $approved = $this->outcome === 'approve';
        $payments->apply($payment, new CallbackResult(
            outcome: $approved ? CallbackResult::SUCCESSFUL : CallbackResult::FAILED,
            providerCode: $approved ? 'SANDBOX-AUTO' : 'SANDBOX-DECLINED',
            failureReason: $approved ? null : 'The payment was declined on the phone.',
            payload: ['outcome' => $this->outcome, 'auto' => true],
        ));
    }
}
