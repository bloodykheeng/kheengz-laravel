<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BuyerAddress;
use App\Models\DeliveryArea;
use App\Models\Order;
use App\Models\ShopDeliveryArea;
use App\Traits\LoggableTrait;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Kheengz's one list of delivery areas (D40): regions, and the areas in each, kept by the Admin and ordered with Up
 * and Down. Read whole, as the category tree: it is short and every picker needs all of it. docs/orders.md.
 */
#[Group('Orders', 'Shop orders and moving them on.', weight: 10)]
class DeliveryAreaController extends Controller
{
    use LoggableTrait;

    public function index(): JsonResponse
    {
        $regions = DeliveryArea::query()->whereNull('parent_id')->inListOrder()
            ->withCount('shopAreas')
            ->with(['areas' => fn ($q) => $q->inListOrder()->withCount('shopAreas')])
            ->get();

        return response()->json(['data' => $regions->map(fn (DeliveryArea $r) => [
            ...$this->data($r),
            'areas' => $r->areas->map(fn (DeliveryArea $a) => $this->data($a))->values(),
        ])->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validated($request);
        $area = DeliveryArea::query()->create([...$validated, 'is_active' => $validated['is_active'] ?? true, 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
        $this->logActivity('delivery_area_added', "Delivery area {$area->fullName()} added.", ['snapshot' => $this->buildModelSnapshot($area)], $area);

        return response()->json(['message' => "{$area->name} added.", 'data' => $this->data($area)], 201);
    }

    public function update(Request $request, DeliveryArea $deliveryArea): JsonResponse
    {
        $validated = $this->validated($request, $deliveryArea);
        $before = $this->captureOriginal($deliveryArea);
        $deliveryArea->update([...$validated, 'updated_by' => $request->user()->id]);
        $this->logActivity('delivery_area_updated', "Delivery area {$deliveryArea->fullName()} updated.", ['changes' => $this->buildChanges($deliveryArea, $before)], $deliveryArea);

        return response()->json(['message' => 'Saved.', 'data' => $this->data($deliveryArea)]);
    }

    public function move(Request $request, DeliveryArea $deliveryArea): JsonResponse
    {
        $direction = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]])['direction'];
        $deliveryArea->moveInOrder($direction);
        $this->logActivity('delivery_area_moved', "Delivery area {$deliveryArea->fullName()} moved {$direction}.", ['direction' => $direction], $deliveryArea);

        return response()->json(['message' => 'Order saved.']);
    }

    /** Only one nothing points at yet; one in use is switched off instead, so old orders still read. */
    public function destroy(DeliveryArea $deliveryArea): JsonResponse
    {
        $inUse = $deliveryArea->areas()->exists()
            || ShopDeliveryArea::query()->where('delivery_area_id', $deliveryArea->id)->exists()
            || BuyerAddress::query()->where('delivery_area_id', $deliveryArea->id)->exists()
            || Order::query()->where('delivery_area_id', $deliveryArea->id)->exists();
        abort_if($inUse, 422, "{$deliveryArea->name} is in use (by areas in it, shops, buyers or orders). Switch it off instead.");

        $snapshot = $this->buildModelSnapshot($deliveryArea);
        $deliveryArea->delete();
        $this->logActivity('delivery_area_deleted', "Delivery area {$deliveryArea->name} deleted.", ['snapshot' => $snapshot], $deliveryArea);

        return response()->json(['message' => "{$deliveryArea->name} deleted."]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?DeliveryArea $area = null): array
    {
        $parentId = $area === null ? $request->input('parent_id') : $area->parent_id;

        return $request->validate([
            'parent_id' => $area === null ? ['nullable', 'string', Rule::exists('delivery_areas', 'id')->whereNull('parent_id')] : ['prohibited'],
            'name' => [$area ? 'sometimes' : 'required', 'string', 'min:2', 'max:80', Rule::unique('delivery_areas', 'name')->where(fn ($q) => $parentId === null ? $q->whereNull('parent_id') : $q->where('parent_id', $parentId))->ignore($area?->id)],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'parent_id.exists' => 'Pick a region.',
            'parent_id.prohibited' => 'An area stays in its region. Add it to the other region and switch this one off.',
            'name.unique' => 'That name is already on the list here.',
        ]);
    }

    /** @return array<string, mixed> */
    private function data(DeliveryArea $area): array
    {
        return [
            'id' => $area->id,
            'parent_id' => $area->parent_id,
            'name' => $area->name,
            'sort_order' => $area->sort_order,
            'is_active' => $area->is_active,
            'shops_count' => $area->shop_areas_count ?? null,
            'updated_at' => $area->updated_at,
        ];
    }
}
