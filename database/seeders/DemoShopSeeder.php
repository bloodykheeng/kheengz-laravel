<?php

namespace Database\Seeders;

use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\DeliveryArea;
use App\Models\PayoutDestination;
use App\Models\Product;
use App\Models\Shop;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ProductCatalogue;
use App\Services\ShopHomepage;
use App\Services\StockLedger;
use App\Support\ProductImage;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * A demo shop, Home Nest Demo (`demo`), open with eight products, photos and stock, for looking at the storefront
 * and trying checkout on a local machine. Never on a live server: `php artisan db:seed --class=DemoShopSeeder`.
 * Run again, it changes nothing. The owner signs in as demo-vendor@kheengz.com with UsersTableSeeder's password.
 *
 * It goes through the same services as the dashboard (ProductCatalogue, ProductImage, StockLedger,
 * ShopHomepage), so what it makes is what a vendor would make.
 */
class DemoShopSeeder extends Seeder
{
    public const SLUG = 'demo';

    /** name => [category, colours (empty: one variant), price, stock each] */
    private const PRODUCTS = [
        'Round Basin 20 L' => ['Basins', ['Red', 'Blue', 'Green'], 8000, 30],
        'Deep Basin 40 L' => ['Basins', ['Blue', 'Yellow'], 15000, 12],
        'Bucket with Lid 10 L' => ['Buckets & pails', ['Black', 'White'], 6500, 40],
        'Jerrycan 20 L' => ['Jerrycans', [], 9000, 25],
        'Food Container Set' => ['Food containers', ['Clear'], 12000, 4],
        'Vacuum Flask 1.8 L' => ['Flasks', ['Red', 'Black'], 28000, 8],
        'Plastic Chair' => ['Chairs', ['White', 'Red', 'Green'], 25000, 60],
        'Plastic Stool' => ['Stools', ['Blue', 'Red'], 10000, 0],
    ];

    /** Photo backgrounds, by first colour. */
    private const SWATCH = ['Red' => [196, 48, 43], 'Blue' => [37, 99, 175], 'Green' => [21, 128, 61], 'Yellow' => [202, 138, 4], 'Black' => [38, 38, 38], 'White' => [120, 120, 120], 'Clear' => [14, 116, 144]];

