<?php

namespace App\Payments\Data;

use App\Enums\PayoutStatus;

/**
 * What a wallet said when asked to pay a shop: Sent (its result comes by callback), Paid (done at once, as OlyCash's
 * Mobile Money payout and the sandbox answer) or Failed (refused, with why).
 */
final readonly class PayoutResult
{
    /** @param  array<string, mixed>  $payload */
    public function __construct(
        public PayoutStatus $status,
        public ?string $providerReference = null,
        public ?string $failureReason = null,
        public array $payload = [],
    ) {}
}
