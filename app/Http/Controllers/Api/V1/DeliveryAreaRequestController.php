<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DeliveryAreaRequestStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\DeliveryAreaRequestResource;
use App\Models\DeliveryArea;
use App\Models\DeliveryAreaRequest;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\DeliveryAreaRequestDecided;
use App\Notifications\DeliveryAreaRequested;
use App\Services\Notifier;
use App\Support\Like;
use App\Support\PerPage;
use App\Traits\LoggableTrait;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Requests for a missing place (D42). A shop asks from its Delivery page, naming the place it is in; the Admin adds
 * it (a new place there, or one that already fits) or declines with a reason; whoever asked is told either way.
 * Copied from category requests (D32). docs/orders.md.
 */
#[Group('Orders', 'Shop orders and moving them on.', weight: 10)]
class DeliveryAreaRequestController extends Controller
{
    use LoggableTrait;

    private const WITH = ['shop', 'parent', 'area', 'createdBy', 'decidedBy'];

    /** The Admin sees every request; a vendor's people those of the shops they run. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $visible = DeliveryAreaRequest::query()->when(! $user->can('manage delivery areas'), fn (Builder $q) => $q->whereIn('shop_id', Shop::query()->runBy($user)->select('id')));

        $requests = QueryBuilder::for($visible)
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::exact('shop_id'),
                AllowedFilter::callback('search', fn (Builder $q, $value) => Like::contains($q, 'name', (string) $value)),
            )
            ->allowedSorts('created_at', 'name', 'status')
            ->defaultSort('-created_at')
            ->orderBy('id', 'desc')
            ->with(self::WITH)
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return DeliveryAreaRequestResource::collection($requests);
    }

    public function store(Request $request, Shop $shop, Notifier $notifier): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'parent_id' => ['required', 'string', Rule::exists('delivery_areas', 'id')->where('is_active', true)],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'name.required' => 'Say what the place is called.',
            'parent_id.required' => 'Pick the place it is in, like its district or town.',
        ]);
        $name = trim($validated['name']);
        $lower = mb_strtolower($name);

        $existing = DeliveryArea::query()->where('parent_id', $validated['parent_id'])->whereRaw('lower(name) = ?', [$lower])->first();
        if ($existing) {
            throw ValidationException::withMessages(['name' => ["{$existing->label()} is already on the list. Set your terms there."]]);
        }
        if ($shop->deliveryAreaRequests()->where('status', DeliveryAreaRequestStatus::Pending)->where('parent_id', $validated['parent_id'])->whereRaw('lower(name) = ?', [$lower])->exists()) {
            throw ValidationException::withMessages(['name' => ['You have already asked for this one. We will tell you when it is decided.']]);
        }

        $by = $request->user()->id;
        $placeRequest = $shop->deliveryAreaRequests()->create([...$validated, 'name' => $name, 'status' => DeliveryAreaRequestStatus::Pending, 'created_by' => $by, 'updated_by' => $by]);
        $placeRequest->load(['shop', 'parent']);

        $this->logActivity('delivery_area_requested', "{$shop->name} asked for the place {$placeRequest->name} in {$placeRequest->parent->label()}.", ['snapshot' => $this->buildModelSnapshot($placeRequest)], $placeRequest);
        $notifier->admins(new DeliveryAreaRequested($placeRequest), $request->user());

        return response()->json(['message' => "We will tell you when \"{$placeRequest->name}\" is decided, usually the same day. Until then, terms on {$placeRequest->parent->name} cover it.", 'data' => new DeliveryAreaRequestResource($placeRequest)], 201);
    }

    /**
     * Answer it with a place: a new one made here (name, level, inside the place asked, or another) or one that
     * already fits (`delivery_area_id`).
     */
    public function add(Request $request, DeliveryAreaRequest $deliveryAreaRequest): JsonResponse
    {
        $this->assertPending($deliveryAreaRequest);
        $validated = $request->validate([
            'delivery_area_id' => ['required_without:name', 'nullable', 'string', Rule::exists('delivery_areas', 'id')],
            'name' => ['required_without:delivery_area_id', 'nullable', 'string', 'min:2', 'max:80'],
            'level' => ['required_with:name', 'nullable', 'string', 'min:2', 'max:40'],
            'parent_id' => ['required_with:name', 'nullable', 'string', Rule::exists('delivery_areas', 'id')],
            'answer' => ['nullable', 'string', 'max:500'],
        ], ['level.required_with' => 'Say what level it is, like Parish or Village.']);

        $by = $request->user();
        DB::transaction(function () use ($deliveryAreaRequest, $validated, $by) {
            $placeId = $validated['delivery_area_id'] ?? null;
            if ($placeId === null) {
                $parent = DeliveryArea::query()->findOrFail($validated['parent_id']);
                $name = trim((string) $validated['name']);
                if ($parent->places()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
                    throw ValidationException::withMessages(['name' => ["{$name} is already in {$parent->name}. Choose it instead."]]);
                }
                if ($parent->lineage()->count() >= DeliveryArea::MAX_DEPTH) {
                    throw ValidationException::withMessages(['parent_id' => ['A place can be at most '.DeliveryArea::MAX_DEPTH.' levels deep.']]);
                }
                $made = DeliveryArea::query()->create(['parent_id' => $parent->id, 'name' => $name, 'level' => trim((string) $validated['level']), 'is_active' => true, 'created_by' => $by->id, 'updated_by' => $by->id]);
                $this->logActivity('delivery_area_added', "Place {$made->label()} added for a shop's request.", ['snapshot' => $this->buildModelSnapshot($made)], $made);
                $placeId = $made->id;
            }

            $deliveryAreaRequest->update([
                'status' => DeliveryAreaRequestStatus::Added,
                'delivery_area_id' => $placeId,
                'answer' => $validated['answer'] ?? null,
                'decided_at' => now(),
                'decided_by' => $by->id,
                'updated_by' => $by->id,
            ]);
        });

        return $this->decided($deliveryAreaRequest, 'delivery_area_request_added', 'Added. We told the shop.');
    }

