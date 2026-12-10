<?php

namespace App\Notifications;

use App\Enums\DeliveryAreaRequestStatus;
use App\Models\DeliveryAreaRequest;

/** To whoever asked: the Admin added the place, or said why not. In the bell and by email. */
final class DeliveryAreaRequestDecided extends EmailedNotification
{
    private string $name;

    private DeliveryAreaRequestStatus $status;

    private ?string $placeLabel;

    private ?string $answer;

    private string $shopId;

    private string $vendorId;

    public function __construct(DeliveryAreaRequest $request)
    {
        $this->name = $request->name;
        $this->status = $request->status;
        $this->placeLabel = $request->area?->label();
        $this->answer = $request->answer;
        $this->shopId = $request->shop_id;
        $this->vendorId = $request->shop->vendor_id;
    }

    protected function kind(): string
    {
        return $this->status === DeliveryAreaRequestStatus::Added ? 'shop' : 'warning';
    }

    protected function title(): string
    {
        return $this->status === DeliveryAreaRequestStatus::Added
            ? "Place ready: {$this->name}"
            : "Place not added: {$this->name}";
    }

    protected function body(): string
    {
        if ($this->status === DeliveryAreaRequestStatus::Added) {
            return "{$this->placeLabel} is on the list: set your terms there.".($this->answer ? " {$this->answer}" : '');
        }

        return "The reason: {$this->answer}";
    }

    protected function link(): string
    {
        return "/dashboard/shops/{$this->shopId}/delivery";
    }

    protected function vendorId(): string
    {
        return $this->vendorId;
    }
}
