<?php

namespace App\Payments\Contracts;

use App\Models\Payout;
use App\Payments\Data\PayoutResult;
use App\Payments\GatewayUnavailable;

/** A wallet that can send a shop its money. Only App\Services\Payouts calls it, once per claimed attempt. */
interface SendsPayouts
{
    /**
     * Send it. A refusal (a wrong number, not enough in the wallet) comes back as a Failed result.
     *
     * @throws GatewayUnavailable when the wallet could not be reached or is not set up
     */
    public function sendPayout(Payout $payout): PayoutResult;
}
