<?php

namespace App\Notifications;

use App\Enums\OrderActor;
use App\Models\ShopOrder;

/** To the shop's people: the buyer, Kheengz or the clock cancelled one of their orders. */
final class OrderCancelled extends KheengzNotification
{
    private string $shopOrderId;

    private string $reference;

    private string $why;

    private string $vendorId;

    public function __construct(ShopOrder $shopOrder, OrderActor $by, ?string $reason)
    {
        $this->shopOrderId = $shopOrder->id;
        $this->reference = $shopOrder->reference();
        $this->why = match ($by) {
            OrderActor::Buyer => 'The buyer cancelled it.',
            OrderActor::Automatic => 'It was not confirmed within '.ShopOrder::CANCEL_AFTER_HOURS.' hours.',
            default => 'Kheengz cancelled it.',
        }.($reason !== null && $reason !== '' ? " Reason: {$reason}" : '').' Its items are back in stock.';
        $this->vendorId = $shopOrder->shop->vendor_id;
    }

    protected function kind(): string
    {
        return 'order';
    }

    protected function title(): string
    {
        return "Order {$this->reference} cancelled";
    }

    protected function body(): string
    {
        return $this->why;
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
