<?php

namespace App\Enums;

/**
 * Which products a homepage Products row shows: the newest on sale, one of the shop's sections, or products
 * the vendor picked. docs/storefront.md.
 *
 * Stored as the string value, mirrored in the Next app's services/types/storefront.ts.
 */
enum HomeProductSource: string
{
    case Newest = 'Newest';
    case Section = 'Section';
    case Chosen = 'Chosen';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
