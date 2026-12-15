<?php

namespace App\Http\Resources;

use App\Models\Location;
use App\Models\PriceBreak;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\ProductOption;
use App\Models\ProductOptionValue;
use App\Models\ProductPhoto;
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
            // What the product form edits on the phone (plan step 3), in the shape ProductController takes back.
            'category' => $this->whenLoaded('category', fn () => ['id' => $this->category->id, 'name' => $this->category->name]),
            'description' => $this->description,
            'collect_only' => (bool) $this->collect_only,
            'blocked_reason' => $this->blocked_reason,
            'published_at' => $this->published_at,
            'section_ids' => $this->whenLoaded('sections', fn () => $this->sections->pluck('id')->values()),
            'attributes' => $this->whenLoaded('attributeValues', fn () => $this->attributeValues->map(fn (ProductAttributeValue $v) => [
                'attribute_id' => $v->product_attribute_id,
                'option_id' => $v->product_attribute_option_id,
                'number' => $v->value_number === null ? null : ProductAttributeValue::trimNumber((string) $v->value_number),
                'text' => $v->value_text,
            ])->values()),
            'options' => $this->whenLoaded('options', fn () => $this->options->map(fn (ProductOption $o) => ['name' => $o->name, 'values' => $o->values->pluck('value')->values()])->values()),
            'photo_url' => $this->whenLoaded('photos', fn () => $this->photos->first()?->thumbUrl()),
            // Every photo, for the product's page on the phone (the files are fetched when shown, never in the sync).
            'photos' => $this->whenLoaded('photos', fn () => $this->photos->map(fn (ProductPhoto $ph) => ['id' => $ph->id, 'url' => $ph->url(), 'thumb_url' => $ph->thumbUrl()])->values()),
            // The shop's places that hold stock, so stock is added, counted or moved offline.
            'locations' => $this->whenLoaded('shop', fn () => $this->shop->relationLoaded('locations') ? $this->shop->locations->map(fn (Location $l) => ['id' => $l->id, 'name' => $l->name, 'is_default' => (bool) $l->is_default])->values() : []),
            'variants' => $this->whenLoaded('variants', fn () => $this->variants->map(fn (ProductVariant $v) => [
                'id' => $v->id,
                'label' => $v->label(),
                // In the options' order, the way the form sends them back.
                'option_values' => $v->optionValues->sortBy(fn (ProductOptionValue $ov) => $ov->option->position)->pluck('value')->values(),
                'sku' => $v->sku,
                'barcode' => $v->barcode,
                'unit_id' => $v->unit_id,
                'compare_at_price' => $v->compare_at_price,
                'weight_grams' => $v->weight_grams,
                'is_active' => (bool) $v->is_active,
                'price' => $v->price,
                'price_breaks' => $v->priceBreaks->map(fn (PriceBreak $b) => ['min_quantity' => (string) $b->min_quantity, 'unit_price' => $b->unit_price])->values(),
                'unit' => ['name' => $v->unit->name, 'plural' => $v->unit->plural, 'allows_decimals' => (bool) $v->unit->allows_decimals],
                'track_stock' => (bool) $v->track_stock,
                'low_stock_at' => $v->low_stock_at,
                'on_hand' => $v->track_stock ? Quantity::fromMilli($v->stockLevels->sum(fn (StockLevel $l) => Quantity::toMilli($l->on_hand))) : null,
                // Each place's figures: on hand, and held for orders.
                'levels' => $v->stockLevels->map(fn (StockLevel $l) => ['location_id' => $l->location_id, 'on_hand' => Quantity::fromMilli(Quantity::toMilli($l->on_hand)), 'reserved' => Quantity::fromMilli(Quantity::toMilli($l->reserved))])->values(),
                'free' => $v->track_stock
                    ? Quantity::fromMilli(max(0, $v->stockLevels->sum(fn (StockLevel $l) => Quantity::toMilli($l->on_hand) - Quantity::toMilli($l->reserved))))
                    : null,
            ])->values()),
            'updated_at' => $this->updated_at,
        ];
    }
}
