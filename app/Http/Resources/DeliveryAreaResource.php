<?php

namespace App\Http\Resources;

use App\Models\DeliveryArea;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A place (D42). `label`, `depth` and `ancestors` come when TreeLineage was applied to its page; the counts when
 * they were loaded.
 *
 * @mixin DeliveryArea
 */
class DeliveryAreaResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $lineage = $this->getAttribute('tree_ancestors') !== null;

        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'name' => $this->name,
            'level' => $this->level,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'is_active' => $this->is_active,
            'depth' => $this->when($lineage, fn () => $this->getAttribute('tree_depth')),
            'label' => $this->when($lineage, fn () => $this->label()),
            'ancestors' => $this->when($lineage, fn () => $this->getAttribute('tree_ancestors')),
            'places_count' => $this->whenCounted('places'),
            'shops_count' => $this->whenCounted('shopAreas'),
            'updated_at' => $this->updated_at,
        ];
    }
}
