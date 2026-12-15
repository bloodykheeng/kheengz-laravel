<?php

/**
 * A shop's sections inside each other (D53): Audio › Earphones › Wireless, as deep as config/catalogue.php allows, a
 * name once among the sections beside it, and a section's page, filter and menu count holding what is in the sections
 * inside it.
 */

use App\Models\ShopSection;

it('puts sections inside each other, with their paths, in menu order', function () {
    [$shop] = signedInShopOwner();
    $url = "/api/v1/shops/{$shop->id}/sections";

    $audio = $this->postJson($url, ['name' => 'Audio'])->assertCreated()->json('data');
    $earphones = $this->postJson($url, ['name' => 'Earphones', 'parent_id' => $audio['id']])->assertCreated()
        ->assertJsonPath('data.parent_id', $audio['id'])->assertJsonPath('data.path', 'Audio › Earphones')->json('data');
    $this->postJson($url, ['name' => 'Wireless', 'parent_id' => $earphones['id']])->assertCreated()->assertJsonPath('data.path', 'Audio › Earphones › Wireless');
    $this->postJson($url, ['name' => 'Power'])->assertCreated();

    // Each section followed by the ones inside it.
    $this->getJson($url)->assertOk()->assertJsonPath('data.*.path', ['Audio', 'Audio › Earphones', 'Audio › Earphones › Wireless', 'Power']);
});

it('keeps a name once among the sections beside it, and gives a repeated one its parent in the address', function () {
    [$shop] = signedInShopOwner();
    $url = "/api/v1/shops/{$shop->id}/sections";
    $women = $this->postJson($url, ['name' => 'Women'])->json('data');
    $men = $this->postJson($url, ['name' => 'Men'])->json('data');

    $this->postJson($url, ['name' => 'Clothing', 'parent_id' => $women['id']])->assertCreated()->assertJsonPath('data.slug', 'clothing');
    $this->postJson($url, ['name' => 'Clothing', 'parent_id' => $men['id']])->assertCreated()->assertJsonPath('data.slug', 'men-clothing');
    $this->postJson($url, ['name' => 'clothing', 'parent_id' => $men['id']])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson($url, ['name' => 'women'])->assertUnprocessable()->assertJsonValidationErrors('name');
});

it('never puts a section inside itself, stops at the configured depth, and keeps a section with sections inside', function () {
    config(['catalogue.max_section_depth' => 3]);
    [$shop] = signedInShopOwner();
    $url = "/api/v1/shops/{$shop->id}/sections";
    $a = $this->postJson($url, ['name' => 'Audio'])->json('data');
    $b = $this->postJson($url, ['name' => 'Earphones', 'parent_id' => $a['id']])->json('data');
    $c = $this->postJson($url, ['name' => 'Wireless', 'parent_id' => $b['id']])->json('data');

    $this->putJson("{$url}/{$a['id']}", ['parent_id' => $c['id']])->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    $this->postJson($url, ['name' => 'Fourth', 'parent_id' => $c['id']])->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    // Earphones (with Wireless inside) under a new second-level section would make four levels.
    $other = $this->postJson($url, ['name' => 'Power'])->json('data');
    $inside = $this->postJson($url, ['name' => 'Banks', 'parent_id' => $other['id']])->json('data');
    $this->putJson("{$url}/{$b['id']}", ['parent_id' => $inside['id']])->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    // Moved to the top level, it is last there.
    $this->putJson("{$url}/{$b['id']}", ['parent_id' => null])->assertOk()->assertJsonPath('data.path', 'Earphones');
    expect(ShopSection::query()->find($b['id'])->sort_order)->toBeGreaterThan(ShopSection::query()->find($other['id'])->sort_order);

    // Raised, the same tree takes a fourth level.
    config(['catalogue.max_section_depth' => 4]);
    $this->postJson($url, ['name' => 'Fourth', 'parent_id' => $c['id']])->assertCreated();

    $this->deleteJson("{$url}/{$b['id']}")->assertUnprocessable();
    $this->getJson("/api/v1/shops/{$shop->id}/sections")->assertJsonCount(6, 'data');
});

it('shows what is in the sections inside a section, on its page, in the filter and in the menu count', function () {
    ['shop' => $shop, 'owner' => $owner, 'fx' => $fx] = openShop();
    $audio = $shop->sections()->create(['name' => 'Audio', 'slug' => 'audio']);
    $earphones = $shop->sections()->create(['name' => 'Earphones', 'slug' => 'earphones', 'parent_id' => $audio->id]);
    $wireless = $shop->sections()->create(['name' => 'Wireless', 'slug' => 'wireless', 'parent_id' => $earphones->id]);
    $speaker = listedProduct($shop, $fx['basins']->id, $fx['piece']->id, ['name' => 'Speaker']);
    $buds = listedProduct($shop, $fx['basins']->id, $fx['piece']->id, ['name' => 'Buds']);
    listedProduct($shop, $fx['basins']->id, $fx['piece']->id, ['name' => 'Elsewhere']);
    $speaker->sections()->attach($audio->id);
    $buds->sections()->attach([$wireless->id, $audio->id]);

    $this->getJson('/api/v1/public/shops/homenest/products?section=audio')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/public/shops/homenest/products?section=earphones')->assertOk()->assertJsonPath('data.0.name', 'Buds')->assertJsonCount(1, 'data');

    $menu = collect($this->getJson('/api/v1/public/shops/homenest')->json('data.sections'))->keyBy('slug');
    expect($menu['audio']['products_count'])->toBe(2)
        ->and($menu['earphones']['parent_slug'])->toBe('audio')
        ->and($menu['wireless']['parent_slug'])->toBe('earphones')
        ->and($menu['earphones']['products_count'])->toBe(1);

    // A section turned off hides the sections inside it from the menu.
    $earphones->update(['is_active' => false]);
    expect(collect($this->getJson('/api/v1/public/shops/homenest')->json('data.sections'))->pluck('slug')->all())->toBe(['audio']);

    $this->actingAs($owner, 'sanctum');
    $this->getJson("/api/v1/shops/{$shop->id}/products?filter[section_id]={$audio->id}")->assertOk()->assertJsonCount(2, 'data');
});