    public function decline(Request $request, DeliveryAreaRequest $deliveryAreaRequest): JsonResponse
    {
        $this->assertPending($deliveryAreaRequest);
        $validated = $request->validate(['answer' => ['required', 'string', 'min:5', 'max:500']], ['answer.required' => 'Tell the shop why, and which place to use instead.']);

        $by = $request->user()->id;
        $deliveryAreaRequest->update([
            'status' => DeliveryAreaRequestStatus::Declined,
            'answer' => $validated['answer'],
            'decided_at' => now(),
            'decided_by' => $by,
            'updated_by' => $by,
        ]);

        return $this->decided($deliveryAreaRequest, 'delivery_area_request_declined', 'Declined. We told the shop why.');
    }

    private function decided(DeliveryAreaRequest $deliveryAreaRequest, string $event, string $message): JsonResponse
    {
        $deliveryAreaRequest->load(self::WITH);
        $this->logActivity($event, "Place request \"{$deliveryAreaRequest->name}\" from {$deliveryAreaRequest->shop->name}: {$deliveryAreaRequest->status->value}.", ['snapshot' => $this->buildModelSnapshot($deliveryAreaRequest)], $deliveryAreaRequest);

        $asker = $deliveryAreaRequest->createdBy;
        if ($asker instanceof User) {
            $asker->notify(new DeliveryAreaRequestDecided($deliveryAreaRequest));
        }

        return response()->json(['message' => $message, 'data' => new DeliveryAreaRequestResource($deliveryAreaRequest)]);
    }

    /** A request already answered (on another screen, a moment ago) is not answered twice. */
    private function assertPending(DeliveryAreaRequest $deliveryAreaRequest): void
    {
        if ($deliveryAreaRequest->status !== DeliveryAreaRequestStatus::Pending) {
            throw ValidationException::withMessages(['status' => ["This request was already {$deliveryAreaRequest->status->value}."]]);
        }
    }
}
