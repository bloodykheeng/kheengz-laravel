<?php

namespace App\Notifications;

use App\Models\DeliveryAreaRequest;

/** To the Admins: a shop asked for a place the list lacks (D42). In the bell. */
final class DeliveryAreaRequested extends KheengzNotification
{
    private string $name;

    private string $inside;

    private string $shopName;

    private string $vendorId;

    public function __construct(DeliveryAreaRequest $request)
    {
        $this->name = $request->name;
        $this->inside = $request->parent->label();
        $this->shopName = $request->shop->name;
        $this->vendorId = $request->shop->vendor_id;
    }

    protected function kind(): string
    {
        return 'shop';
    }

    protected function title(): string
    {
        return 'Place asked for';
    }

    protected function body(): string
    {
        return "{$this->shopName} asked for \"{$this->name}\" in {$this->inside}.";
    }

    protected function link(): string
    {
        return '/dashboard/delivery-areas/requests';
    }

    protected function vendorId(): string
    {
        return $this->vendorId;
    }
}
