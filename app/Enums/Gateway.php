<?php

namespace App\Enums;

/**
 * Kheengz's payment gateways (D6, D15): its own MarzPay and OlyCash accounts. The buyer picks one for Mobile Money;
 * card goes through MarzPay. Stored as the string value, mirrored in the Next app's services/types/money.ts.
 */
enum Gateway: string
{
    case MarzPay = 'MarzPay';
    case OlyCash = 'OlyCash';

    public function takesCards(): bool
    {
        return $this === self::MarzPay;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
