<?php

namespace App\Http\Resources;

use App\Models\ShopLedgerEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of a shop's money, signed (docs/payments.md).
 *
 * @mixin ShopLedgerEntry
 */
class ShopLedgerEntryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'amount' => $this->amount,
            'shop_order' => $this->whenLoaded('shopOrder', fn () => $this->shopOrder === null ? null : ['id' => $this->shopOrder->id, 'reference' => $this->shopOrder->reference()]),
            'payout_id' => $this->payout_id,
            'payment_id' => $this->payment_id,
            'note' => $this->note,
            'created_at' => $this->created_at,
        ];
    }
}
