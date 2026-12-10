<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ShopDeliveryAreaResource;
use App\Models\DeliveryArea;
use App\Models\Shop;
use App\Models\ShopDeliveryArea;
use App\Support\Like;
use App\Support\PerPage;
use App\Support\TreeLineage;
use App\Traits\LoggableTrait;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * How a shop gets orders to buyers (D7, D34, D40, D42; docs/orders.md): whether buyers may collect, and its terms on
 * places, each covering everything under the place: the fee, the usual time and whether the buyer may pay on
 * delivery there (up to a limit), or "not delivered" for a place inside a covered one. Terms are a paged list,
 * added, edited and removed one row (or ticked rows) at a time.
 */
#[Group('Orders', 'Shop orders and moving them on.', weight: 10)]
class ShopDeliveryController extends Controller
{
    use LoggableTrait;

    public function show(Shop $shop): JsonResponse
    {
        return response()->json(['data' => $this->summary($shop)]);
    }

    /** Whether buyers may collect. Turning it off needs somewhere delivered to. */
    public function update(Request $request, Shop $shop): JsonResponse
    {
        $allowsPickup = $request->validate(['allows_pickup' => ['required', 'boolean']])['allows_pickup'];
        if (! $allowsPickup && ! $shop->deliveryAreas()->where('delivers', true)->exists()) {
            throw ValidationException::withMessages(['allows_pickup' => ['Deliver somewhere first, or buyers cannot get anything from you.']]);
        }

        $before = (bool) $shop->allows_pickup;
        $shop->forceFill(['allows_pickup' => $allowsPickup])->save();
        $this->logActivity('shop_delivery_updated', "Collection from {$shop->name} ".($allowsPickup ? 'allowed' : 'stopped').'.', ['allows_pickup' => ['from' => $before, 'to' => $allowsPickup]], $shop);

        return response()->json(['message' => $allowsPickup ? 'Buyers may collect.' : 'Delivery only.', 'data' => $this->summary($shop)]);
    }

    /** The shop's terms, by place name; `filter[search]` by place name. */
    public function terms(Request $request, Shop $shop): AnonymousResourceCollection
    {
        $search = trim((string) ($request->validate(['filter.search' => ['nullable', 'string', 'max:80']])['filter']['search'] ?? ''));

        $query = $shop->deliveryAreas()->getQuery()
            ->select('shop_delivery_areas.*')
            ->join('delivery_areas', 'delivery_areas.id', '=', 'shop_delivery_areas.delivery_area_id')
            ->with('area');
        if ($search !== '') {
            Like::contains($query, 'delivery_areas.name', $search);
        }
        $terms = $query->orderBy('delivery_areas.name')->orderBy('shop_delivery_areas.id')->paginate(PerPage::from($request))->appends($request->query());
        TreeLineage::apply($terms->getCollection()->map(fn (ShopDeliveryArea $t) => $t->area), DeliveryArea::class, DeliveryArea::MAX_DEPTH);

        return ShopDeliveryAreaResource::collection($terms);
    }

    public function addTerms(Request $request, Shop $shop): JsonResponse
    {
        $validated = $request->validate([
            'delivery_area_id' => ['required', 'string', Rule::exists('delivery_areas', 'id')->where('is_active', true), Rule::unique('shop_delivery_areas', 'delivery_area_id')->where('shop_id', $shop->id)],
            ...$this->termRules(),
        ], [
            'delivery_area_id.exists' => 'Pick a place from the list.',
            'delivery_area_id.unique' => 'You already have terms there. Edit them instead.',
            ...$this->termMessages(),
        ]);
        if ($shop->deliveryAreas()->count() >= ShopDeliveryArea::MAX_PER_SHOP) {
            throw ValidationException::withMessages(['delivery_area_id' => ['At most '.ShopDeliveryArea::MAX_PER_SHOP.' places. Set terms on the district or town instead: they cover every place in it.']]);
        }
        $place = DeliveryArea::query()->findOrFail($validated['delivery_area_id']);
        $this->assertSomethingToLeaveOut($shop, $place, $validated);

        $by = $request->user()->id;
        $terms = $shop->deliveryAreas()->create([...$this->termValues($validated), 'delivery_area_id' => $place->id, 'created_by' => $by, 'updated_by' => $by]);
        $label = $place->label();
        $this->logActivity('shop_delivery_area_added', "{$shop->name}: ".($terms->delivers ? "delivers to {$label}" : "does not deliver to {$label}").'.', ['snapshot' => $terms->only(['delivers', 'fee', 'usual_time', 'allows_pay_on_delivery', 'pay_on_delivery_up_to'])], $shop);

        return response()->json(['message' => $terms->delivers ? "Delivering to {$place->name}." : "Not delivering to {$place->name}.", 'data' => new ShopDeliveryAreaResource($terms->load('area'))], 201);
    }

