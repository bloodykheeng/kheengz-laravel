<?php

namespace App\Payments\Contracts;

use App\Models\Payment;
use App\Payments\Data\CallbackResult;

/**
 * A gateway that can be asked what became of a payment whose callback never came. Like the callback, the answer
 * only goes through PaymentService.
 */
interface ChecksPaymentStatus
{
    /** The gateway's view, or null when it cannot tell (not found, unreachable, an answer we do not recognise). */
    public function checkStatus(Payment $payment): ?CallbackResult;
}
