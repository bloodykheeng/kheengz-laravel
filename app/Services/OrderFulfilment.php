<?php

namespace App\Services;

use App\Enums\Fulfilment;
use App\Enums\OrderActor;
use App\Enums\ShopOrderStatus;
use App\Models\Rider;
use App\Models\ShopOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only way a shop order moves on (D40; docs/orders.md). Under a lock on the shop order, so a shop tapping
 * Confirm while the buyer taps Cancel settles one way. Stock follows the step in the same transaction: held while
 * open, sold when the buyer has it, released when it is cancelled or comes back. Each move writes a status change
 * row naming who did it; the buyer and the shop hear about it after the commit (OrderNotices).
 */
class OrderFulfilment
{
    public function __construct(
        private readonly StockLedger $stock,
        private readonly OrderNotices $notices,
    ) {}

    /**
     * @param  array{rider_id?: string|null, rider_name?: string|null, rider_phone?: string|null, rider_plate?: string|null}  $rider
     */
    public function move(ShopOrder $shopOrder, ShopOrderStatus $to, OrderActor $by, ?User $user = null, ?string $reason = null, array $rider = []): ShopOrder
    {
        $from = DB::transaction(function () use ($shopOrder, $to, $by, $user, $reason, $rider) {
            /** @var ShopOrder $locked */
            $locked = ShopOrder::query()->whereKey($shopOrder->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;

            if (! $from->canMoveTo($to, $locked->fulfilment)) {
                throw ValidationException::withMessages(['status' => [$from === $to ? "It is already {$to->value}." : "A {$from->value} order cannot become {$to->value}."]]);
            }
            if ($by === OrderActor::Buyer && $from !== ShopOrderStatus::Placed) {
                throw ValidationException::withMessages(['status' => ['The shop has confirmed it, so it can no longer be cancelled here. Call the shop.']]);
            }
            if ($to === ShopOrderStatus::Cancelled && $by !== OrderActor::Buyer && $by !== OrderActor::Automatic && blank($reason)) {
                throw ValidationException::withMessages(['reason' => ['Say why, so the buyer knows.']]);
            }

            $changes = ['status' => $to];
            if ($to === ShopOrderStatus::OutForDelivery) {
                $chosen = $this->rider($locked, $rider, $user);
                $changes += ['rider_id' => $chosen->id, 'rider_name' => $chosen->name, 'rider_phone' => $chosen->phone];
            }
            $locked->forceFill($changes)->save();

            $locked->loadMissing('items.variant', 'location');
            foreach ($locked->items as $item) {
                match (true) {
                    $to->isCompleted() => $this->stock->sell($item->variant, $locked->location, $item->quantity, 'shop_order', $locked->id),
                    $to === ShopOrderStatus::Cancelled, $to === ShopOrderStatus::Returned => $this->stock->release($item->variant, $locked->location, $item->quantity, 'shop_order', $locked->id),
                    default => null,
                };
            }

            $locked->changes()->create([
                'from_status' => $from,
                'to_status' => $to,
                'actor' => $by,
                'user_id' => $user?->id,
                'reason' => filled($reason) ? mb_substr((string) $reason, 0, 300) : null,
            ]);

            return $from;
        });

        $shopOrder->refresh()->load('order', 'shop', 'location');
        $this->notices->moved($shopOrder, $to, $by, $reason);

        return $shopOrder;
    }

    /**
     * The rider taking it out: one of the vendor's saved riders, or a new one saved for next time (D7).
     *
     * @param  array{rider_id?: string|null, rider_name?: string|null, rider_phone?: string|null, rider_plate?: string|null}  $input
     */
    private function rider(ShopOrder $shopOrder, array $input, ?User $user): Rider
    {
        if ($shopOrder->fulfilment !== Fulfilment::Delivery) {
            throw ValidationException::withMessages(['status' => ['Only a delivery goes out with a rider.']]);
        }
        $vendorId = $shopOrder->shop()->value('vendor_id');

        if (filled($input['rider_id'] ?? null)) {
            $rider = Rider::query()->where('vendor_id', $vendorId)->where('is_active', true)->find($input['rider_id']);
            if ($rider === null) {
                throw ValidationException::withMessages(['rider_id' => ['Pick one of your riders.']]);
            }

            return $rider;
        }

        if (blank($input['rider_name'] ?? null) || blank($input['rider_phone'] ?? null)) {
            throw ValidationException::withMessages(['rider_id' => ['Pick the rider taking it, or add one.']]);
        }

        $rider = Rider::query()->firstOrNew(['vendor_id' => $vendorId, 'phone' => $input['rider_phone']]);
        $rider->fill(['name' => trim((string) $input['rider_name']), 'plate' => $input['rider_plate'] ?? $rider->plate, 'is_active' => true]);
        if (! $rider->exists) {
            $rider->created_by = $user?->id;
        }
        $rider->updated_by = $user?->id;
        $rider->save();

        return $rider;
    }
}
