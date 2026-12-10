<?php

namespace App\Http\Resources;

use App\Enums\Fulfilment;
use App\Enums\PaymentStatus;
use App\Enums\ShopOrderStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PlatformSettings;
use App\Models\ShopOrder;
use App\Models\ShopOrderStatusChange;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order as its buyer sees it: each shop's part with its steps, who brings it or where to collect it. Tracking by
 * phone and number (no buyer token) leaves out the street and directions (`full` false). docs/orders.md.
 *
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    public bool $full = true;

    public function brief(): static
    {
        $this->full = false;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'number' => $this->number,
            'status' => $this->summary(),
            'buyer_name' => $this->buyer_name,
            'buyer_phone' => $this->full ? Phone::local($this->buyer_phone) : Phone::mask($this->buyer_phone),
            'delivery_area_name' => $this->delivery_area_name,
            'street' => $this->when($this->full, $this->street),
            'directions' => $this->when($this->full, $this->directions),
            'note' => $this->when($this->full, $this->note),
            'items_total' => $this->items_total,
            'delivery_total' => $this->delivery_total,
            'total' => $this->total,
            'to_pay_online' => $this->toPayOnline(),
            // The latest online payment, for the waiting screen. Tracking without the token shows only its state.
            'payment' => $this->whenLoaded('latestPayment', fn () => $this->paymentData($this->latestPayment)),
            // The wallets a retry may use; card goes through MarzPay.
            'pay_gateways' => $this->toPayOnline() > 0 ? PlatformSettings::current()->onlineGateways() : [],
            'pay_by' => $this->toPayOnline() > 0 ? $this->created_at->copy()->addMinutes((int) config('payments.unpaid_cancel_after_minutes'))->toISOString() : null,
            'created_at' => $this->created_at,
            'parts' => $this->shopOrders->map(fn (ShopOrder $part) => [
                'sequence' => $part->sequence,
                'reference' => "{$this->number}-{$part->sequence}",
                'shop' => ['name' => $part->shop->name, 'slug' => $part->shop->slug, 'phone' => Phone::local($part->shop->phone), 'primary' => $part->shop->look()['primary']],
                'status' => $part->status->value,
                'fulfilment' => $part->fulfilment->value,
                'payment_method' => $part->payment_method->value,
                'paid_at' => $part->paid_at,
                'refund_due' => $part->refund_due,
                'refunded_at' => $part->refunded_at,
                'delivery_fee' => $part->delivery_fee,
                'usual_time' => $part->usual_time,
                'items_total' => $part->items_total,
                'total' => $part->total,
                'confirm_by' => $part->status === ShopOrderStatus::Placed ? $part->confirmBy()->toISOString() : null,
                'can_cancel' => $this->full && in_array($part->status, [ShopOrderStatus::AwaitingPayment, ShopOrderStatus::Placed], true) && ! $part->isPaidOnline(),
                'rider' => $part->status === ShopOrderStatus::OutForDelivery ? ['name' => $part->rider_name, 'phone' => Phone::local($part->rider_phone)] : null,
                'collect_from' => $part->fulfilment === Fulfilment::Collect ? [
                    'name' => $part->location->name,
                    'address' => $part->location->address,
                    'area' => $part->location->area,
                    'opening_hours' => $part->location->opening_hours,
                    'phone' => Phone::local($part->location->phone),
                ] : null,
                'items' => OrderItemResource::collection($part->items),
                'steps' => $part->changes->map(fn (ShopOrderStatusChange $c) => ['status' => $c->to_status->value, 'reason' => $c->reason, 'at' => $c->created_at])->values(),
            ])->values(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function paymentData(?Payment $payment): ?array
    {
        if ($payment === null) {
            return null;
        }

        return [
            'id' => $payment->id,
            'status' => $payment->status->value,
            'gateway' => $payment->gateway->value,
            'method' => $payment->method->value,
            'amount' => $payment->amount,
            'failure_reason' => $payment->failure_reason,
            'is_sandbox' => $payment->is_sandbox,
            'phone' => $this->full ? Phone::local($payment->phone) : Phone::mask($payment->phone),
            'redirect_url' => $this->full && $payment->status === PaymentStatus::Pending ? $payment->redirect_url : null,
            'created_at' => $payment->created_at,
        ];
    }
}
