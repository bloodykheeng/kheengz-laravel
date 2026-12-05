<?php

/**
 * A shop's look and homepage (D19, D38): colours buyers can read, logo and banner re-encoded, blocks kept to their
 * kind's rules, in the vendor's order. docs/storefront.md.
 */

use App\Enums\ShopStatus;
use App\Models\Product;
use App\Models\ShopHomeSection;
use App\Services\ShopHomepage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
});

it('falls back to the shop type\'s look, and keeps what the vendor picks', function () {
    [$shop] = signedInShopOwner(['shop_type' => 'Electronics & phones']);

    $this->getJson("/api/v1/shops/{$shop->id}/look")->assertOk()
        ->assertJsonPath('data.look.primary', '#2348D8')
        ->assertJsonPath('data.look.font_pair', 'Modern')
        ->assertJsonPath('data.chosen.brand_primary', null)
        ->assertJsonPath('data.defaults.accent', '#F7C531');

    $this->putJson("/api/v1/shops/{$shop->id}/look", ['brand_primary' => '#7a1f3d', 'font_pair' => 'Classic', 'corner_style' => 'Square', 'tagline' => '  Phones that last  '])
        ->assertOk()
        ->assertJsonPath('data.look.primary', '#7A1F3D')
        ->assertJsonPath('data.look.accent', '#F7C531')
        ->assertJsonPath('data.look.corner_style', 'Square')
        ->assertJsonPath('data.look.tagline', 'Phones that last')
        ->assertJsonPath('data.look.custom', true);

    // An emptied colour goes back to the default.
    $this->putJson("/api/v1/shops/{$shop->id}/look", ['brand_primary' => null])->assertOk()
        ->assertJsonPath('data.look.primary', '#2348D8')
        ->assertJsonPath('data.look.font_pair', 'Classic');
});

it('refuses a main colour too light to read on white, and a colour that is not a colour', function () {
    [$shop] = signedInShopOwner();

    $this->putJson("/api/v1/shops/{$shop->id}/look", ['brand_primary' => '#F7C531'])->assertUnprocessable()
        ->assertJsonPath('errors.brand_primary.0', 'That colour is too light to read on white (1.6 to 1; it needs 4.5). Pick a darker shade.');
    $this->putJson("/api/v1/shops/{$shop->id}/look", ['brand_accent' => 'yellow'])->assertUnprocessable()
        ->assertJsonValidationErrors('brand_accent');
    // The accent is never text on white, so a light one is fine.
    $this->putJson("/api/v1/shops/{$shop->id}/look", ['brand_accent' => '#F7C531'])->assertOk();
});

