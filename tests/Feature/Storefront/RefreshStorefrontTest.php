<?php

/**
 * A change buyers see refreshes the web app's cached storefront pages at once (docs/storefront.md, "Fresh after a
 * change"): the shop's own pages and the marketplace's, or every page for a catalogue-wide change.
 */

use App\Jobs\RefreshStorefront;
use App\Models\Concerns\RefreshesStorefront;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Services\StockLedger;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

it('refreshes a shop when one of its products, prices or stock changes', function () {
    ['shop' => $shop, 'owner' => $owner, 'location' => $location, 'fx' => $fx] = openShop();
    $product = listedProduct($shop, $fx['basins']->id, $fx['piece']->id, ['name' => 'Round Basin']);
    $variant = $product->variants()->firstOrFail();
    $variant->update(['track_stock' => true]);

    Queue::fake();
    $product->update(['name' => 'Round Basin 20 L']);
    $variant->priceBreaks()->create(['min_quantity' => 12, 'unit_price' => 4500]);
    app(StockLedger::class)->receive($variant, $location, '10', null, $owner);

    Queue::assertPushed(RefreshStorefront::class, fn (RefreshStorefront $job) => $job->shopId === $shop->id);
    Queue::assertNotPushed(RefreshStorefront::class, fn (RefreshStorefront $job) => $job->shopId !== $shop->id);
    expect((new RefreshStorefront($shop->id))->tags())->toBe(['market', 'shop:homenest']);
});

it('refreshes every page for a catalogue change, and the old address of a renamed shop', function () {
    ['shop' => $shop, 'fx' => $fx] = openShop();

    Queue::fake();
    $fx['basins']->update(['name' => 'Wash basins']);
    Queue::assertPushed(RefreshStorefront::class, fn (RefreshStorefront $job) => $job->tags() === ['storefront']);

    $shop->update(['slug' => 'home-nest']);
    Queue::assertPushed(RefreshStorefront::class, fn (RefreshStorefront $job) => $job->tags() === ['market', 'shop:homenest', 'shop:home-nest']);
});

it('posts the tags to the web app with its secret, and sends nothing when there is no web app', function () {
    ['shop' => $shop] = openShop();
    Http::preventStrayRequests();
    Http::fake(['web.test/*' => Http::response(['revalidated' => 2])]);

    config(['services.storefront.revalidate_url' => null]);
    (new RefreshStorefront($shop->id))->handle();
    Http::assertNothingSent();

    config(['services.storefront.revalidate_url' => 'http://web.test/api/revalidate', 'services.storefront.revalidate_secret' => 's3cret']);
    (new RefreshStorefront($shop->id))->handle();
    Http::assertSent(fn (Request $request) => $request->url() === 'http://web.test/api/revalidate'
        && $request->hasHeader('Authorization', 'Bearer s3cret')
        && $request['tags'] === ['market', 'shop:homenest']);
});

it('waits for the change to be committed, and sends one call per shop while one waits', function () {
    $job = new RefreshStorefront('01JSHOP');

    expect($job->afterCommit)->toBeTrue()
        ->and($job->uniqueId())->toBe((new RefreshStorefront('01JSHOP'))->uniqueId())
        ->and($job->uniqueId())->not->toBe((new RefreshStorefront(null))->uniqueId());
});

it('leaves no row buyers see out of the refresh', function () {
    // A model tied to a shop or a product either refreshes the storefront or is named here with the reason buyers
    // never see it; a new one fails this test until it is one or the other.
    $notOnTheStorefront = [
        'StockMovement' => 'stock history, for the vendor; the level it changes refreshes',
        'ShopReview' => 'the platform\'s review of a shop',
        'CategoryRequest' => 'a vendor asking for a category',
        'DeliveryAreaRequest' => 'a shop asking for a place; the place, once added, refreshes',
        'PayoutDestination' => 'where a vendor is paid',
        'VendorDocument' => 'a vendor\'s verification papers',
        'VendorUser' => 'who works for a vendor',
        'Rider' => 'a vendor\'s boda riders, for its orders',
        'ShopOrder' => 'an order, for the shop and its buyer; the stock it holds refreshes through the level',
        'OrderItem' => 'a line of an order, as it was when ordered',
        'Payment' => 'money collected for an order or a debt; hiding a shop for debt changes the shop, which refreshes',
        'Payout' => 'money sent to a shop',
        'ShopLedgerEntry' => 'a line of a shop\'s money; hiding a shop for debt changes the shop, which refreshes',
    ];
    $columns = ['shop_id', 'product_id', 'product_variant_id', 'location_id', 'shop_home_section_id', 'product_option_id', 'vendor_id'];

    $missing = collect(glob(app_path('Models/*.php')))
        ->map(fn (string $file) => basename($file, '.php'))
        ->reject(fn (string $name) => array_key_exists($name, $notOnTheStorefront))
        ->filter(function (string $name) use ($columns) {
            $class = "App\\Models\\{$name}";
            $table = (new $class)->getTable();

            return collect($columns)->contains(fn (string $column) => Schema::hasColumn($table, $column))
                && ! in_array(RefreshesStorefront::class, class_uses_recursive($class), true);
        })
        ->values()->all();

    expect($missing)->toBe([], implode(', ', $missing).' must use RefreshesStorefront or be named with a reason.');
    expect(class_uses_recursive(Product::class))->toContain(RefreshesStorefront::class)
        ->and(class_uses_recursive(ProductVariant::class))->toContain(RefreshesStorefront::class)
        ->and(class_uses_recursive(Shop::class))->toContain(RefreshesStorefront::class);
});
