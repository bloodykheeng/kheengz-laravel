<?php

namespace App\Http\Resources;

use App\Models\Payout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Money sent to a shop (docs/payments.md).
 *
 * @mixin Payout
 */
class PayoutResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'shop' => $this->whenLoaded('shop', fn () => ['id' => $this->shop->id, 'name' => $this->shop->name]),
            'gateway' => $this->gateway->value,
            'is_sandbox' => $this->is_sandbox,
            'method' => $this->method->value,
            'destination' => $this->destinationLabel(),
            'account_name' => $this->account_name,
            'amount' => $this->amount,
            'fee' => $this->fee,
            'status' => $this->status->value,
            'attempts' => $this->attempts,
            'provider_reference' => $this->provider_reference,
            'failure_reason' => $this->failure_reason,
            'sent_at' => $this->sent_at,
            'paid_at' => $this->paid_at,
            'failed_at' => $this->failed_at,
            'retried_by' => $this->whenLoaded('retriedBy', fn () => $this->retriedBy?->name),
            'created_at' => $this->created_at,
        ];
    }
}