    public function run(ProductCatalogue $catalogue, ShopHomepage $homepage, StockLedger $stock): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The demo shop is for local machines only.');
        }
        if (Shop::query()->where('slug', self::SLUG)->exists()) {
            $this->command?->info('Demo shop: already there.');

            return;
        }

        $owner = User::query()->firstOrCreate(['email' => 'demo-vendor@kheengz.com'], [
            'name' => 'Demo Vendor',
            'phone' => '256700000099',
            'status' => 'Active',
            'password' => Hash::make(UsersTableSeeder::PASSWORD),
        ]);
        $owner->forceFill(['email_verified_at' => now()])->save();
        $owner->assignRole('Vendor');

        $vendor = Vendor::factory()->approved()->ownedBy($owner)->create(['name' => 'Demo Traders']);
        // A verified Mobile Money number, so sales paid online are paid out (sandbox: no money moves).
        $destination = PayoutDestination::factory()->for($vendor)->create(['account_number' => '256700000099', 'account_name' => 'Demo Vendor', 'checked_name' => 'DEMO VENDOR', 'created_by' => $owner->id]);
        $shop = Shop::factory()->for($vendor)->active()->create([
            'payout_destination_id' => $destination->id,
            'name' => 'Home Nest Demo',
            'slug' => self::SLUG,
            'description' => 'Basins, buckets, chairs and everything plastic for the home, delivered by boda in Kampala.',
            'phone' => '256700000099',
        ]);
        $location = $shop->locations()->create(['name' => 'Main shop', 'address' => 'Plot 12, Nakivubo Road', 'area' => 'Kikuubo', 'opening_hours' => 'Mon to Sat, 8 am to 7 pm', 'is_default' => true]);
        $homepage->ensureDefaults($shop, $owner);

        $piece = Unit::query()->where('name', 'piece')->firstOrFail();
        foreach (self::PRODUCTS as $name => [$categoryName, $colours, $price, $each]) {
            $category = Category::query()->where('name', $categoryName)->firstOrFail();
            $product = $catalogue->save($shop, null, [
                'name' => $name,
                'category_id' => $category->id,
                'description' => "{$name}: strong, food safe plastic that lasts. Wholesale prices from 12 pieces.",
                'options' => $colours === [] ? [] : [['name' => 'Colour', 'values' => $colours]],
                'variants' => array_map(fn (?string $colour) => [
                    'option_values' => $colour === null ? [] : [$colour],
                    'unit_id' => $piece->id,
                    'price' => $price,
                    'track_stock' => true,
                    'low_stock_at' => 5,
                    'price_breaks' => [['min_quantity' => 12, 'unit_price' => (int) round($price * 0.9, -2)]],
                ], $colours === [] ? [null] : $colours),
                'attributes' => $this->requiredAttributes($category),
            ], $owner);

            $stored = ProductImage::store($this->photo($name, $colours[0] ?? 'Clear'), "shops/{$shop->id}/products/{$product->id}", 'photos.0');
            $product->photos()->create([...$stored, 'position' => 0, 'created_by' => $owner->id]);

            foreach ($product->variants as $variant) {
                if ($each > 0) {
                    $stock->receive($variant, $location, (string) $each, 'Opening stock', $owner);
                }
            }

            $catalogue->assertFitForSale($product->refresh());
            $product->update(['status' => ProductStatus::Active, 'published_at' => now()]);
        }

        $this->deliver($shop, $owner);
        $vendor->riders()->create(['name' => 'Musa Kato', 'phone' => '256700000098', 'plate' => 'UFA 123K', 'is_active' => true, 'created_by' => $owner->id]);

        $this->command?->info('Demo shop: Home Nest Demo opened at /shop/'.self::SLUG.' with '.count(self::PRODUCTS).' products.');
    }

    /**
     * Terms on whole places, each covering everything in it (D42): boda delivery across Kampala (pay on delivery up
     * to UGX 500,000), Wakiso and Mukono the next day, the rest of Uganda by bus with payment first. Needs Uganda's
     * places (UgandaPlacesSeeder).
     */
    private function deliver(Shop $shop, User $owner): void
    {
        $uganda = DeliveryArea::query()->whereNull('parent_id')->where('name', 'Uganda')->firstOrFail();
        $terms = [
            [$uganda->id, ['fee' => 20000, 'usual_time' => '2 to 3 days by bus', 'allows_pay_on_delivery' => false, 'pay_on_delivery_up_to' => null]],
        ];
        foreach ([
            'Kampala' => ['fee' => 5000, 'usual_time' => 'Same day', 'allows_pay_on_delivery' => true, 'pay_on_delivery_up_to' => 500000],
            'Wakiso' => ['fee' => 8000, 'usual_time' => 'Next day', 'allows_pay_on_delivery' => true, 'pay_on_delivery_up_to' => 300000],
            'Mukono' => ['fee' => 10000, 'usual_time' => 'Next day', 'allows_pay_on_delivery' => true, 'pay_on_delivery_up_to' => 300000],
        ] as $district => $row) {
            $terms[] = [DeliveryArea::query()->where('level', 'District')->where('name', $district)->valueOrFail('id'), $row];
        }
        foreach ($terms as [$placeId, $row]) {
            $shop->deliveryAreas()->create([...$row, 'delivers' => true, 'delivery_area_id' => $placeId, 'created_by' => $owner->id]);
        }
    }

    /**
     * A value for each attribute the category requires (Capacity on jerrycans).
     *
     * @return list<array{attribute_id: string, number: int}>
     */
    private function requiredAttributes(Category $category): array
    {
        return $category->effectiveAttributes()
            ->filter(fn ($attribute) => (bool) $attribute->getAttribute('is_required'))
            ->map(fn ($attribute) => ['attribute_id' => $attribute->id, 'number' => 20])
            ->values()->all();
    }

    /** An 800 px square in the product's colour with its name, as PNG bytes. */
    private function photo(string $name, string $colour): string
    {
        $image = imagecreatetruecolor(800, 800);
        [$r, $g, $b] = self::SWATCH[$colour] ?? [14, 116, 144];
        imagefill($image, 0, 0, (int) imagecolorallocate($image, $r, $g, $b));
        $white = (int) imagecolorallocate($image, 255, 255, 255);
        imagefilledellipse($image, 400, 360, 420, 420, (int) imagecolorallocatealpha($image, 255, 255, 255, 90));
        $x = (int) max(10, 400 - strlen($name) * imagefontwidth(5) / 2);
        imagestring($image, 5, $x, 640, $name, $white);

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
