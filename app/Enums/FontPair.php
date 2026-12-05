<?php

namespace App\Enums;

/**
 * The font pairs a shop can pick (D19, D38): a heading face and a body face, loaded once by the storefront.
 * A short list on purpose: every pair is legible on a phone at small sizes. docs/storefront.md.
 *
 * Stored as the string value, mirrored in the Next app's services/types/storefront.ts.
 */
enum FontPair: string
{
    case Modern = 'Modern';
    case Classic = 'Classic';
    case Friendly = 'Friendly';
    case Bold = 'Bold';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
