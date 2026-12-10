<?php

namespace App\Notifications;

use App\Models\ShopOrder;
use App\Support\BusinessDate;

/** To the shop's people: an order has waited REMIND_AFTER_HOURS without being confirmed (D40). */
final class OrderNeedsConfirming extends KheengzNotification
{
    private string $shopOrderId;

    private string $reference;

    private string $cancelAt;

    private string $vendorId;

    public function __construct(ShopOrder $shopOrder)
    {
        $this->shopOrderId = $shopOrder->id;
        $this->reference = $shopOrder->reference();
        $this->cancelAt = $shopOrder->confirmBy()->copy()->setTimezone(BusinessDate::timezone())->format('D j M, g:i a');
        $this->vendorId = $shopOrder->shop->vendor_id;
    }

    protected function kind(): string
    {
        return 'warning';
    }

    protected function title(): string
    {
        return "Order {$this->reference} is waiting";
    }

    protected function body(): string
    {
        return "The buyer is waiting to hear from you. Confirm or cancel it by {$this->cancelAt}, or it is cancelled.";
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
