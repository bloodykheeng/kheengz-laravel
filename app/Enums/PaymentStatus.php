<?php

namespace App\Enums;

/** Where a payment attempt is (D41): waiting on the phone, paid, or not. docs/payments.md. */
enum PaymentStatus: string
{
    case Pending = 'Pending';
    case Successful = 'Successful';
    case Failed = 'Failed';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
