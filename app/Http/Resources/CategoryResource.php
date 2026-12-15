<?php

namespace App\Http\Resources;

use App\Models\Category;
use App\Models\ProductAttribute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A category, with where it sits (depth, path, ancestors). Lists come a level or a search at a time (D42).
 *
 * @mixin Category
 */
class CategoryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'icon' => $this->icon,
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
            // Worked out for a page at a time by TreeLineage; one at a time otherwise.
            'depth' => $depth = $this->getAttribute('tree_depth') ?? $this->depth(),
            // Whether a category may go inside it: the depth limit lives in config/catalogue.php (D53), not in screens.
            'can_hold_more' => $depth < Category::maxDepth(),
            'path' => $this->getAttribute('tree_path') ?? $this->path(),
            // The categories above it, top first ([{id, name}]): breadcrumbs. Only where TreeLineage ran.
            'ancestors' => $this->when($this->getAttribute('tree_ancestors') !== null, fn () => $this->getAttribute('tree_ancestors')),
            'products_count' => $this->whenCounted('products'),
            'children_count' => $this->whenCounted('children'),
            // Its own attributes (the Admin's screen); `effective_attributes` adds its parents' (the product form).
            'attributes' => $this->whenLoaded('productAttributes', fn () => $this->productAttributes->map(fn (ProductAttribute $a) => [
                ...(new ProductAttributeResource($a))->toArray($request),
                'is_required' => (bool) $a->getRelationValue('pivot')?->getAttribute('is_required'),
            ])),
            'effective_attributes' => $this->when($this->relationLoaded('effectiveAttributes'), fn () => collect($this->getRelation('effectiveAttributes'))->map(fn (ProductAttribute $a) => [
                ...(new ProductAttributeResource($a))->toArray($request),
                'is_required' => (bool) $a->getAttribute('is_required'),
                'from_category_id' => $a->getAttribute('from_category_id'),
            ])),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
