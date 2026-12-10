<?php

namespace App\Http\Resources;

use App\Models\Shop;
use App\Support\BusinessDate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Shop */
class ShopResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'vendor_id' => $this->vendor_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'address' => $this->address(),
            'shop_type' => $this->shop_type,
            'description' => $this->description,
            'phone' => $this->phone,
            'email' => $this->email,
            // A business day, sent as the day ("2019-03-01"), so no viewer's clock moves it (D42).
            'in_business_since' => $this->in_business_since === null ? null : BusinessDate::dayOf($this->in_business_since)->toDateString(),
            'status' => $this->status,
            'status_reason' => $this->status_reason,
            'approved_at' => $this->approved_at,
            'commission_bps' => $this->commission_bps,
            'debt_limit_amount' => $this->debt_limit_amount,
            'debt_limit_days' => $this->debt_limit_days,
            'look' => $this->look(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,

            'vendor' => $this->whenLoaded('vendor', fn () => [
                'id' => $this->vendor->id,
                'name' => $this->vendor->name,
                'status' => $this->vendor->status,
            ]),
            'payout_destination_id' => $this->payout_destination_id,
            'payout_destination' => new PayoutDestinationResource($this->whenLoaded('payoutDestination')),
            'locations_count' => $this->whenCounted('locations'),
            'locations' => LocationResource::collection($this->whenLoaded('locations')),
            'reviews' => ShopReviewResource::collection($this->whenLoaded('reviews')),
            'approved_by' => new UserReferenceResource($this->whenLoaded('approvedBy')),
            'created_by' => new UserReferenceResource($this->whenLoaded('createdBy')),
            'updated_by' => new UserReferenceResource($this->whenLoaded('updatedBy')),
        ];
    }
}
