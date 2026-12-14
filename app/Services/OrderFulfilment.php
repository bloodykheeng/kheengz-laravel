<?php

namespace App\Services;

use App\Enums\Fulfilment;
use App\Enums\OrderActor;
use App\Enums\ShopOrderStatus;
use App\Models\Rider;
use App\Models\ShopOrder;
use App\Models\ShopOrderStatusChange;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only way a shop order moves on (D40; docs/orders.md). Under a lock on the shop order, so a shop tapping
 * Confirm while the buyer taps Cancel settles one way. Stock follows the step in the same transaction: held while
 * open, sold when the buyer has it, released when it is cancelled or comes back. Each move writes a status change
 * row naming who did it; the buyer and the shop hear about it after the commit (OrderNotices). The money follows in the
 * same transaction too (ShopOrderMoney, D41).
 *
 * A part paid online starts as Awaiting payment: only its payment landing (PaymentService, as Automatic) places it,
 * and only the buyer, Kheengz or the clock cancel it. Once paid, the buyer can no longer cancel it on the site.
 */
class OrderFulfilment
{
    public function __construct(
        private readonly StockLedger $stock,
        private readonly OrderNotices $notices,
        private readonly ShopOrderMoney $money,
    ) {}

    /**
     * `quiet` leaves the notices to the caller (a payment landing tells the buyer once for the whole order). `recorded`
     * is a step taken on the phone app (docs/phone-app.md): the step's id made on the phone, when it happened (already
     * clamped by the caller) and the device.
     *
     * @param  array{rider_id?: string|null, rider_name?: string|null, rider_phone?: string|null, rider_plate?: string|null}  $rider
     * @param  array{id?: string, moved_at?: \DateTimeInterface, device?: string|null}  $recorded
     */
    public function move(ShopOrder $shopOrder, ShopOrderStatus $to, OrderActor $by, ?User $user = null, ?string $reason = null, array $rider = [], bool $quiet = false, array $recorded = []): ShopOrder
    {
        $from = DB::transaction(function () use ($shopOrder, $to, $by, $user, $reason, $rider, $recorded) {
            /** @var ShopOrder $locked */
            $locked = ShopOrder::query()->whereKey($shopOrder->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;

            if (! $from->canMoveTo($to, $locked->fulfilment)) {
                throw ValidationException::withMessages(['status' => [$this->whyNot($locked, $from, $to)]]);
            }
            if ($from === ShopOrderStatus::AwaitingPayment && ($by === OrderActor::Shop || ($to === ShopOrderStatus::Placed && $by !== OrderActor::Automatic))) {
                throw ValidationException::withMessages(['status' => ['It is not paid yet.']]);
            }
            if ($by === OrderActor::Buyer && $locked->isPaidOnline()) {
                throw ValidationException::withMessages(['status' => ['It is paid, so it can no longer be cancelled here. Call the shop.']]);
            }
            if ($by === OrderActor::Buyer && ! in_array($from, [ShopOrderStatus::AwaitingPayment, ShopOrderStatus::Placed], true)) {
                throw ValidationException::withMessages(['status' => ['The shop has confirmed it, so it can no longer be cancelled here. Call the shop.']]);
            }
            if ($to === ShopOrderStatus::Cancelled && $by !== OrderActor::Buyer && $by !== OrderActor::Automatic && blank($reason)) {
                throw ValidationException::withMessages(['reason' => ['Say why, so the buyer knows.']]);
            }

            $changes = ['status' => $to];
            if ($to === ShopOrderStatus::Placed) {
                $changes['placed_at'] = now();
            }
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

            $this->money->moved($locked, $to);

            $change = $locked->changes()->make([
                'from_status' => $from,
                'to_status' => $to,
                'actor' => $by,
                'user_id' => $user?->id,
                'reason' => filled($reason) ? mb_substr((string) $reason, 0, 300) : null,
                'moved_at' => $recorded['moved_at'] ?? now(),
                'device' => $recorded['device'] ?? null,
            ]);
            if (isset($recorded['id'])) {
                $change->setAttribute('id', $recorded['id']);
            }
            $change->save();

            return $from;
        });

        $shopOrder->refresh()->load('order', 'shop', 'location');
        if (! $quiet) {
            $this->notices->moved($shopOrder, $from, $to, $by, $reason);
        }

        return $shopOrder;
    }

    /**
     * Why a step is refused, in words a shop can act on. Most often it reaches Kheengz after someone else moved the
     * order (the buyer cancelled while the shop's phone was offline): say who did what, and why when they said.
     */
    private function whyNot(ShopOrder $order, ShopOrderStatus $from, ShopOrderStatus $to): string
    {
        if ($from === $to) {
            return "It is already {$to->value}.";
        }
        $last = ShopOrderStatusChange::query()->where('shop_order_id', $order->id)->orderByDesc('moved_at')->orderByDesc('id')->first();
        if ($last !== null && $last->to_status === $from && $last->actor !== OrderActor::Shop) {
            $who = match ($last->actor) {
                OrderActor::Buyer => 'The buyer',
                OrderActor::Kheengz => 'Kheengz',
                default => 'Kheengz automatically',
            };
            $why = filled($last->reason) ? " ({$last->reason})" : '';

            return "{$who} marked it {$from->value}{$why} before this reached Kheengz, so it cannot become {$to->value}.";
        }

        return "It is {$from->value} now, so it cannot become {$to->value}.";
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
