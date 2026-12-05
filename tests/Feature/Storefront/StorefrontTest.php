<?php

/**
 * The public storefront (D19, D32, D38): no account, only what is on sale of shops that are selling, stock told as
 * a state not a count, filters counted within each other. docs/storefront.md.
 */

use App\Enums\ShopStatus;
use App\Enums\VendorStatus;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ShopHomepage;
use App\Services\StockLedger;
use Database\Seeders\RolesAndPermissionsSeeder;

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

it('shows an open shop\'s page and only its products on sale', function () {
    ['shop' => $shop, 'fx' => $fx] = openShop();
    $basin = listedProduct($shop, $fx['basins']->id, $fx['piece']->id, ['name' => 'Round Basin']);
    Product::factory()->create(['shop_id' => $shop->id, 'category_id' => $fx['basins']->id, 'name' => 'Draft Basin']);
    $blocked = listedProduct($shop, $fx['basins']->id, $fx['piece']->id, ['name' => 'Blocked Basin']);
    $blocked->update(['blocked_at' => now(), 'blocked_reason' => 'Fake brand']);

    $this->getJson('/api/v1/public/shops/homenest')->assertOk()
        ->assertJsonPath('data.name', 'Home Nest')
        ->assertJsonPath('data.look.primary', '#0E5E45')
        ->assertJsonPath('data.home.*.kind', ['Hero', 'Shop sections', 'Products', 'Visit us'])
        ->assertJsonPath('data.home.2.products.*.name', ['Round Basin'])
        ->assertJsonPath('data.locations.0.area', 'Kikuubo');

    $this->getJson('/api/v1/public/shops/homenest/products')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.price', 5000);
    $this->getJson("/api/v1/public/shops/homenest/products/{$basin->slug}")->assertOk()
        ->assertJsonPath('data.name', 'Round Basin')
        ->assertJsonPath('data.category.path', 'Household › Kitchen › Basins');
    $this->getJson("/api/v1/public/shops/homenest/products/{$blocked->slug}")->assertNotFound();
});

it('hides shops that are not selling, and lets their vendor preview them', function () {
    ['shop' => $shop, 'owner' => $owner, 'fx' => $fx] = openShop(['status' => ShopStatus::PendingReview]);
    listedProduct($shop, $fx['basins']->id, $fx['piece']->id, ['name' => 'Round Basin']);

    $this->getJson('/api/v1/public/shops/homenest')->assertNotFound();
    $this->getJson('/api/v1/public/search?q=basin')->assertOk()->assertJsonPath('meta.total', 0);

    $this->actingAs($owner, 'sanctum')->getJson("/api/v1/shops/{$shop->id}/storefront")->assertOk()
        ->assertJsonPath('data.home.2.products.0.name', 'Round Basin');

    $shop->update(['status' => ShopStatus::Active]);
    $shop->vendor->update(['status' => VendorStatus::Suspended]);
    $this->getJson('/api/v1/public/shops/homenest')->assertNotFound();
});

it('tells buyers in stock, few left or sold out, never the count unless it is low', function () {
    ['shop' => $shop, 'owner' => $owner, 'location' => $location, 'fx' => $fx] = openShop();
    $product = Product::factory()->onSale()->create(['shop_id' => $shop->id, 'category_id' => $fx['basins']->id]);
    $plenty = ProductVariant::query()->create(['product_id' => $product->id, 'unit_id' => $fx['piece']->id, 'price' => 5000, 'low_stock_at' => 3]);
    $few = ProductVariant::query()->create(['product_id' => $product->id, 'unit_id' => $fx['piece']->id, 'price' => 6000, 'low_stock_at' => 3, 'position' => 1]);
    ProductVariant::query()->create(['product_id' => $product->id, 'unit_id' => $fx['piece']->id, 'price' => 7000, 'position' => 2]);
    $ledger = app(StockLedger::class);
    $ledger->receive($plenty, $location, '20', null, $owner);
    $ledger->receive($few, $location, '2', null, $owner);

    $this->getJson("/api/v1/public/shops/homenest/products/{$product->slug}")->assertOk()
        ->assertJsonPath('data.variants.0.stock', ['state' => 'In stock', 'left' => null])
        ->assertJsonPath('data.variants.1.stock', ['state' => 'Few left', 'left' => 2])
        ->assertJsonPath('data.variants.2.stock', ['state' => 'Sold out', 'left' => 0]);

    // A card is in stock while any of it is.
    $this->getJson('/api/v1/public/shops/homenest/products')->assertJsonPath('data.0.in_stock', true);
});

