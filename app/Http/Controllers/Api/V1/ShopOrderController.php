<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OrderActor;
use App\Enums\ShopOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ShopOrderResource;
use App\Models\ShopOrder;
use App\Models\ShopOrderStatusChange;
use App\Rules\PhoneNumber;
use App\Services\OrderFulfilment;
use App\Support\BusinessDate;
use App\Support\PerPage;
use App\Support\Phone;
use App\Support\ReportScope;
use App\Traits\LoggableTrait;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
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

        // A dashboard card's window (docs/dashboard.md): what moved (placed, handed over, stopped) between two business
        // days or a picker's two instants, the very rows the card counted.
        $window = $request->validate([
            'filter.moved' => ['nullable', Rule::in(ShopOrder::MOVES)],
            'filter.from' => ['required_with:filter.moved', 'nullable', 'string', 'regex:/^\d{4}-\d{2}-\d{2}(T[0-9:.]+Z?)?$/'],
            'filter.to' => ['required_with:filter.moved', 'nullable', 'string', 'regex:/^\d{4}-\d{2}-\d{2}(T[0-9:.]+Z?)?$/'],
        ], [
            'filter.from.required_with' => 'Say from which day.',
            'filter.to.required_with' => 'Say to which day.',
        ])['filter'] ?? [];

        $orders = QueryBuilder::for((clone $scope))
            ->allowedFilters(
                AllowedFilter::exact('shop_id'),
                AllowedFilter::callback('status', fn (Builder $q, $value) => $q->whereIn('status', (array) $value)),
                AllowedFilter::exact('fulfilment'),
                AllowedFilter::callback('open', fn (Builder $q, $value) => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? $q->whereIn('status', ShopOrderStatus::open()) : $q),
                // The order's number, the buyer's name or phone, the refund's reference, the shop (ShopOrder::scopeSearch).
                AllowedFilter::scope('search'),
                AllowedFilter::callback('created_from', fn (Builder $q, $value) => $q->where('created_at', '>=', BusinessDate::rangeStartUtc((string) $value))),
                AllowedFilter::callback('created_to', fn (Builder $q, $value) => $q->where('created_at', '<=', BusinessDate::rangeEndUtc((string) $value))),
                AllowedFilter::callback('moved', fn (Builder $q, $value) => $q->whereIn('shop_orders.id', ShopOrder::query()
                    ->movedWithin((string) $value, ...ReportScope::rangeOf((string) ($window['from'] ?? ''), (string) ($window['to'] ?? '')))->select('shop_orders.id'))),
                // Read with `moved`, above; allowed here so the query accepts them.
                AllowedFilter::callback('from', fn (Builder $q) => $q),
                AllowedFilter::callback('to', fn (Builder $q) => $q),
            )
            ->allowedSorts('created_at', 'total', 'status')
            ->defaultSort('-created_at')
            ->orderBy('id', 'desc')
            ->with(['order', 'shop', 'location'])
            ->withCount('items')
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        // How many of this person's orders stand at each status (for one shop when the list is for one), so a phone's
        // status tabs carry their counts without a request per tab.
        $byStatus = (clone $scope)
            ->when($request->input('filter.shop_id'), fn (Builder $q, $shopId) => $q->where('shop_id', $shopId))
            ->toBase()
            ->select('status')
            ->selectRaw('count(*) as orders')
            ->groupBy('status')
            ->orderBy('status')
            ->pluck('orders', 'status')
            ->map(fn ($count) => (int) $count);

        return ShopOrderResource::collection($orders)->additional([
            'waiting' => (clone $scope)->where('status', ShopOrderStatus::Placed)->count(),
            'statuses' => (object) $byStatus->all(),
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
            // A step taken on the phone app, maybe offline (docs/phone-app.md): its id made on the phone, and when.
            'id' => ['nullable', 'string', 'ulid'],
            'moved_at' => ['nullable', 'date'],
        ]);
        $to = ShopOrderStatus::from($validated['status']);
        $user = $request->user();

        // The same step sent again (the phone never heard the answer): answered with what is saved, never moved twice.
        $stepId = isset($validated['id']) ? strtolower($validated['id']) : null;
        if ($stepId !== null && ($repeat = $this->savedStep($stepId, $shopOrder))) {
            return $repeat;
        }

        $actor = match (true) {
            $user->can('fulfil', $shopOrder) => OrderActor::Shop,
            $to === ShopOrderStatus::Cancelled && $user->can('cancelAsKheengz', $shopOrder) => OrderActor::Kheengz,
            default => abort(403, 'Only the shop moves its orders on.'),
        };

        $from = $shopOrder->status;
        $recorded = $stepId === null ? [] : [
            'id' => $stepId,
            'moved_at' => $this->clampedMoment($validated['moved_at'] ?? null, $shopOrder),
            'device' => $user->currentAccessToken()?->getAttribute('name'),
        ];
        try {
            $moved = $this->fulfilment->move($shopOrder, $to, $actor, $user, $validated['reason'] ?? null, $validated, false, $recorded);
        } catch (UniqueConstraintViolationException $e) {
            // Two copies of one step raced: the loser is answered with the winner's.
            return $this->savedStep((string) $stepId, $shopOrder) ?? throw $e;
        }

        $this->logActivity('shop_order_moved', "Order {$moved->reference()} moved from {$from->value} to {$to->value}.", [
            'from' => $from->value, 'to' => $to->value, 'actor' => $actor->value, 'reason' => $validated['reason'] ?? null, 'rider' => $moved->rider_name,
        ], $moved);

        return response()->json([
            'message' => "{$moved->reference()} is {$to->value}.",
            'data' => $this->show($moved)->resolve(),
        ]);
    }

    /**
     * A step already saved under this id: this order's is answered as saved (200); another order's id is refused (409).
     */
    private function savedStep(string $stepId, ShopOrder $shopOrder): ?JsonResponse
    {
        $saved = ShopOrderStatusChange::query()->find($stepId);
        if (! $saved) {
            return null;
        }
        abort_if($saved->shop_order_id !== $shopOrder->id, 409, 'That step belongs to another order.');

        return response()->json([
            'message' => "Already saved: {$shopOrder->reference()} is {$saved->to_status->value}.",
            'data' => $this->show($shopOrder->refresh())->resolve(),
        ]);
    }

    /**
     * When a step sent from a phone happened: the phone's time, never later than now (a clock running ahead is
     * clamped, never refused, or the step would be stuck on the phone) and never before the order's last step.
     */
    private function clampedMoment(?string $sent, ShopOrder $shopOrder): CarbonImmutable
    {
        $now = CarbonImmutable::now();
        $moment = $sent ? CarbonImmutable::parse($sent)->utc() : $now;
        $last = $shopOrder->changes()->reorder()->max('moved_at');
        $floor = $last ? CarbonImmutable::parse((string) $last) : null;

        return $moment->min($now)->max($floor ?? $moment);
    }
}
