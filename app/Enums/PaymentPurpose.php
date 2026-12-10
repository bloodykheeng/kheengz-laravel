<?php

namespace App\Enums;

/** What a payment pays for (D41): an order's online parts, or what a shop owes Kheengz (D14). */
enum PaymentPurpose: string
{
    case Order = 'Order';
    case Debt = 'Debt';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
