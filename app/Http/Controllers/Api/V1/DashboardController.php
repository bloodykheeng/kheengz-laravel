<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\CategoryRequestStatus;
use App\Enums\DeliveryAreaRequestStatus;
use App\Enums\LedgerKind;
use App\Enums\PayoutStatus;
use App\Enums\ShopOrderStatus;
use App\Enums\ShopStatus;
use App\Enums\VendorStatus;
use App\Http\Controllers\Controller;
use App\Models\CategoryRequest;
use App\Models\DeliveryAreaRequest;
use App\Models\OrderItem;
use App\Models\Payout;
use App\Models\Shop;
use App\Models\ShopLedgerEntry;
use App\Models\ShopOrder;
use App\Models\User;
use App\Models\Vendor;
use App\Support\ReportScope;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The dashboard's home (docs/dashboard.md, after Letshego's): for a period and, optionally, one shop, the figures with
 * the same number of days just before, the period's rhythm, where the orders went, how they were paid, the top shops
 * and products; and what needs someone now. Every figure counts exactly the rows its card's arrow opens
 * (`GET shop-orders` with `moved`, `from`, `to`, `shop_id`). Kheengz counts every shop, a vendor's people theirs.
 */
#[Group('Dashboard', 'The home page\'s figures.', weight: 1)]
class DashboardController extends Controller
{
    /** Kheengz's commission on the shops' ledgers: taken, owed, and given back (negative for the shop, so turned). */
    private const COMMISSION = [LedgerKind::Commission, LedgerKind::CommissionOwed, LedgerKind::CommissionReturned];

    public function overview(Request $request): JsonResponse
    {
        $scope = ReportScope::fromRequest($request);
        $now = $this->figures($scope);
        $before = $this->figures($scope->previous());

        $figures = [];
        foreach ($now as $key => $value) {
            $figures[$key] = ['value' => $value, 'previous' => $before[$key]];
        }

        return response()->json(['data' => [
            'period' => $scope->describe(),
            'figures' => $figures,
            'trend' => $this->trend($scope),
            'statuses' => $this->statuses($scope),
            'payment_methods' => $this->paymentMethods($scope),
            'top_shops' => $scope->manyShops() ? $this->topShops($scope) : null,
            'top_products' => $this->topProducts($scope),
            'attention' => $this->attention($request->user(), $scope),
        ]]);
    }

    /**
     * The shop orders in scope that made a move in the period (ShopOrder::scopeMovedWithin, which the orders list
     * uses too).
     *
     * @return Builder<ShopOrder>
     */
    private static function moved(ReportScope $scope, string $move): Builder
    {
        return $scope->shopOrders()->movedWithin($move, ...$scope->range());
    }

    /** @return array{orders: int, ordered_value: int, average_order: int, handed_over: int, handed_over_value: int, stopped: int, commission: int} */
    private function figures(ReportScope $scope): array
    {
        $placed = self::moved($scope, 'placed')->toBase()->selectRaw('count(*) as n, coalesce(sum(shop_orders.total), 0) as value')->first();
        $handed = self::moved($scope, 'handed_over')->toBase()->selectRaw('count(*) as n, coalesce(sum(shop_orders.total), 0) as value')->first();
        $orders = (int) ($placed->n ?? 0);
        $value = (int) ($placed->value ?? 0);

        return [
            'orders' => $orders,
            'ordered_value' => $value,
            'average_order' => $orders > 0 ? intdiv($value, $orders) : 0,
            'handed_over' => (int) ($handed->n ?? 0),
            'handed_over_value' => (int) ($handed->value ?? 0),
            'stopped' => self::moved($scope, 'stopped')->count(),
            'commission' => -(int) ShopLedgerEntry::query()
                ->when($scope->shopIds !== null, fn (Builder $q) => $q->whereIn('shop_id', $scope->shopIds ?? []))
                ->whereIn('kind', self::COMMISSION)
                ->whereBetween('created_at', $scope->range())
                ->sum('amount'),
        ];
    }

    /**
     * Orders placed and their value, by day, week or month (ReportScope::bucket).
     *
     * @return list<array{key: string, label: string, from: string, to: string, orders: int, value: int}>
     */
    private function trend(ReportScope $scope): array
    {
        $byDay = self::moved($scope, 'placed')->toBase()
            ->selectRaw($scope->daySql('shop_orders.placed_at').' as day, count(*) as n, coalesce(sum(shop_orders.total), 0) as value')
            ->groupBy('day')->get();
        $sums = [];
        foreach ($byDay as $row) {
            $key = $scope->bucketOf((string) $row->day);
            $sums[$key]['orders'] = ($sums[$key]['orders'] ?? 0) + (int) $row->n;
            $sums[$key]['value'] = ($sums[$key]['value'] ?? 0) + (int) $row->value;
        }

        return array_map(fn (array $b) => [...$b, 'orders' => $sums[$b['key']]['orders'] ?? 0, 'value' => $sums[$b['key']]['value'] ?? 0], $scope->buckets());
    }

