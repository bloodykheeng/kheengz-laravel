<?php

namespace App\Enums;

/**
 * What kind of shop it is (D24). Each type brings its own layout, attributes, units and defaults
 * (docs/plan-shop-identity-and-marketing.md §2); new types are added here, in code, because each has
 * real behaviour.
 *
 * Stored as the string value, mirrored in the Next app's services/types/kheengz.ts.
 */
enum ShopType: string
{
    case HouseholdAndHome = 'Household & home';
    case ElectronicsAndPhones = 'Electronics & phones';
    case GroceriesAndFreshProduce = 'Groceries & fresh produce';
    case FashionAndBeauty = 'Fashion & beauty';
    case HardwareAndBuilding = 'Hardware & building';
    case General = 'General';

    /**
     * The units this kind of shop sells by, offered first on its product form (plan-shop-identity §2).
     * Names from the units table; the Admin keeps that list, so a name missing there is skipped.
     *
     * @return list<string>
     */
    public function suggestedUnits(): array
    {
        return match ($this) {
            self::HouseholdAndHome => ['piece', 'dozen', 'bale', 'set'],
            self::HardwareAndBuilding => ['piece', 'metre', 'bag', 'kg', 'roll', 'sheet'],
            self::GroceriesAndFreshProduce => ['kg', 'bunch', 'heap', 'tray', 'crate', 'piece'],
            self::FashionAndBeauty, self::ElectronicsAndPhones => ['piece', 'set'],
            self::General => ['piece', 'dozen', 'kg'],
        };
    }

    /**
     * The top categories this kind of shop sells in, offered first when it picks a product's category (D52): a
     * supermarket sees Groceries and Household before Phones. Names from the categories table; the Admin keeps that
     * tree, so a name missing there is skipped. General lists none: every category is equally likely.
     *
     * @return list<string>
     */
    public function categoryRoots(): array
    {
        return match ($this) {
            self::HouseholdAndHome => ['Household & kitchen', 'Babies & kids'],
            self::HardwareAndBuilding => ['Hardware & building'],
            self::GroceriesAndFreshProduce => ['Groceries & fresh food', 'Household & kitchen'],
            self::FashionAndBeauty => ['Fashion & beauty'],
            self::ElectronicsAndPhones => ['Electronics & phones'],
            self::General => [],
        };
    }

    /**
     * The colours a shop of this type starts with, until its vendor picks their own (plan-shop-identity §2,
     * design-direction: Royal, Cobalt Market, Busuuti, and the hardware and grocery palettes).
     *
     * @return array{primary: string, accent: string}
     */
    public function defaultPalette(): array
    {
        return match ($this) {
            self::HouseholdAndHome, self::General => ['primary' => '#0E5E45', 'accent' => '#D9A21B'],
            self::ElectronicsAndPhones => ['primary' => '#2348D8', 'accent' => '#F7C531'],
            self::FashionAndBeauty => ['primary' => '#B0175E', 'accent' => '#0F5C63'],
            self::HardwareAndBuilding => ['primary' => '#334155', 'accent' => '#EA580C'],
            self::GroceriesAndFreshProduce => ['primary' => '#2E7D32', 'accent' => '#E53935'],
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
