<?php

namespace App\Enums;

/**
 * How a shop order is paid (D34). Pay on delivery is cash or Mobile Money to the rider, or at the counter when
 * collected; Mobile Money and card are paid online through Kheengz's gateways (D41; docs/payments.md). Cash and Mobile
 * Money to the shop are for sales the shop records itself (D49): paid into the shop's hands, never through Kheengz.
 */
enum PaymentMethod: string
{
    case OnDelivery = 'Pay on delivery';
    case MobileMoney = 'Mobile Money';
    case Card = 'Card';
    case Cash = 'Cash';
    case ShopMobileMoney = 'Mobile Money to the shop';

    /** Paid through Kheengz's gateways (the money passes through Kheengz's accounts). */
    public function isOnline(): bool
    {
        return $this === self::MobileMoney || $this === self::Card;
    }

    /** The shop collects it itself: the commission is owed rather than taken from a payout (D14, D49). */
    public function isCollectedByShop(): bool
    {
        return ! $this->isOnline();
    }

    /** @return list<self> The ways a buyer pays at the marketplace's checkout. */
    public static function marketplace(): array
    {
        return [self::OnDelivery, self::MobileMoney, self::Card];
    }

    /** @return list<self> The ways a sale the shop records was or will be paid (D49). */
    public static function recorded(): array
    {
        return [self::OnDelivery, self::Cash, self::ShopMobileMoney];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
