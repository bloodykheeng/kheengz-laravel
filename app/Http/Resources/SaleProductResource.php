<?php

namespace App\Http\Resources;

use App\Models\PriceBreak;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Support\Quantity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A shop's product as the phone app needs it to record a sale offline (D49): what it is called, each variant with its
 * unit, price and quantity breaks, and how many were free when it was sent (a hint: Kheengz checks the stock when the
 * sale arrives). Not the editor's full shape.
 *
 * @mixin Product
 */
class SaleProductResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'shop_id' => $this->shop_id,
            'shop_name' => $this->whenLoaded('shop', fn () => $this->shop->name),
            'name' => $this->name,
            'status' => $this->status->value,
            'photo_url' => $this->whenLoaded('photos', fn () => $this->photos->first()?->thumbUrl()),
            'variants' => $this->whenLoaded('variants', fn () => $this->variants->map(fn (ProductVariant $v) => [
                'id' => $v->id,
                'label' => $v->label(),
                'price' => $v->price,
                'price_breaks' => $v->priceBreaks->map(fn (PriceBreak $b) => ['min_quantity' => (string) $b->min_quantity, 'unit_price' => $b->unit_price])->values(),
                'unit' => ['name' => $v->unit->name, 'plural' => $v->unit->plural, 'allows_decimals' => (bool) $v->unit->allows_decimals],
                'track_stock' => (bool) $v->track_stock,
                'free' => $v->track_stock
                    ? Quantity::fromMilli(max(0, $v->stockLevels->sum(fn (StockLevel $l) => Quantity::toMilli($l->on_hand) - Quantity::toMilli($l->reserved))))
                    : null,
            ])->values()),
            'updated_at' => $this->updated_at,
        ];
    }
}
