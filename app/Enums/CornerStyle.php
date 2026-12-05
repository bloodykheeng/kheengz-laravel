<?php

namespace App\Enums;

/**
 * How round a shop's cards, buttons and photos are (D19, D38). docs/storefront.md.
 *
 * Stored as the string value, mirrored in the Next app's services/types/storefront.ts.
 */
enum CornerStyle: string
{
    case Rounded = 'Rounded';
    case Soft = 'Soft';
    case Square = 'Square';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
