<?php

use App\Enums\AttributeInputType;
use App\Models\Buyer;
use App\Models\Category;
use App\Models\DeliveryArea;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vendor;
use App\Services\BuyerPhone;
use App\Services\ShopHomepage;
use App\Services\StockLedger;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
| Every Feature test runs on a fresh database (RefreshDatabase) through Laravel's TestCase.
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * A signed-in Admin, holding every permission.
 *
 * The real `RolesAndPermissionsSeeder` runs rather than a hand-written list, so a permission
 * renamed there without the matching `can:` on the route shows up here as a 403 instead of
 * passing against a stale fixture. Sanctum's `actingAs` is used rather than a real token:
 * these tests are about what the endpoints return, not how the token is minted.
 */
function actingAsAdmin(): User
{
    return actingAsRole('Admin');
}

/**
 * A signed-in user holding one role (Admin, Staff or Vendor), with the real seeder behind it.
 */
function actingAsRole(string $role): User
{
    // Through the test helper, not `new ...->run()`: the seeder reports progress on
    // `$this->command`, which only Artisan sets. Idempotent, so calling it again costs nothing.
    test()->seed(RolesAndPermissionsSeeder::class);

    $user = User::factory()->create();
    $user->assignRole($role);

    test()->actingAs($user, 'sanctum');

    return $user;
}

/**
 * A signed-in Owner of an Approved vendor, with one shop (a Draft unless `$shop` says otherwise).
 *
 * @param  array<string, mixed>  $shop
 * @return array{0: Shop, 1: User}
 */
function signedInShopOwner(array $shop = []): array
{
    test()->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create(['status' => 'Active']);
    $vendor = Vendor::factory()->approved()->ownedBy($owner)->create();
    $model = Shop::factory()->for($vendor)->create($shop);

    test()->actingAs($owner, 'sanctum');

    return [$model, $owner];
}

/**
 * A small slice of the catalogue: Household (Colour) > Kitchen > Basins (Capacity, required), and the
 * units piece (whole) and kg (decimals).
 *
 * @return array{household: Category, basins: Category, colour: ProductAttribute, capacity: ProductAttribute, piece: Unit, kg: Unit}
 */
function catalogueFixture(): array
{
    $colour = ProductAttribute::query()->create(['name' => 'Colour', 'input_type' => AttributeInputType::List]);
    foreach (['Red', 'Blue', 'Green'] as $i => $value) {
        $colour->options()->create(['value' => $value, 'position' => $i]);
    }
    $capacity = ProductAttribute::query()->create(['name' => 'Capacity', 'input_type' => AttributeInputType::Number, 'unit' => 'L']);

    $household = Category::factory()->create(['name' => 'Household', 'slug' => 'household']);
    $household->productAttributes()->attach($colour->id, ['position' => 0, 'is_required' => false]);
    $kitchen = Category::factory()->under($household)->create(['name' => 'Kitchen', 'slug' => 'kitchen']);
    $basins = Category::factory()->under($kitchen)->create(['name' => 'Basins', 'slug' => 'basins']);
    $basins->productAttributes()->attach($capacity->id, ['position' => 0, 'is_required' => true]);

    return [
        'household' => $household,
        'basins' => $basins,
        'colour' => $colour,
        'capacity' => $capacity,
        'piece' => Unit::query()->create(['name' => 'piece', 'plural' => 'pieces', 'allows_decimals' => false]),
        'kg' => Unit::query()->create(['name' => 'kg', 'plural' => 'kg', 'allows_decimals' => true]),
    ];
}

/**
 * An open shop of an approved vendor, with the catalogue fixture and one location.
 *
 * @return array{shop: Shop, owner: User, location: Location, fx: array<string, mixed>}
 */
function openShop(array $attributes = []): array
{
    test()->seed(RolesAndPermissionsSeeder::class);
    $owner = User::factory()->create();
    $vendor = Vendor::factory()->approved()->ownedBy($owner)->create();
    $shop = Shop::factory()->for($vendor)->active()->create(['slug' => 'homenest', 'name' => 'Home Nest', ...$attributes]);
    $location = $shop->locations()->create(['name' => 'Main shop', 'address' => 'Plot 12', 'area' => 'Kikuubo', 'is_default' => true]);
    app(ShopHomepage::class)->ensureDefaults($shop, $owner);

    return ['shop' => $shop, 'owner' => $owner, 'location' => $location, 'fx' => catalogueFixture()];
}

function listedProduct(Shop $shop, string $categoryId, string $unitId, array $attributes = [], int $price = 5000): Product
{
    $product = Product::factory()->onSale()->create(['shop_id' => $shop->id, 'category_id' => $categoryId, ...$attributes]);
    ProductVariant::query()->create(['product_id' => $product->id, 'unit_id' => $unitId, 'price' => $price, 'track_stock' => false]);

    return $product;
}

/**
 * A product on sale with one counted variant and `$onHand` pieces at the location (docs/stock.md).
 */
function stockedProduct(Shop $shop, Location $location, array $fx, string $name = 'Round Basin', int $price = 5000, string $onHand = '10', array $attributes = []): ProductVariant
{
    $product = Product::factory()->onSale()->create(['shop_id' => $shop->id, 'category_id' => $fx['basins']->id, 'name' => $name, ...$attributes]);
    $variant = ProductVariant::query()->create(['product_id' => $product->id, 'unit_id' => $fx['piece']->id, 'price' => $price, 'track_stock' => true]);
    if ((float) $onHand > 0) {
        app(StockLedger::class)->receive($variant, $location, $onHand, 'Opening stock', $shop->vendor->members()->firstOrFail());
    }

    return $variant->refresh();
}

/** A place on the list (D42), inside `$parent` (a country without one); the same one if it is there already. */
function place(string $name, string $level, ?DeliveryArea $parent = null, bool $active = true): DeliveryArea
{
    return DeliveryArea::query()->firstOrCreate(['parent_id' => $parent?->id, 'name' => $name], ['level' => $level, 'is_active' => $active]);
}

/**
 * Uganda > Kampala > Ntinda, and the shop delivering to Ntinda (fee 5,000; pay on delivery up to `$podUpTo`).
 *
 * @return array{region: DeliveryArea, area: DeliveryArea}
 */
function servedArea(Shop $shop, int $fee = 5000, bool $pod = true, ?int $podUpTo = null, string $name = 'Ntinda'): array
{
    $region = place('Kampala', 'District', place('Uganda', 'Country'));
    $area = place($name, 'Parish', $region);
    $shop->deliveryAreas()->create(['delivery_area_id' => $area->id, 'fee' => $fee, 'usual_time' => 'Same day', 'allows_pay_on_delivery' => $pod, 'pay_on_delivery_up_to' => $podUpTo]);

    return ['region' => $region, 'area' => $area];
}

/** A buyer who confirmed their phone, and the token their browser keeps (D40). */
function buyerToken(string $phone = '256772123456'): string
{
    $buyer = Buyer::query()->firstOrCreate(['phone' => $phone], ['phone_confirmed_at' => now()]);

    return app(BuyerPhone::class)->issue($buyer);
}