    /**
     * Where the period's orders are now: still with the shop, handed over, stopped, or awaiting payment.
     *
     * @return list<array{status: string, orders: int}>
     */
    private function statuses(ReportScope $scope): array
    {
        return self::moved($scope, 'placed')->toBase()->selectRaw('shop_orders.status, count(*) as n')->groupBy('shop_orders.status')
            ->orderByDesc('n')->orderBy('shop_orders.status')->get()->map(fn ($r) => ['status' => (string) $r->status, 'orders' => (int) $r->n])->values()->all();
    }

    /** @return list<array{method: string, orders: int, value: int}> */
    private function paymentMethods(ReportScope $scope): array
    {
        return self::moved($scope, 'placed')->toBase()
            ->selectRaw('shop_orders.payment_method, count(*) as n, coalesce(sum(shop_orders.total), 0) as value')
            ->groupBy('shop_orders.payment_method')->orderByDesc('value')->orderBy('shop_orders.payment_method')->get()
            ->map(fn ($r) => ['method' => (string) $r->payment_method, 'orders' => (int) $r->n, 'value' => (int) $r->value])->values()->all();
    }

    /** @return list<array{id: string, name: string, orders: int, value: int}> */
    private function topShops(ReportScope $scope): array
    {
        $rows = self::moved($scope, 'placed')->toBase()
            ->selectRaw('shop_orders.shop_id, count(*) as n, coalesce(sum(shop_orders.total), 0) as value')
            ->groupBy('shop_orders.shop_id')->orderByDesc('value')->orderBy('shop_orders.shop_id')->limit(5)->get();
        $names = Shop::query()->whereKey($rows->pluck('shop_id')->all())->pluck('name', 'id');

        return $rows->map(fn ($r) => ['id' => (string) $r->shop_id, 'name' => (string) ($names[$r->shop_id] ?? ''), 'orders' => (int) $r->n, 'value' => (int) $r->value])->values()->all();
    }

    /** @return list<array{id: string, name: string, quantity: float, value: int}> */
    private function topProducts(ReportScope $scope): array
    {
        return OrderItem::query()->toBase()
            ->whereIn('shop_order_id', self::moved($scope, 'placed')->select('shop_orders.id'))
            ->selectRaw('product_id, max(product_name) as name, sum(quantity) as quantity, coalesce(sum(line_total), 0) as value')
            ->groupBy('product_id')->orderByDesc('value')->orderBy('product_id')->limit(5)->get()
            ->map(fn ($r) => ['id' => (string) $r->product_id, 'name' => (string) $r->name, 'quantity' => round((float) $r->quantity, 3), 'value' => (int) $r->value])->values()->all();
    }

    /**
     * What needs someone now, whatever the period, each with the list that holds it: only what this person can act on
     * and see, in the shops chosen.
     *
     * @return list<array{key: string, count: int, amount: int|null, href: string}>
     */
    private function attention(User $user, ReportScope $scope): array
    {
        $items = [];
        $add = function (string $key, int $count, string $href, ?int $amount = null) use (&$items): void {
            if ($count > 0) {
                $items[] = ['key' => $key, 'count' => $count, 'amount' => $amount, 'href' => $href];
            }
        };
        $inShops = fn (Builder $q): Builder => $q->when($scope->shopIds !== null, fn (Builder $w) => $w->whereIn('shop_id', $scope->shopIds ?? []));

        $add('waiting', $scope->shopOrders()->where('status', ShopOrderStatus::Placed)->count(), '/dashboard/orders?view=waiting');
        if ($user->can('view payments')) {
            $owed = $inShops(ShopOrder::query()->where('refund_due', '>', 0)->whereNull('refunded_at'));
            $add('refunds', (clone $owed)->count(), '/dashboard/refunds?view=owed', (int) $owed->sum('refund_due'));
            $add('failed_payouts', $inShops(Payout::query()->where('status', PayoutStatus::Failed)->whereNull('retried_by'))->count(), '/dashboard/payouts?status=Failed');
            $add('owing', Shop::query()->whereNotNull('owing_since')->when($scope->shopIds !== null, fn (Builder $q) => $q->whereKey($scope->shopIds ?? []))->count(), '/dashboard/money?view=owing');
        } elseif ($user->can('run shops')) {
            $add('my_debt', Shop::query()->whereNotNull('owing_since')->whereKey($scope->shopIds ?? [])->count(), '/dashboard/shops');
        }
        if ($user->can('view vendors')) {
            $add('vendors', Vendor::query()->where('status', VendorStatus::Pending)->count(), '/dashboard/vendors?status=Pending');
            $add('shops', Shop::query()->where('status', ShopStatus::PendingReview)->count(), '/dashboard/shops?status='.rawurlencode(ShopStatus::PendingReview->value));
        }
        if ($user->can('manage catalogue')) {
            $add('category_requests', CategoryRequest::query()->where('status', CategoryRequestStatus::Pending)->count(), '/dashboard/catalogue/requests?status=Pending');
        }
        if ($user->can('manage delivery areas')) {
            $add('place_requests', DeliveryAreaRequest::query()->where('status', DeliveryAreaRequestStatus::Pending)->count(), '/dashboard/delivery-areas/requests?status=Pending');
        }

        return $items;
    }
}