it('re-encodes a logo and a banner, replaces them and removes them with their files', function () {
    [$shop] = signedInShopOwner();
    $url = "/api/v1/shops/{$shop->id}/look";

    $this->post($url, ['_method' => 'PUT', 'logo' => UploadedFile::fake()->image('logo.png', 800, 800), 'banner' => UploadedFile::fake()->image('banner.jpg', 2400, 800)], ['Accept' => 'application/json'])->assertOk();
    $shop->refresh();
    expect($shop->logo_path)->toEndWith('.webp')
        ->and(getimagesizefromstring(Storage::disk('public')->get($shop->logo_path))[0])->toBe(512)
        ->and(getimagesizefromstring(Storage::disk('public')->get($shop->banner_path))[0])->toBe(1920)
        ->and(Storage::disk('public')->allFiles("shops/{$shop->id}/brand"))->toHaveCount(2);

    $oldLogo = $shop->logo_path;
    $this->post($url, ['_method' => 'PUT', 'logo' => UploadedFile::fake()->image('logo2.png', 300, 300), 'remove_banner' => '1'], ['Accept' => 'application/json'])->assertOk()
        ->assertJsonPath('data.look.banner_url', null);
    Storage::disk('public')->assertMissing($oldLogo);
    expect(Storage::disk('public')->allFiles("shops/{$shop->id}/brand"))->toHaveCount(1);

    $this->post($url, ['_method' => 'PUT', 'logo' => UploadedFile::fake()->image('tiny.png', 120, 120)], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonPath('errors.logo.0', 'That photo is too small (120 by 120). Use one at least 200 pixels on each side.');
});

it('keeps the look and the homepage to the people who run the shop', function () {
    [$shop] = signedInShopOwner();
    [$other] = signedInShopOwner();

    $this->getJson("/api/v1/shops/{$shop->id}/look")->assertForbidden();
    $this->putJson("/api/v1/shops/{$shop->id}/look", ['tagline' => 'Mine now'])->assertForbidden();
    $this->postJson("/api/v1/shops/{$shop->id}/home-sections", ['kind' => 'Our story', 'body' => 'Mine now'])->assertForbidden();
    $this->getJson("/api/v1/shops/{$other->id}/look")->assertOk();
});

it('adds, fills, moves and removes homepage blocks by their kind\'s rules', function () {
    [$shop, $owner] = signedInShopOwner();
    app(ShopHomepage::class)->ensureDefaults($shop, $owner);
    $url = "/api/v1/shops/{$shop->id}/home-sections";

    $this->postJson($url, ['kind' => 'Hero'])->assertUnprocessable()->assertJsonPath('errors.kind.0', 'The page already has a Hero block.');
    $this->postJson($url, ['kind' => 'Promo banner'])->assertUnprocessable()->assertJsonValidationErrors('title');
    $this->postJson($url, ['kind' => 'Our story'])->assertUnprocessable()->assertJsonPath('errors.body.0', 'Tell buyers your story in a few lines.');
    $this->postJson($url, ['kind' => 'Questions', 'items' => []])->assertUnprocessable()->assertJsonValidationErrors('items');
    $this->postJson($url, ['kind' => 'Products', 'product_source' => 'Section'])->assertUnprocessable()->assertJsonPath('errors.shop_section_id.0', 'Choose the section whose products it shows.');
    $this->postJson($url, ['kind' => 'Promo banner', 'title' => 'Sale', 'ends_at' => now()->subDay()->toISOString()])->assertUnprocessable()->assertJsonValidationErrors('ends_at');

    $mine = Product::factory()->create(['shop_id' => $shop->id]);
    $theirs = Product::factory()->create();
    $this->postJson($url, ['kind' => 'Products', 'product_source' => 'Chosen', 'product_ids' => [$theirs->id]])->assertUnprocessable()
        ->assertJsonPath('errors', ['product_ids.0' => ['One of the products is not in this shop.']]);

    $this->postJson($url, ['kind' => 'Questions', 'title' => 'Questions', 'items' => [['question' => 'Do you deliver?', 'answer' => 'Yes, by boda in Kampala.']]])->assertCreated()
        ->assertJsonPath('data.4.kind', 'Questions')
        ->assertJsonPath('data.4.items.0.answer', 'Yes, by boda in Kampala.');
    $chosen = $this->postJson($url, ['kind' => 'Products', 'title' => 'Our best', 'product_source' => 'Chosen', 'product_ids' => [$mine->id]])->assertCreated()
        ->assertJsonPath('data.5.products.0.id', $mine->id)
        ->json('data.5.id');

    // Up one: it swaps with the Questions block.
    $this->postJson("{$url}/{$chosen}/move", ['direction' => 'up'])->assertOk()
        ->assertJsonPath('data.4.id', $chosen)
        ->assertJsonPath('data.5.kind', 'Questions');

    // A new source drops the picks; a kind never changes.
    $this->putJson("{$url}/{$chosen}", ['product_source' => 'Newest', 'title' => ''])->assertOk()
        ->assertJsonPath('data.4.products', [])
        ->assertJsonPath('data.4.title', null);
    $this->putJson("{$url}/{$chosen}", ['kind' => 'Hero'])->assertUnprocessable()->assertJsonValidationErrors('kind');

    $this->deleteJson("{$url}/{$chosen}")->assertOk()->assertJsonCount(5, 'data');
    expect(ShopHomeSection::query()->whereKey($chosen)->exists())->toBeFalse();
});

it('changes only what is sent, so a block can be turned off without its form', function () {
    [$shop] = signedInShopOwner();
    $url = "/api/v1/shops/{$shop->id}/home-sections";
    $mine = Product::factory()->create(['shop_id' => $shop->id]);
    $endsAt = now()->addDays(3)->startOfMinute();

    $row = $this->postJson($url, ['kind' => 'Products', 'title' => 'Our best', 'product_source' => 'Chosen', 'product_ids' => [$mine->id]])->assertCreated()->json('data.0.id');
    $promo = $this->postJson($url, ['kind' => 'Promo banner', 'title' => 'Sale', 'ends_at' => $endsAt->toISOString()])->assertCreated()->json('data.1.id');
    $faq = $this->postJson($url, ['kind' => 'Questions', 'items' => [['question' => 'Do you deliver?', 'answer' => 'Yes.']]])->assertCreated()->json('data.2.id');

    $this->putJson("{$url}/{$row}", ['is_active' => false])->assertOk()
        ->assertJsonPath('data.0.is_active', false)
        ->assertJsonPath('data.0.title', 'Our best')
        ->assertJsonPath('data.0.products.0.id', $mine->id);
    $this->putJson("{$url}/{$promo}", ['is_active' => false])->assertOk();
    expect(ShopHomeSection::query()->findOrFail($promo)->ends_at?->equalTo($endsAt))->toBeTrue();

    // Sent empty is not left out: a promo needs its title, Questions their questions, Chosen its products.
    $this->putJson("{$url}/{$promo}", ['title' => ''])->assertUnprocessable()->assertJsonValidationErrors('title');
    $this->putJson("{$url}/{$faq}", ['items' => []])->assertUnprocessable()->assertJsonValidationErrors('items');
    $this->putJson("{$url}/{$row}", ['product_ids' => []])->assertUnprocessable()->assertJsonValidationErrors('product_ids');
});

it('stops at twelve blocks, and keeps another shop\'s blocks out of reach', function () {
    [$shop, $owner] = signedInShopOwner();
    app(ShopHomepage::class)->ensureDefaults($shop, $owner);
    foreach (range(1, ShopHomeSection::MAX_PER_SHOP - 4) as $i) {
        $shop->homeSections()->create(['kind' => 'Our story', 'body' => "Story {$i}"]);
    }
    $this->postJson("/api/v1/shops/{$shop->id}/home-sections", ['kind' => 'Our story', 'body' => 'One more'])->assertUnprocessable()
        ->assertJsonPath('errors.kind.0', 'A homepage holds 12 blocks. Remove one to add another.');

    [$other, $otherOwner] = signedInShopOwner();
    $this->actingAs($owner, 'sanctum');
    app(ShopHomepage::class)->ensureDefaults($other, $otherOwner);
    $foreign = $other->homeSections()->first();
    $this->deleteJson("/api/v1/shops/{$shop->id}/home-sections/{$foreign->id}")->assertNotFound();
});

it('lets the vendor edit the homepage while the shop is reviewed, not once it is closed', function () {
    [$shop] = signedInShopOwner(['status' => ShopStatus::PendingReview]);
    $this->postJson("/api/v1/shops/{$shop->id}/home-sections", ['kind' => 'WhatsApp'])->assertCreated();

    $shop->update(['status' => ShopStatus::Closed]);
    $this->postJson("/api/v1/shops/{$shop->id}/home-sections", ['kind' => 'Our story', 'body' => 'Back soon'])->assertForbidden();
});
