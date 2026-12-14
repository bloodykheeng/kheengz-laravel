<?php

namespace App\Support;

use App\Enums\ShopOrderStatus;
use App\Http\Resources\ShopOrderResource;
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
    /**
     * @return array<string, array{allowed: Closure(User): bool, query: Closure(User): Builder<covariant \Illuminate\Database\Eloquent\Model>, with: array<int|string, mixed>, resource: class-string<JsonResource>}>
     */
    public static function all(): array
    {
        return [
            // The shop's orders as its order page shows them: a part awaiting payment is not the shop's yet (D41).
            'shop_orders' => [
                'allowed' => fn (User $user) => $user->can('viewAny', ShopOrder::class),
                'query' => fn (User $user) => ShopOrder::query()->runBy($user)->where('shop_orders.status', '!=', ShopOrderStatus::AwaitingPayment),
                'with' => ['order.latestPayment', 'refundedBy', 'shop', 'location', 'items', 'changes.user'],
                'resource' => ShopOrderResource::class,
            ],
        ];
    }

    /** The kinds this person may download. @return list<string> */
    public static function allowedFor(User $user): array
    {
        return array_keys(array_filter(self::all(), fn (array $kind) => ($kind['allowed'])($user)));
    }
}
