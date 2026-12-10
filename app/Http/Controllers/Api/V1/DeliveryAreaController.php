<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\DeliveryAreaResource;
use App\Models\BuyerAddress;
use App\Models\DeliveryArea;
use App\Models\DeliveryAreaRequest;
use App\Models\Order;
use App\Models\ShopDeliveryArea;
use App\Support\Like;
use App\Support\PerPage;
use App\Support\TreeLineage;
use App\Traits\LoggableTrait;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Kheengz's one list of places (D40, D42), kept by the Admin: a tree as deep as each country needs, read a level or a
 * search at a time, paged, by name (Uganda's register alone is 84,000 places). Everyone who sets delivery up reads
 * it; the Admin adds, renames and switches off. docs/orders.md.
 */
#[Group('Orders', 'Shop orders and moving them on.', weight: 10)]
class DeliveryAreaController extends Controller
{
    use LoggableTrait;

    /**
     * One level (`filter[parent_id]`, none for the countries) or a search through every level (`filter[search]`), by
     * name. `filter[active]=1` keeps only places a buyer can choose (on, nothing above them off). Each row carries its
     * `label` and `ancestors`.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'filter.parent_id' => ['nullable', 'string', 'max:26'],
            'filter.search' => ['nullable', 'string', 'max:80'],
            'filter.active' => ['nullable', 'boolean'],
        ]);
        $search = trim((string) ($filters['filter']['search'] ?? ''));
        $parentId = $filters['filter']['parent_id'] ?? null;

        $query = DeliveryArea::query()->withCount(['places', 'shopAreas']);
        if ($search !== '') {
            Like::orderByMatch(Like::contains($query, 'delivery_areas.name', $search), 'delivery_areas.name', $search);
        } else {
            $query->where('parent_id', $parentId ?: null);
        }
        if ($request->boolean('filter.active')) {
            $query->usable();
        }

        $places = $query->orderBy('name')->orderBy('id')->paginate(PerPage::from($request))->appends($request->query());
        TreeLineage::apply($places->getCollection(), DeliveryArea::class, DeliveryArea::MAX_DEPTH);

        return DeliveryAreaResource::collection($places);
    }

    /** One place with its trail, and the level its places are usually called (for adding one inside it). */
    public function show(DeliveryArea $deliveryArea): JsonResponse
    {
        $deliveryArea->loadCount(['places', 'shopAreas']);
        TreeLineage::apply([$deliveryArea], DeliveryArea::class, DeliveryArea::MAX_DEPTH);

        return response()->json([
            'data' => new DeliveryAreaResource($deliveryArea),
            'child_level' => $deliveryArea->places()->value('level'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validated($request);
        $parentId = $validated['parent_id'] ?? null;
        if ($parentId !== null && DeliveryArea::query()->findOrFail($parentId)->lineage()->count() >= DeliveryArea::MAX_DEPTH) {
            throw ValidationException::withMessages(['parent_id' => ['A place can be at most '.DeliveryArea::MAX_DEPTH.' levels deep.']]);
        }

        $by = $request->user()->id;
        $place = DeliveryArea::query()->create([...$validated, 'name' => trim($validated['name']), 'is_active' => $validated['is_active'] ?? true, 'created_by' => $by, 'updated_by' => $by]);
        $this->logActivity('delivery_area_added', "Place {$place->label()} added.", ['snapshot' => $this->buildModelSnapshot($place)], $place);

        return response()->json(['message' => "{$place->name} added.", 'data' => new DeliveryAreaResource($place)], 201);
    }

    public function update(Request $request, DeliveryArea $deliveryArea): JsonResponse
    {
        $validated = $this->validated($request, $deliveryArea);
        $before = $this->captureOriginal($deliveryArea);
        $deliveryArea->update([...$validated, 'updated_by' => $request->user()->id]);
        $this->logActivity('delivery_area_updated', "Place {$deliveryArea->label()} updated.", ['changes' => $this->buildChanges($deliveryArea, $before)], $deliveryArea);

        return response()->json(['message' => 'Saved.', 'data' => new DeliveryAreaResource($deliveryArea)]);
    }

    /** Only one nothing points at yet; one in use is switched off instead, so old orders still read. */
    public function destroy(DeliveryArea $deliveryArea): JsonResponse
    {
        $id = $deliveryArea->id;
        $inUse = $deliveryArea->places()->exists()
            || ShopDeliveryArea::query()->where('delivery_area_id', $id)->exists()
            || BuyerAddress::query()->where('delivery_area_id', $id)->exists()
            || Order::query()->where('delivery_area_id', $id)->exists()
            || DeliveryAreaRequest::query()->where('parent_id', $id)->orWhere('delivery_area_id', $id)->exists();
        abort_if($inUse, 422, "{$deliveryArea->name} is in use (by places in it, shops, buyers, orders or requests). Switch it off instead.");

        $label = $deliveryArea->label();
        $snapshot = $this->buildModelSnapshot($deliveryArea);
        $deliveryArea->delete();
        $this->logActivity('delivery_area_deleted', "Place {$label} deleted.", ['snapshot' => $snapshot], $deliveryArea);

        return response()->json(['message' => "{$deliveryArea->name} deleted."]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?DeliveryArea $place = null): array
    {
        $parentId = $place === null ? $request->input('parent_id') : $place->parent_id;

        return $request->validate([
            'parent_id' => $place === null ? ['nullable', 'string', Rule::exists('delivery_areas', 'id')] : ['prohibited'],
            'name' => [$place ? 'sometimes' : 'required', 'string', 'min:2', 'max:80', Rule::unique('delivery_areas', 'name')->where(fn ($q) => $parentId === null ? $q->whereNull('parent_id') : $q->where('parent_id', $parentId))->ignore($place?->id)],
            'level' => [$place ? 'sometimes' : 'required', 'string', 'min:2', 'max:40'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'parent_id.exists' => 'Pick the place it is in.',
            'parent_id.prohibited' => 'A place stays where it is. Add it in the other place and switch this one off.',
            'name.unique' => 'That name is already on the list here.',
            'level.required' => 'Say what level it is, like District or Parish.',
            'latitude.required_with' => 'Give both, or neither.',
            'longitude.required_with' => 'Give both, or neither.',
        ]);
    }
}
