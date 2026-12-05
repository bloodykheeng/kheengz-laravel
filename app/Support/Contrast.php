<?php

namespace App\Support;

/**
 * WCAG contrast between two colours (https://www.w3.org/TR/WCAG21/#contrast-minimum), so no shop can pick a
 * brand colour buyers cannot read: the primary colour is text on white (prices, links) and the background of
 * white button text, so it must reach 4.5:1 against white. docs/storefront.md.
 */
final class Contrast
{
    public const MIN_TEXT = 4.5;

    /** The contrast ratio of two #RRGGBB colours, 1 to 21. */
    public static function ratio(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    public static function readableOnWhite(string $hex): bool
    {
        return self::ratio($hex, '#FFFFFF') >= self::MIN_TEXT;
    }

    private static function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        $channel = function (string $pair): float {
            $c = hexdec($pair) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel(substr($hex, 0, 2)) + 0.7152 * $channel(substr($hex, 2, 2)) + 0.0722 * $channel(substr($hex, 4, 2));
    }
}
