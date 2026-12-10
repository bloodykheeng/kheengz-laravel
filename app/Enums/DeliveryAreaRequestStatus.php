<?php

namespace App\Enums;

/**
 * Where a shop's request for a missing place stands (D42). Added: the Admin made it, or pointed to one that
 * already fits. Declined: with the Admin's reason. docs/orders.md.
 *
 * Stored as the string value, mirrored in the Next app's services/types/orders.ts.
 */
enum DeliveryAreaRequestStatus: string
{
    case Pending = 'Pending';
    case Added = 'Added';
    case Declined = 'Declined';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
