<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Models\ShopHomeSection;
use App\Models\ShopHomeSectionItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A homepage block as its vendor edits it: every field, its picked products and its questions.
 *
 * @mixin ShopHomeSection
 */
class ShopHomeSectionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'title' => $this->title,
            'body' => $this->body,
            'image_url' => $this->imageUrl(),
            'product_source' => $this->product_source,
            'shop_section_id' => $this->shop_section_id,
            'ends_at' => $this->ends_at,
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
            'products' => $this->whenLoaded('products', fn () => $this->products->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name, 'status' => $p->status])->values()),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (ShopHomeSectionItem $i) => ['question' => $i->question, 'answer' => $i->answer])->values()),
            'updated_at' => $this->updated_at,
        ];
    }
}
