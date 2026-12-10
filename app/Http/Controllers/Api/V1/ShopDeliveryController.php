<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\ShopDeliveryArea;
use App\Traits\LoggableTrait;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * How a shop gets orders to buyers (D7, D34, D40; docs/orders.md): whether buyers may collect, and each area it
 * delivers to with its fee, usual time and whether the buyer may pay on delivery there (up to a limit). Saved whole.
 */
#[Group('Orders', 'Shop orders and moving them on.', weight: 10)]
class ShopDeliveryController extends Controller
{
    use LoggableTrait;

    /** A shop's list of areas is short (a city's suburbs, a few towns): more is a mistake. */
    public const MAX_AREAS = 300;

    public function show(Shop $shop): JsonResponse
    {
        return response()->json(['data' => $this->data($shop)]);
    }

    public function update(Request $request, Shop $shop): JsonResponse
    {
        $validated = $request->validate([
            'allows_pickup' => ['required', 'boolean'],
            'areas' => ['present', 'array', 'max:'.self::MAX_AREAS],
            'areas.*.delivery_area_id' => ['required', 'string', 'distinct', Rule::exists('delivery_areas', 'id')->whereNotNull('parent_id')],
            'areas.*.fee' => ['required', 'integer', 'min:0', 'max:1000000'],
            'areas.*.usual_time' => ['required', 'string', 'max:40'],
            'areas.*.allows_pay_on_delivery' => ['required', 'boolean'],
            'areas.*.pay_on_delivery_up_to' => ['nullable', 'integer', 'min:1000', 'max:100000000'],
        ], [
            'areas.*.delivery_area_id.exists' => 'Pick an area from the list.',
            'areas.*.delivery_area_id.distinct' => 'An area is listed twice.',
            'areas.*.usual_time.required' => 'Say how long it usually takes, like "Same day".',
        ]);
        if (! $validated['allows_pickup'] && $validated['areas'] === []) {
            throw ValidationException::withMessages(['areas' => ['Deliver to at least one area, or let buyers collect.']]);
        }

        $before = $this->data($shop);
        $by = $request->user()->id;
        DB::transaction(function () use ($shop, $validated, $by) {
            $shop->forceFill(['allows_pickup' => $validated['allows_pickup']])->save();
            $keep = collect($validated['areas'])->pluck('delivery_area_id');
            $shop->deliveryAreas()->whereNotIn('delivery_area_id', $keep)->get()->each->delete();
            foreach ($validated['areas'] as $row) {
                $area = ShopDeliveryArea::query()->firstOrNew(['shop_id' => $shop->id, 'delivery_area_id' => $row['delivery_area_id']]);
                $area->fill([
                    'fee' => $row['fee'],
                    'usual_time' => trim($row['usual_time']),
                    'allows_pay_on_delivery' => $row['allows_pay_on_delivery'],
                    'pay_on_delivery_up_to' => $row['allows_pay_on_delivery'] ? ($row['pay_on_delivery_up_to'] ?? null) : null,
                    'updated_by' => $by,
                ]);
                if (! $area->exists) {
                    $area->created_by = $by;
                }
                $area->save();
            }
        });

        $after = $this->data($shop->refresh());
        $this->logActivity('shop_delivery_updated', "Delivery of {$shop->name} updated.", [
            'allows_pickup' => ['from' => $before['allows_pickup'], 'to' => $after['allows_pickup']],
            'areas' => ['from' => count($before['areas']), 'to' => count($after['areas'])],
        ], $shop);

        return response()->json(['message' => 'Delivery saved.', 'data' => $after]);
    }

    /** @return array{allows_pickup: bool, areas: list<array<string, mixed>>} */
    private function data(Shop $shop): array
    {
        $areas = $shop->deliveryAreas()->with('area.parent')->get()
            ->sortBy(fn (ShopDeliveryArea $a) => [$a->area->parent?->sort_order, $a->area->parent?->name, $a->area->sort_order, $a->area->name])
            ->map(fn (ShopDeliveryArea $a) => [
                'delivery_area_id' => $a->delivery_area_id,
                'name' => $a->area->name,
                'region' => $a->area->parent?->name,
                'fee' => $a->fee,
                'usual_time' => $a->usual_time,
                'allows_pay_on_delivery' => $a->allows_pay_on_delivery,
                'pay_on_delivery_up_to' => $a->pay_on_delivery_up_to,
            ])->values()->all();

        return ['allows_pickup' => (bool) $shop->allows_pickup, 'areas' => $areas];
    }
}
