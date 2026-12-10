<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Rider;
use App\Models\Vendor;
use App\Rules\PhoneNumber;
use App\Support\PerPage;
use App\Support\Phone;
use App\Traits\LoggableTrait;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A vendor's boda riders (D7): saved once, picked when an order goes out. A rider who carried an order is switched
 * off, never deleted, so the order still says who took it. docs/orders.md.
 */
#[Group('Orders', 'Shop orders and moving them on.', weight: 10)]
class RiderController extends Controller
{
    use LoggableTrait;

    public function index(Request $request, Vendor $vendor): JsonResponse
    {
        $riders = $vendor->riders()->withCount('shopOrders')
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', '%'.$request->string('search').'%')->orWhere('phone', 'like', '%'.preg_replace('/\D/', '', (string) $request->string('search')).'%')))
            ->when($request->boolean('active'), fn ($q) => $q->where('is_active', true))
            ->orderByDesc('is_active')->orderBy('name')->orderBy('id', 'desc')
            ->paginate(PerPage::from($request))->appends($request->query());

        return response()->json($riders->through(fn (Rider $r) => $this->data($r)));
    }

    public function store(Request $request, Vendor $vendor): JsonResponse
    {
        $validated = $this->validated($request, $vendor);
        $rider = $vendor->riders()->create([...$validated, 'is_active' => true, 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
        $this->logActivity('rider_added', "Rider {$rider->name} added to {$vendor->name}.", ['snapshot' => $this->buildModelSnapshot($rider)], $rider);

        return response()->json(['message' => "{$rider->name} added.", 'data' => $this->data($rider)], 201);
    }

    public function update(Request $request, Rider $rider): JsonResponse
    {
        $this->authorize('manageRiders', $rider->vendor);
        $validated = $this->validated($request, $rider->vendor, $rider);
        $before = $this->captureOriginal($rider);
        $rider->update([...$validated, 'updated_by' => $request->user()->id]);
        $this->logActivity('rider_updated', "Rider {$rider->name} updated.", ['changes' => $this->buildChanges($rider, $before)], $rider);

        return response()->json(['message' => 'Saved.', 'data' => $this->data($rider)]);
    }

    public function destroy(Request $request, Rider $rider): JsonResponse
    {
        $this->authorize('manageRiders', $rider->vendor);
        abort_if($rider->shopOrders()->exists(), 422, "{$rider->name} has carried orders, so they stay on record. Switch them off instead.");

        $snapshot = $this->buildModelSnapshot($rider);
        $rider->delete();
        $this->logActivity('rider_deleted', "Rider {$rider->name} removed.", ['snapshot' => $snapshot], $rider);

        return response()->json(['message' => "{$rider->name} removed."]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Vendor $vendor, ?Rider $rider = null): array
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => Phone::international($request->input('phone')) ?? $request->input('phone')]);
        }

        return $request->validate([
            'name' => [$rider ? 'sometimes' : 'required', 'string', 'min:2', 'max:120'],
            'phone' => [$rider ? 'sometimes' : 'required', 'string', new PhoneNumber, Rule::unique('riders', 'phone')->where('vendor_id', $vendor->id)->ignore($rider?->id)],
            'plate' => ['nullable', 'string', 'max:20'],
            'is_active' => ['sometimes', 'boolean'],
        ], ['phone.unique' => 'You already have a rider with this number.']);
    }

    /** @return array<string, mixed> */
    private function data(Rider $rider): array
    {
        return [
            'id' => $rider->id,
            'vendor_id' => $rider->vendor_id,
            'name' => $rider->name,
            'phone' => $rider->phone,
            'plate' => $rider->plate,
            'is_active' => $rider->is_active,
            'orders_count' => $rider->shop_orders_count ?? $rider->shopOrders()->count(),
            'created_at' => $rider->created_at,
        ];
    }
}
