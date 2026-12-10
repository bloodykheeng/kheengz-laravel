<?php

namespace App\Http\Resources;

use App\Models\ShopDeliveryArea;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A shop's terms on a place (D42), with the place named as buyers read it (its `area` loaded, with TreeLineage applied).
 *
 * @mixin ShopDeliveryArea
 */
class ShopDeliveryAreaResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'delivery_area_id' => $this->delivery_area_id,
            'delivers' => $this->delivers,
            'fee' => $this->fee,
            'usual_time' => $this->usual_time,
            'allows_pay_on_delivery' => $this->allows_pay_on_delivery,
            'pay_on_delivery_up_to' => $this->pay_on_delivery_up_to,
            'place' => $this->whenLoaded('area', fn () => [
                'id' => $this->area->id,
                'name' => $this->area->name,
                'level' => $this->area->level,
                'label' => $this->area->label(),
                'is_active' => $this->area->is_active,
            ]),
            'updated_at' => $this->updated_at,
        ];
    }
}
