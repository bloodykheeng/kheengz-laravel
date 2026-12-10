<?php

namespace App\Enums;

/**
 * How a shop order is paid (D34). Pay on delivery is cash or Mobile Money to the rider, or at the counter when
 * collected; Mobile Money and card are paid online through Kheengz's gateways (D41; docs/payments.md).
 */
enum PaymentMethod: string
{
    case OnDelivery = 'Pay on delivery';
    case MobileMoney = 'Mobile Money';
    case Card = 'Card';

    public function isOnline(): bool
    {
        return $this !== self::OnDelivery;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
