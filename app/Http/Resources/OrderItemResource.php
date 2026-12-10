<?php

namespace App\Http\Resources;

use App\Models\OrderItem;
use App\Support\Quantity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OrderItem */
class OrderItemResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product_variant_id' => $this->product_variant_id,
            'product_name' => $this->product_name,
            'product_slug' => $this->whenLoaded('product', fn () => $this->product->slug),
            'photo_url' => $this->whenLoaded('product', fn () => $this->product->relationLoaded('photos') ? $this->product->photos->first()?->thumbUrl() : null),
            'variant_label' => $this->variant_label,
            'quantity' => Quantity::tidy($this->quantity),
            'unit_name' => $this->unit_name,
            'unit_plural' => $this->unit_plural,
            'unit_price' => $this->unit_price,
            'regular_unit_price' => $this->regular_unit_price,
            'line_total' => $this->line_total,
        ];
    }
}
