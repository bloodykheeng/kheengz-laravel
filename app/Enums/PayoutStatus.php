<?php

namespace App\Enums;

/**
 * Where a payout is (D22, D41): Queued (written, about to go), Sent (the gateway took it and will report), Paid (it
 * landed), Failed (it did not after three tries; the money is posted back to the shop's balance).
 */
enum PayoutStatus: string
{
    case Queued = 'Queued';
    case Sent = 'Sent';
    case Paid = 'Paid';
    case Failed = 'Failed';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
