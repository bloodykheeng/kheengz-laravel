<?php

namespace App\Http\Resources;

use App\Models\DeliveryAreaRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DeliveryAreaRequest */
class DeliveryAreaRequestResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'shop_id' => $this->shop_id,
            'name' => $this->name,
            'parent_id' => $this->parent_id,
            'note' => $this->note,
            'status' => $this->status,
            'delivery_area_id' => $this->delivery_area_id,
            'answer' => $this->answer,
            'decided_at' => $this->decided_at,
            'created_at' => $this->created_at,
            'shop' => $this->whenLoaded('shop', fn () => ['id' => $this->shop->id, 'name' => $this->shop->name]),
            'parent' => $this->whenLoaded('parent', fn () => ['id' => $this->parent->id, 'name' => $this->parent->name, 'level' => $this->parent->level, 'label' => $this->parent->label()]),
            'area' => $this->whenLoaded('area', fn () => $this->area ? ['id' => $this->area->id, 'name' => $this->area->name, 'label' => $this->area->label()] : null),
            'created_by' => new UserReferenceResource($this->whenLoaded('createdBy')),
            'decided_by' => new UserReferenceResource($this->whenLoaded('decidedBy')),
        ];
    }
}
