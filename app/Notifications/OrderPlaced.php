<?php

namespace App\Notifications;

use App\Enums\Fulfilment;
use App\Models\ShopOrder;

/** To the shop's people: a buyer ordered from them. In the bell, with an SMS to the shop's phone (OrderNotices). */
final class OrderPlaced extends KheengzNotification
{
    private string $shopOrderId;

    private string $reference;

    private string $summary;

    private string $vendorId;

    public function __construct(ShopOrder $shopOrder)
    {
        $this->shopOrderId = $shopOrder->id;
        $this->reference = $shopOrder->reference();
        $items = $shopOrder->items->count();
        $how = $shopOrder->fulfilment === Fulfilment::Delivery ? 'to deliver to '.$shopOrder->order->delivery_area_name : 'to be collected';
        $paid = $shopOrder->payment_method->isOnline() ? ", paid by {$shopOrder->payment_method->value}" : ', pay on delivery';
        $this->summary = "{$items} ".($items === 1 ? 'item' : 'items').', UGX '.number_format($shopOrder->total)."{$paid}, {$how}. Confirm it within ".ShopOrder::CANCEL_AFTER_HOURS.' hours.';
        $this->vendorId = $shopOrder->shop->vendor_id;
    }

    protected function kind(): string
    {
        return 'order';
    }

    protected function title(): string
    {
        return "New order {$this->reference}";
    }

    protected function body(): string
    {
        return $this->summary;
    }

    protected function link(): string
    {
        return "/dashboard/orders/{$this->shopOrderId}";
    }

    protected function vendorId(): string
    {
        return $this->vendorId;
    }
}
