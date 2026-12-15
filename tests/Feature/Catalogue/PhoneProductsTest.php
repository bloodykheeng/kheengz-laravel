<?php

/**
 * Products made and edited on the phone app, offline too (plan-mobile-app.md step 3): the product form's lists kept
 * on the phone, a product made offline saved once however often it is sent, and every field the form edits in the
 * product the phone downloads.
 */

use App\Enums\ShopType;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;

/** @return array<string, mixed> */
function phoneBasin(array $fx, array $overrides = []): array
{
    return [
        'name' => 'Round Basin',
        'category_id' => $fx['basins']->id,
        'description' => 'Strong plastic basin.',
        'attributes' => [['attribute_id' => $fx['capacity']->id, 'number' => 20]],
        'options' => [['name' => 'Colour', 'values' => ['Red', 'Blue']]],
        'variants' => [
            ['option_values' => ['Red'], 'unit_id' => $fx['piece']->id, 'price' => 6000, 'sku' => 'RB-R', 'low_stock_at' => 5, 'price_breaks' => [['min_quantity' => 12, 'unit_price' => 5500]]],
            ['option_values' => ['Blue'], 'unit_id' => $fx['piece']->id, 'price' => 6000],
        ],
        ...$overrides,
    ];
}

it('gives the phone the product form lists: categories with paths and details, units, shops with sections and places', function () {
    [$shop] = signedInShopOwner();
    $fx = catalogueFixture();
    $shop->locations()->create(['name' => 'Main shop', 'address' => 'Plot 12', 'area' => 'Kikuubo', 'is_default' => true]);
    $shop->sections()->create(['name' => 'Basins', 'slug' => 'basins']);

    $response = $this->getJson('/api/v1/app/catalogue')->assertOk();

    $basins = collect($response->json('categories'))->firstWhere('id', $fx['basins']->id);
    expect($basins['path'])->toBe('Household › Kitchen › Basins')
        ->and($basins['attributes'])->toBe([['id' => $fx['capacity']->id, 'is_required' => true]])
        ->and(collect($response->json('attributes'))->firstWhere('id', $fx['colour']->id)['options'])->toHaveCount(3)
        ->and(collect($response->json('units'))->pluck('name')->all())->toContain('piece', 'kg')
        ->and($response->json('shops.0.id'))->toBe($shop->id)
        ->and($response->json('shops.0.sections.0.name'))->toBe('Basins')
        ->and($response->json('shops.0.locations.0.is_default'))->toBeTrue();
});

it('offers each shop the top categories of its type first', function () {
    [$shop] = signedInShopOwner(['shop_type' => ShopType::GroceriesAndFreshProduce]);
    $groceries = Category::factory()->create(['name' => 'Groceries & fresh food', 'slug' => 'groceries']);
    $household = Category::factory()->create(['name' => 'Household & kitchen', 'slug' => 'household-kitchen']);
    Category::factory()->create(['name' => 'Electronics & phones', 'slug' => 'electronics']);

    $this->getJson('/api/v1/app/catalogue')->assertOk()->assertJsonPath('shops.0.category_ids', [$groceries->id, $household->id]);

    $shop->update(['shop_type' => ShopType::General]);
    $this->getJson('/api/v1/app/catalogue')->assertOk()->assertJsonPath('shops.0.category_ids', []);
});

it('refuses the product form lists to someone who runs no shop', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->actingAs(User::factory()->create(['status' => 'Active']), 'sanctum');

    $this->getJson('/api/v1/app/catalogue')->assertForbidden();
});

it('saves a product made on the phone once, with the phone id, however often it is sent', function () {
    [$shop] = signedInShopOwner();
    $fx = catalogueFixture();
    $id = (string) Str::ulid();

    $this->postJson("/api/v1/shops/{$shop->id}/products", phoneBasin($fx, ['id' => $id]))->assertCreated()->assertJsonPath('data.id', $id);
    $this->postJson("/api/v1/shops/{$shop->id}/products", phoneBasin($fx, ['id' => $id, 'name' => 'Sent again']))->assertOk()->assertJsonPath('message', 'Already saved.');

    expect(Product::query()->count())->toBe(1)
        ->and(Product::query()->sole()->name)->toBe('Round Basin');

    // An edit made offline before the product reached Kheengz carries no variant ids: matched by their values.
    $variantIds = Product::query()->sole()->variants()->orderBy('position')->pluck('id')->all();
    $this->putJson("/api/v1/products/{$id}", phoneBasin($fx, ['name' => 'Round Basin 20 L']))->assertOk();
    expect(Product::query()->sole()->variants()->orderBy('position')->pluck('id')->all())->toBe($variantIds);
});

it('will not let a phone id of another shop be taken', function () {
    [$shop] = signedInShopOwner();
    $fx = catalogueFixture();
    $other = Product::factory()->create(['category_id' => $fx['basins']->id]);

    $this->postJson("/api/v1/shops/{$shop->id}/products", phoneBasin($fx, ['id' => $other->id]))->assertConflict();
});

it('sends the phone every field the product form edits', function () {
    [$shop] = signedInShopOwner();
    $fx = catalogueFixture();
    $section = $shop->sections()->create(['name' => 'Basins', 'slug' => 'basins']);
    $id = $this->postJson("/api/v1/shops/{$shop->id}/products", phoneBasin($fx, ['section_ids' => [$section->id], 'collect_only' => true]))->json('data.id');

    $row = collect($this->getJson('/api/v1/sync/products')->assertOk()->json('data'))->firstWhere('id', $id);

    expect($row['category'])->toBe(['id' => $fx['basins']->id, 'name' => 'Basins'])
        ->and($row['description'])->toBe('Strong plastic basin.')
        ->and($row['collect_only'])->toBeTrue()
        ->and($row['section_ids'])->toBe([$section->id])
        ->and($row['attributes'][0])->toMatchArray(['attribute_id' => $fx['capacity']->id, 'number' => '20'])
        ->and($row['options'])->toBe([['name' => 'Colour', 'values' => ['Red', 'Blue']]])
        ->and($row['variants'][0])->toMatchArray(['option_values' => ['Red'], 'sku' => 'RB-R', 'unit_id' => $fx['piece']->id, 'is_active' => true, 'compare_at_price' => null]);
});
