<?php

namespace App\Support;

use App\Enums\ShopOrderStatus;
use App\Http\Resources\SaleProductResource;
use App\Http\Resources\ShopOrderResource;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopOrder;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the phone app downloads to work offline (D45; docs/phone-app.md), copied from Letshego's: one registry
 * driving one engine (`SyncController`), never a copy per table. Each kind is the person's own reach through the scope
 * its list uses, sent in the shape its screen reads (the same resource and relations), behind the check its list
 * needs. Products, stock, riders and places join as the app's steps reach them (plan-mobile-app.md §4).
 */
final class SyncKinds
{
    /** How far back the phone keeps orders that are finished (docs/phone-app.md). */
    public const KEEP_DAYS = 90;

    /**
     * @return array<string, array{allowed: Closure(User): bool, query: Closure(User): Builder<covariant \Illuminate\Database\Eloquent\Model>, with: array<int|string, mixed>, resource: class-string<JsonResource>}>
     */
    public static function all(): array
    {
        return [
            // The shop's orders as its order page shows them: a part awaiting payment is not the shop's yet (D41). For
            // scale, the phone keeps the open ones and the last 90 days of the rest; older ones open from Kheengz.
            'shop_orders' => [
                'allowed' => fn (User $user) => $user->can('viewAny', ShopOrder::class),
                'query' => fn (User $user) => ShopOrder::query()->runBy($user)
                    ->where('shop_orders.status', '!=', ShopOrderStatus::AwaitingPayment)
                    ->where(fn (Builder $q) => $q->whereIn('shop_orders.status', ShopOrderStatus::open())->orWhere('shop_orders.updated_at', '>=', now()->subDays(self::KEEP_DAYS))),
                'with' => ['order.latestPayment', 'refundedBy', 'shop', 'location', 'items', 'changes.user'],
                'resource' => ShopOrderResource::class,
            ],
            // The shops' products, to record a sale offline (D49) and to manage them offline (plan step 3): names,
            // variants, units, prices, stock, photos, and what the product form edits.
            'products' => [
                'allowed' => fn (User $user) => Shop::query()->runBy($user)->exists(),
                'query' => fn (User $user) => Product::query()->whereIn('products.shop_id', Shop::query()->runBy($user)->select('id')),
                'with' => ['shop:id,name', 'shop.locations:id,shop_id,name,is_default', 'category:id,name', 'sections:id', 'attributeValues', 'options.values', 'photos', 'variants.unit', 'variants.priceBreaks', 'variants.stockLevels', 'variants.optionValues.option'],
                'resource' => SaleProductResource::class,
            ],
        ];
    }

    /** The kinds this person may download. @return list<string> */
    public static function allowedFor(User $user): array
    {
        return array_keys(array_filter(self::all(), fn (array $kind) => ($kind['allowed'])($user)));
    }
}
