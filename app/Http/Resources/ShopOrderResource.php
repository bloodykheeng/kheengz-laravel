<?php

namespace App\Http\Resources;

use App\Enums\Fulfilment;
use App\Enums\OrderActor;
use App\Enums\ShopOrderStatus;
use App\Models\ShopOrder;
use App\Models\ShopOrderStatusChange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A shop order as its shop and Kheengz see it (dashboard), with the buyer and the address to deliver to. The buyer's
 * own view is OrderResource. docs/orders.md.
 *
 * @mixin ShopOrder
 */
class ShopOrderResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $order = $this->order;

        return [
            'id' => $this->id,
            'reference' => $this->reference(),
            'order_number' => $order->number,
            'sequence' => $this->sequence,
            'status' => $this->status->value,
            'next' => array_map(fn (ShopOrderStatus $s) => $s->value, $this->status->next($this->fulfilment)),
            'fulfilment' => $this->fulfilment->value,
            'payment_method' => $this->payment_method->value,
            'paid_at' => $this->paid_at,
            'refund_due' => $this->refund_due,
            'refunded_at' => $this->refunded_at,
            'refund_reference' => $this->refund_reference,
            'refunded_by' => $this->whenLoaded('refundedBy', fn () => $this->refundedBy?->name),
            'payment' => $order->relationLoaded('latestPayment') && $order->latestPayment !== null ? [
                'gateway' => $order->latestPayment->gateway->value,
                'method' => $order->latestPayment->method->value,
                'phone' => $order->latestPayment->phone,
                'provider_reference' => $order->latestPayment->provider_reference,
            ] : null,
            'delivery_fee' => $this->delivery_fee,
            'usual_time' => $this->usual_time,
            'items_total' => $this->items_total,
            'total' => $this->total,
            'items_count' => $this->whenCounted('items'),
            'confirm_by' => $this->status === ShopOrderStatus::Placed ? $this->confirmBy()->toISOString() : null,
            'reminded_at' => $this->reminded_at,
            'rider' => $this->rider_name === null ? null : ['id' => $this->rider_id, 'name' => $this->rider_name, 'phone' => $this->rider_phone],
            'shop' => $this->whenLoaded('shop', fn () => ['id' => $this->shop->id, 'name' => $this->shop->name, 'slug' => $this->shop->slug, 'vendor_id' => $this->shop->vendor_id, 'phone' => $this->shop->phone]),
            'location' => $this->whenLoaded('location', fn () => ['id' => $this->location->id, 'name' => $this->location->name, 'address' => $this->location->address, 'area' => $this->location->area]),
            'buyer' => [
                'name' => $order->buyer_name,
                'phone' => $order->buyer_phone,
                'email' => $order->buyer_email,
            ],
            // How it came (D49), and for a sale the shop recorded, when it happened (the phone's time).
            'channel' => $order->channel->value,
            'recorded_at' => $order->recorded_at,
            'delivery' => $this->fulfilment === Fulfilment::Delivery ? [
                'area' => $order->delivery_area_name,
                'street' => $order->street,
                'directions' => $order->directions,
                'latitude' => $order->latitude,
                'longitude' => $order->longitude,
            ] : null,
            'note' => $order->note,
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'changes' => $this->whenLoaded('changes', fn () => $this->changes->map(fn (ShopOrderStatusChange $c) => [
                'id' => $c->id,
                'from' => $c->from_status?->value,
                'to' => $c->to_status->value,
                'actor' => $c->actor->value,
                'by' => $c->actor === OrderActor::Shop || $c->actor === OrderActor::Kheengz ? $c->user?->name : null,
                'reason' => $c->reason,
                // When it happened (a step taken offline on the phone keeps the phone's time), and when it reached Kheengz.
                'at' => $c->moved_at,
                'reached_at' => $c->created_at,
                'device' => $c->device,
            ])->values()),
            // When the shop got it: at once for pay on delivery, once paid for a part paid online.
            'placed_at' => $this->placed_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