    public function editTerms(Request $request, Shop $shop, ShopDeliveryArea $terms): JsonResponse
    {
        abort_if($terms->shop_id !== $shop->id, 404);
        $validated = $request->validate($this->termRules(), $this->termMessages());
        $this->assertSomethingToLeaveOut($shop, $terms->area, $validated);
        $this->assertStillReachable($shop, $validated['delivers'] ? [] : [$terms->id]);

        $before = $terms->only(['delivers', 'fee', 'usual_time', 'allows_pay_on_delivery', 'pay_on_delivery_up_to']);
        $terms->update([...$this->termValues($validated), 'updated_by' => $request->user()->id]);
        $this->logActivity('shop_delivery_area_updated', "{$shop->name}: terms for {$terms->area->label()} changed.", ['from' => $before, 'to' => $terms->only(array_keys($before))], $shop);

        return response()->json(['message' => 'Saved.', 'data' => new ShopDeliveryAreaResource($terms->load('area'))]);
    }

    /** Remove ticked terms. Buyers must still be able to get something: delivered somewhere, or collecting. */
    public function removeTerms(Request $request, Shop $shop): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:100'], 'ids.*' => ['string', 'distinct']])['ids'];
        $terms = $shop->deliveryAreas()->whereKey($ids)->with('area')->get();
        abort_if($terms->count() !== count($ids), 404);
        $this->assertStillReachable($shop, $ids);

        DB::transaction(fn () => $terms->each->delete());
        $names = $terms->map(fn (ShopDeliveryArea $t) => $t->area->name)->implode(', ');
        $this->logActivity('shop_delivery_area_removed', "{$shop->name}: terms removed for {$names}.", ['places' => $terms->pluck('delivery_area_id')->all()], $shop);

        return response()->json(['message' => $terms->count() === 1 ? "{$terms->first()?->area->name} removed." : "{$terms->count()} places removed."]);
    }

    /** @return array<string, list<mixed>> */
    private function termRules(): array
    {
        return [
            'delivers' => ['required', 'boolean'],
            'fee' => ['exclude_unless:delivers,true', 'required', 'integer', 'min:0', 'max:1000000'],
            'usual_time' => ['exclude_unless:delivers,true', 'required', 'string', 'max:40'],
            'allows_pay_on_delivery' => ['exclude_unless:delivers,true', 'required', 'boolean'],
            'pay_on_delivery_up_to' => ['exclude_unless:delivers,true', 'nullable', 'integer', 'min:1000', 'max:100000000'],
        ];
    }

    /** @return array<string, string> */
    private function termMessages(): array
    {
        return [
            'fee.required' => 'Say what delivery costs here (0 for free).',
            'usual_time.required' => 'Say how long it usually takes, like "Same day".',
        ];
    }

    /**
     * What is stored: a place not delivered to keeps no fee or time.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function termValues(array $validated): array
    {
        $delivers = (bool) $validated['delivers'];
        $pod = $delivers && (bool) $validated['allows_pay_on_delivery'];

        return [
            'delivers' => $delivers,
            'fee' => $delivers ? (int) $validated['fee'] : null,
            'usual_time' => $delivers ? trim((string) $validated['usual_time']) : null,
            'allows_pay_on_delivery' => $pod,
            'pay_on_delivery_up_to' => $pod ? ($validated['pay_on_delivery_up_to'] ?? null) : null,
        ];
    }

    /**
     * "Not delivered" leaves a place out of a covered one; with nothing delivered above it, there is nothing to
     * leave out.
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertSomethingToLeaveOut(Shop $shop, DeliveryArea $place, array $validated): void
    {
        if ($validated['delivers']) {
            return;
        }
        $above = $place->lineage()->slice(0, -1)->pluck('id')->all();
        $covered = $above !== [] && $shop->deliveryAreas()->whereIn('delivery_area_id', $above)->where('delivers', true)->exists();
        if (! $covered) {
            throw ValidationException::withMessages(['delivers' => ["You do not deliver anywhere around {$place->name}, so there is nothing to leave out."]]);
        }
    }

    /**
     * Without collection, buyers need somewhere delivered to after the change.
     *
     * @param  list<string>  $leaving  terms that stop delivering
     */
    private function assertStillReachable(Shop $shop, array $leaving): void
    {
        if ($shop->allows_pickup || $leaving === []) {
            return;
        }
        if (! $shop->deliveryAreas()->where('delivers', true)->whereKeyNot($leaving)->exists()) {
            throw ValidationException::withMessages(['ids' => ['Buyers could not get anything from you: keep a place you deliver to, or let them collect first.']]);
        }
    }

    /** @return array{allows_pickup: bool, places_count: int, delivering_count: int, max_places: int} */
    private function summary(Shop $shop): array
    {
        return [
            'allows_pickup' => (bool) $shop->allows_pickup,
            'places_count' => $shop->deliveryAreas()->count(),
            'delivering_count' => $shop->deliveryAreas()->where('delivers', true)->count(),
            'max_places' => ShopDeliveryArea::MAX_PER_SHOP,
        ];
    }
}
