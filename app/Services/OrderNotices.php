<?php

namespace App\Services;

use App\Enums\Fulfilment;
use App\Enums\OrderActor;
use App\Enums\PaymentMethod;
use App\Enums\ShopOrderStatus;
use App\Jobs\SendSmsJob;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ShopOrder;
use App\Notifications\OrderCancelled;
use App\Notifications\OrderNeedsConfirming;
use App\Notifications\OrderPlaced;
use App\Support\Phone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * Who hears about an order and how (D40; docs/orders.md). The buyer has no account, so they hear by SMS at each
 * step that asks something of them; the shop hears in the bell (its people) and by SMS to the shop's phone when an
 * order lands or waits. Everything is queued, so placing or moving an order never waits on a gateway.
 *
 * A part paid online is not news to anyone until its payment lands (D41): placing the order tells only the shops paid
 * on delivery, and the payment tells the buyer and the rest.
 */
class OrderNotices
{
    public function placed(Order $order): void
    {
        $placed = $order->shopOrders->filter(fn (ShopOrder $s) => $s->status === ShopOrderStatus::Placed)->values();
        if ($placed->isEmpty()) {
            return;
        }
        $shops = $placed->map(fn (ShopOrder $s) => $s->shop->name)->implode(', ');
        $this->sms($order->buyer_phone, "Kheengz: we got your order {$order->number} from {$shops}, UGX ".number_format((int) $placed->sum('total')).' to pay on delivery. The shop will confirm it soon. Track it: '.$this->trackLink($order));
        $this->tellShops($placed);
    }

    /**
     * An order the shop took by phone call or WhatsApp and recorded on the app (D49): the buyer gets its number, what
     * to pay and the tracking link. The shop recorded it itself, so it is not told.
     */
    public function recorded(Order $order): void
    {
        $part = $order->shopOrders->first();
        if ($part === null) {
            return;
        }
        $toPay = $part->payment_method === PaymentMethod::OnDelivery
            ? 'UGX '.number_format($part->total).($part->fulfilment === Fulfilment::Delivery ? ' to pay on delivery' : ' to pay when you collect')
            : 'UGX '.number_format($part->total).', paid';
        $this->sms($order->buyer_phone, "Kheengz: {$part->shop->name} recorded your order {$order->number}, {$toPay}. Track it: ".$this->trackLink($order));
    }

    /**
     * The payment for these parts landed: the buyer gets a receipt, and the shops hear of the orders now.
     *
     * @param  Collection<int, ShopOrder>  $parts
     */
    public function paid(Order $order, Collection $parts, Payment $payment): void
    {
        $shops = $parts->map(fn (ShopOrder $s) => $s->shop->name)->implode(', ');
        $this->sms($order->buyer_phone, 'Kheengz: we got your payment of UGX '.number_format($payment->amount)." for order {$order->number} from {$shops}. The shop will confirm it soon. Track it: ".$this->trackLink($order));
        $this->tellShops($parts);
    }

    /** @param  Collection<int, ShopOrder>  $parts */
    private function tellShops(Collection $parts): void
    {
        foreach ($parts as $shopOrder) {
            $paid = $shopOrder->payment_method->isOnline() ? ' Paid online.' : '';
            Notification::send($shopOrder->shop->people(), new OrderPlaced($shopOrder));
            $this->sms($shopOrder->shop->phone, "Kheengz: new order {$shopOrder->reference()}, UGX ".number_format($shopOrder->total).".{$paid} Confirm it within ".ShopOrder::CANCEL_AFTER_HOURS.' hours: '.$this->dashboardLink($shopOrder));
        }
    }

    /** After a shop order moved on: the buyer hears what it means for them, the shop hears when it did not do it. */
    public function moved(ShopOrder $shopOrder, ShopOrderStatus $from, ShopOrderStatus $to, OrderActor $by, ?string $reason): void
    {
        $order = $shopOrder->order;
        $ref = $shopOrder->reference();
        $shop = $shopOrder->shop->name;
        $refund = $shopOrder->refund_due > 0 ? ' You paid for it, so Kheengz will send UGX '.number_format($shopOrder->refund_due).' back to you.' : '';
        $toPay = $shopOrder->payment_method === PaymentMethod::OnDelivery ? ' Pay UGX '.number_format($shopOrder->total).($shopOrder->fulfilment === Fulfilment::Delivery ? ' on delivery.' : ' when you collect.') : '';

        $message = match ($to) {
            ShopOrderStatus::Confirmed => "Kheengz: {$shop} confirmed your order {$ref}.".match (true) {
                $shopOrder->fulfilment === Fulfilment::Collect => ' We will tell you when it is ready to collect.',
                filled($shopOrder->usual_time) => " Usual delivery time: {$shopOrder->usual_time}.",
                default => ' We will tell you when it is on its way.',
            },
            ShopOrderStatus::OutForDelivery => "Kheengz: your order {$ref} from {$shop} is on its way with {$shopOrder->rider_name}, ".Phone::local($shopOrder->rider_phone).".{$toPay}",
            ShopOrderStatus::ReadyForCollection => "Kheengz: your order {$ref} is ready to collect at {$shop}, {$shopOrder->location->name}, {$shopOrder->location->address}.{$toPay}",
            ShopOrderStatus::Cancelled => match (true) {
                $by === OrderActor::Buyer => null,
                $by === OrderActor::Automatic && $from === ShopOrderStatus::AwaitingPayment => "Kheengz: your order {$ref} from {$shop} was not paid within the hour, so it is cancelled.",
                $by === OrderActor::Automatic => "Kheengz: {$shop} did not confirm your order {$ref} in time, so it is cancelled. Sorry.{$refund}",
                $by === OrderActor::Kheengz => "Kheengz: we cancelled your order {$ref} from {$shop}.".($reason ? " Reason: {$reason}" : '').$refund,
                default => "Kheengz: {$shop} cannot fill your order {$ref}, so it is cancelled.".($reason ? " Reason: {$reason}" : '').$refund,
            },
            ShopOrderStatus::Returned => $refund === '' ? null : "Kheengz: your order {$ref} from {$shop} came back to the shop.{$refund}",
            default => null,
        };
        if ($message !== null) {
            $this->sms($order->buyer_phone, $message);
        }

        // A part that was never paid was never news to the shop.
        if ($to === ShopOrderStatus::Cancelled && $by !== OrderActor::Shop && $from !== ShopOrderStatus::AwaitingPayment) {
            Notification::send($shopOrder->shop->people(), new OrderCancelled($shopOrder, $by, $reason));
        }
    }

    public function reminder(ShopOrder $shopOrder): void
    {
        Notification::send($shopOrder->shop->people(), new OrderNeedsConfirming($shopOrder));
        $this->sms($shopOrder->shop->phone, "Kheengz: order {$shopOrder->reference()} is still waiting. Confirm it or it is cancelled after ".ShopOrder::CANCEL_AFTER_HOURS.' hours: '.$this->dashboardLink($shopOrder));
    }

    public function trackLink(Order $order): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/track?order='.$order->number;
    }

    private function dashboardLink(ShopOrder $shopOrder): string
    {
        return rtrim((string) config('app.frontend_url'), '/')."/dashboard/orders/{$shopOrder->id}";
    }

    private function sms(?string $phone, string $message): void
    {
        if (filled($phone)) {
            SendSmsJob::dispatch((string) $phone, $message)->afterCommit();
        }
    }
}
