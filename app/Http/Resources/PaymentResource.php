<?php

namespace App\Http\Resources;

use App\Models\Payment;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment attempt as the Admin reconciles it against the gateways' statements (docs/payments.md).
 *
 * @mixin Payment
 */
class PaymentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'purpose' => $this->purpose->value,
            'order' => $this->whenLoaded('order', fn () => $this->order === null ? null : ['number' => $this->order->number, 'buyer_name' => $this->order->buyer_name]),
            'shop' => $this->whenLoaded('shop', fn () => $this->shop === null ? null : ['id' => $this->shop->id, 'name' => $this->shop->name]),
            'gateway' => $this->gateway->value,
            'is_sandbox' => $this->is_sandbox,
            'method' => $this->method->value,
            'phone' => Phone::local($this->phone),
            'amount' => $this->amount,
            'gateway_fee' => $this->gateway_fee,
            'status' => $this->status->value,
            'provider_reference' => $this->provider_reference,
            'provider_code' => $this->provider_code,
            'failure_reason' => $this->failure_reason,
            'is_duplicate' => $this->is_duplicate,
            'refund_due' => $this->refundDue(),
            'paid_at' => $this->paid_at,
            'refunded_at' => $this->refunded_at,
            'refund_reference' => $this->refund_reference,
            'refunded_by' => $this->whenLoaded('refundedBy', fn () => $this->refundedBy?->name),
            'created_at' => $this->created_at,
        ];
    }
}
