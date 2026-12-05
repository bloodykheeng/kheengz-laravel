<?php

namespace App\Enums;

/**
 * The blocks a shop's homepage is made of (D19, D38). A fixed list in code, so no vendor can add code or
 * scripts: each kind has its own fields and its own look on the storefront. docs/storefront.md.
 *
 * Stored as the string value, mirrored in the Next app's services/types/storefront.ts.
 */
enum HomeSectionKind: string
{
    case Hero = 'Hero';
    case ShopSections = 'Shop sections';
    case Products = 'Products';
    case PromoBanner = 'Promo banner';
    case OurStory = 'Our story';
    case VisitUs = 'Visit us';
    case WhatsApp = 'WhatsApp';
    case Questions = 'Questions';

    /** Only one of these on a page: the hero opens it, the WhatsApp button floats. */
    public function onlyOne(): bool
    {
        return in_array($this, [self::Hero, self::WhatsApp, self::VisitUs], true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
