<?php

namespace App\Payments\Contracts;

use App\Models\Payment;
use App\Payments\Data\CallbackResult;
use App\Payments\Data\InitiationResult;
use App\Payments\PaymentGatewayException;
use Illuminate\Http\Request;

/**
 * A way of collecting money from a buyer (or a shop paying what it owes). Implementations only talk to their gateway
 * and translate its answers; they never change a payment themselves: App\Services\PaymentService does that.
 */
interface PaymentGateway
{
    /**
     * Ask the gateway to prompt the phone (or open its card page).
     *
     * @throws PaymentGatewayException when the gateway refused or could not be reached
     */
    public function initiate(Payment $payment): InitiationResult;

    /** Read the gateway's result callback into one shape. */
    public function parseCallback(Request $request): CallbackResult;
}
