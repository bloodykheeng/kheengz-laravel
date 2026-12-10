<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OrderActor;
use App\Enums\ShopOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ShopOrderResource;
use App\Models\ShopOrder;
use App\Rules\PhoneNumber;
use App\Services\OrderFulfilment;
use App\Support\BusinessDate;
use App\Support\PerPage;
use App\Support\Phone;
use App\Traits\LoggableTrait;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Shop orders in the dashboard (D40; docs/orders.md): a shop's people see and move on their own shops' orders;
 * Kheengz (`view orders`) sees every one and (`manage orders`) may cancel one.
 */
#[Group('Orders', 'Shop orders and moving them on.', weight: 10)]
class ShopOrderController extends Controller
{
    use LoggableTrait;

    public function __construct(private readonly OrderFulfilment $fulfilment) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        // A part awaiting payment is not the shop's yet (D41): only Kheengz sees it.
        $scope = ShopOrder::query()->when(! $user->can('view orders'), fn (Builder $q) => $q->runBy($user)->where('status', '!=', ShopOrderStatus::AwaitingPayment));

        $orders = QueryBuilder::for((clone $scope))
            ->allowedFilters(
                AllowedFilter::exact('shop_id'),
                AllowedFilter::callback('status', fn (Builder $q, $value) => $q->whereIn('status', (array) $value)),
                AllowedFilter::exact('fulfilment'),
                AllowedFilter::callback('open', fn (Builder $q, $value) => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? $q->whereIn('status', ShopOrderStatus::open()) : $q),
                AllowedFilter::callback('search', fn (Builder $q, $value) => $q->whereHas('order', fn (Builder $o) => $o
                    ->where('number', 'like', '%'.mb_strtoupper((string) $value).'%')
                    ->orWhere('buyer_name', 'like', "%{$value}%")
                    ->orWhere('buyer_phone', 'like', '%'.(Phone::international((string) $value) ?? preg_replace('/\D/', '', (string) $value)).'%'))),
                AllowedFilter::callback('created_from', fn (Builder $q, $value) => $q->where('created_at', '>=', BusinessDate::rangeStartUtc((string) $value))),
                AllowedFilter::callback('created_to', fn (Builder $q, $value) => $q->where('created_at', '<=', BusinessDate::rangeEndUtc((string) $value))),
            )
            ->allowedSorts('created_at', 'total', 'status')
            ->defaultSort('-created_at')
            ->orderBy('id', 'desc')
            ->with(['order', 'shop', 'location'])
            ->withCount('items')
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return ShopOrderResource::collection($orders)->additional([
            'waiting' => (clone $scope)->where('status', ShopOrderStatus::Placed)->count(),
        ]);
    }

    public function show(ShopOrder $shopOrder): ShopOrderResource
    {
        return new ShopOrderResource($shopOrder->load(['order.latestPayment', 'refundedBy', 'shop', 'location', 'items.product.photos' => fn ($q) => $q->limit(1), 'changes.user']));
    }

    public function status(Request $request, ShopOrder $shopOrder): JsonResponse
    {
        if ($request->filled('rider_phone')) {
            $request->merge(['rider_phone' => Phone::international($request->input('rider_phone')) ?? $request->input('rider_phone')]);
        }
        $validated = $request->validate([
            'status' => ['required', Rule::enum(ShopOrderStatus::class)],
            'reason' => ['nullable', 'string', 'max:300'],
            'rider_id' => ['nullable', 'string', 'max:26'],
            'rider_name' => ['nullable', 'string', 'min:2', 'max:120'],
            'rider_phone' => ['nullable', 'string', new PhoneNumber],
            'rider_plate' => ['nullable', 'string', 'max:20'],
        ]);
        $to = ShopOrderStatus::from($validated['status']);
        $user = $request->user();

        $actor = match (true) {
            $user->can('fulfil', $shopOrder) => OrderActor::Shop,
            $to === ShopOrderStatus::Cancelled && $user->can('cancelAsKheengz', $shopOrder) => OrderActor::Kheengz,
            default => abort(403, 'Only the shop moves its orders on.'),
        };

        $from = $shopOrder->status;
        $moved = $this->fulfilment->move($shopOrder, $to, $actor, $user, $validated['reason'] ?? null, $validated);

        $this->logActivity('shop_order_moved', "Order {$moved->reference()} moved from {$from->value} to {$to->value}.", [
            'from' => $from->value, 'to' => $to->value, 'actor' => $actor->value, 'reason' => $validated['reason'] ?? null, 'rider' => $moved->rider_name,
        ], $moved);

        return response()->json([
            'message' => "{$moved->reference()} is {$to->value}.",
            'data' => $this->show($moved)->resolve(),
        ]);
    }
}
