<?php

namespace App\Http\Resources;

use App\Models\ShopSection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ShopSection */
class ShopSectionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'shop_id' => $this->shop_id,
            // The section it sits in, and where it is ("Audio › Earphones"), D53.
            'parent_id' => $this->parent_id,
            'path' => $this->resource->getAttribute('path_text') ?? $this->resource->path(),
            'depth' => $depth = $this->resource->getAttribute('depth_value') ?? count($this->resource->lineage()),
            // Whether a section may go inside it: the limit lives in config/catalogue.php, not in screens.
            'can_hold_more' => $depth < ShopSection::maxDepth(),
            'name' => $this->name,
            'slug' => $this->slug,
            'photo_url' => $this->photoUrl(),
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
            'products_count' => $this->whenCounted('products'),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