it('narrows a category by its filters, counting each choice within the others', function () {
    ['shop' => $shop, 'fx' => $fx] = openShop();
    [$red, $blue] = [$fx['colour']->options[0], $fx['colour']->options[1]];
    foreach ([['Red Basin', $red, 4000], ['Blue Basin', $blue, 6000], ['Plain Basin', null, 5000]] as [$name, $option, $price]) {
        $product = listedProduct($shop, $fx['basins']->id, $fx['piece']->id, ['name' => $name], $price);
        if ($option) {
            $product->attributeValues()->create(['product_attribute_id' => $fx['colour']->id, 'product_attribute_option_id' => $option->id]);
        }
    }

    $this->getJson('/api/v1/public/categories/household/products?sort=price_asc')->assertOk()
        ->assertJsonPath('category.children.*.slug', ['kitchen'])
        ->assertJsonPath('data.*.name', ['Red Basin', 'Plain Basin', 'Blue Basin'])
        ->assertJsonPath('facets.0.name', 'Colour')
        ->assertJsonPath('facets.0.choices.*.count', [1, 1]);

    $this->getJson("/api/v1/public/categories/household/products?filter[{$fx['colour']->id}]={$red->id}")->assertOk()
        ->assertJsonPath('data.*.name', ['Red Basin'])
        ->assertJsonPath('facets.0.choices.0.chosen', true)
        ->assertJsonPath('facets.0.choices.1.count', 1);

    $this->getJson("/api/v1/public/categories/household/products?filter[{$fx['colour']->id}]={$red->id},{$blue->id}")
        ->assertJsonPath('meta.total', 2);
    $this->getJson('/api/v1/public/categories/basins/products?filter[not-an-attribute]=x')->assertJsonPath('meta.total', 3);
});

it('searches products, shops and categories, with wildcards taken as text', function () {
    ['shop' => $shop, 'fx' => $fx] = openShop();
    listedProduct($shop, $fx['basins']->id, $fx['piece']->id, ['name' => 'Round Basin']);
    listedProduct($shop, $fx['household']->id, $fx['piece']->id, ['name' => '100% Cotton Towel', 'slug' => 'towel']);

    $this->getJson('/api/v1/public/search?q=basin')->assertJsonPath('data.*.name', ['Round Basin']);
    $this->getJson('/api/v1/public/search?q=home+nest')->assertJsonPath('meta.total', 2);
    $this->getJson('/api/v1/public/search?q=100%25')->assertJsonPath('data.*.name', ['100% Cotton Towel']);
    $this->getJson('/api/v1/public/search?q=%25%25')->assertJsonPath('meta.total', 0);
    $this->getJson('/api/v1/public/search?q=a')->assertUnprocessable()->assertJsonPath('errors.q.0', 'Type at least 2 letters.');
});

it('opens the marketplace with its categories, what is new and the shops selling', function () {
    ['shop' => $shop, 'fx' => $fx] = openShop();
    listedProduct($shop, $fx['basins']->id, $fx['piece']->id, ['name' => 'Round Basin']);
    Shop::factory()->create(['name' => 'Not yet open']);

    $this->getJson('/api/v1/public/home')->assertOk()
        ->assertJsonPath('data.categories.0.slug', 'household')
        ->assertJsonPath('data.categories.0.products_count', 1)
        ->assertJsonPath('data.new_in.0.name', 'Round Basin')
        ->assertJsonPath('data.shops.*.name', ['Home Nest']);
});
