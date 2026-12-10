<?php

namespace App\Payments\Data;

/**
 * A gateway's result, translated. `outcome` is `successful`, `failed` or `pending` (an interim notice that changes
 * nothing). `fee` is the gateway's own charge when its answer carries one (MarzPay's `charge`).
 */
final readonly class CallbackResult
{
    public const SUCCESSFUL = 'successful';

    public const FAILED = 'failed';

    public const PENDING = 'pending';

    /** @param  array<string, mixed>  $payload */
    public function __construct(
        public string $outcome,
        public ?string $providerReference = null,
        public ?string $providerCode = null,
        public ?string $failureReason = null,
        public array $payload = [],
        public ?int $fee = null,
    ) {}

    public function isFinal(): bool
    {
        return $this->outcome !== self::PENDING;
    }
}
