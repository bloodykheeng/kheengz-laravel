<?php

namespace App\Enums;

/** How a shop order reaches the buyer (D7, D40): the shop's rider brings it, or the buyer collects it from the shop. */
enum Fulfilment: string
{
    case Delivery = 'Delivery';
    case Collect = 'Collect';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
