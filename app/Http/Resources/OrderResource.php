<?php

namespace App\Http\Resources;

use App\Enums\Fulfilment;
use App\Enums\ShopOrderStatus;
use App\Models\Order;
use App\Models\ShopOrder;
use App\Models\ShopOrderStatusChange;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order as its buyer sees it: each shop's part with its steps, who brings it or where to collect it. Tracking by
 * phone and number (no buyer token) leaves out the street and directions (`full` false). docs/orders.md.
 *
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    public bool $full = true;

    public function brief(): static
    {
        $this->full = false;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'number' => $this->number,
            'status' => $this->summary(),
            'buyer_name' => $this->buyer_name,
            'buyer_phone' => $this->full ? Phone::local($this->buyer_phone) : Phone::mask($this->buyer_phone),
            'delivery_area_name' => $this->delivery_area_name,
            'street' => $this->when($this->full, $this->street),
            'directions' => $this->when($this->full, $this->directions),
            'note' => $this->when($this->full, $this->note),
            'items_total' => $this->items_total,
            'delivery_total' => $this->delivery_total,
            'total' => $this->total,
            'created_at' => $this->created_at,
            'parts' => $this->shopOrders->map(fn (ShopOrder $part) => [
                'sequence' => $part->sequence,
                'reference' => "{$this->number}-{$part->sequence}",
                'shop' => ['name' => $part->shop->name, 'slug' => $part->shop->slug, 'phone' => Phone::local($part->shop->phone), 'primary' => $part->shop->look()['primary']],
                'status' => $part->status->value,
                'fulfilment' => $part->fulfilment->value,
                'payment_method' => $part->payment_method->value,
                'delivery_fee' => $part->delivery_fee,
                'usual_time' => $part->usual_time,
                'items_total' => $part->items_total,
                'total' => $part->total,
                'confirm_by' => $part->status === ShopOrderStatus::Placed ? $part->confirmBy()->toISOString() : null,
                'can_cancel' => $this->full && $part->status === ShopOrderStatus::Placed,
                'rider' => $part->status === ShopOrderStatus::OutForDelivery ? ['name' => $part->rider_name, 'phone' => Phone::local($part->rider_phone)] : null,
                'collect_from' => $part->fulfilment === Fulfilment::Collect ? [
                    'name' => $part->location->name,
                    'address' => $part->location->address,
                    'area' => $part->location->area,
                    'opening_hours' => $part->location->opening_hours,
                    'phone' => Phone::local($part->location->phone),
                ] : null,
                'items' => OrderItemResource::collection($part->items),
                'steps' => $part->changes->map(fn (ShopOrderStatusChange $c) => ['status' => $c->to_status->value, 'reason' => $c->reason, 'at' => $c->created_at])->values(),
            ])->values(),
        ];
    }
}
