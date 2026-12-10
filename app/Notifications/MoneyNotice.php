<?php

namespace App\Notifications;

/**
 * A notice about money (D41; docs/payments.md): a payout paid or failed, a shop near or past its debt limit, a refund
 * the Admin owes a buyer. One shape for all of them, worded by the service that raises it (Payouts, ShopDebt,
 * PaymentService, ShopOrderMoney), so each message stays next to the rule that sends it.
 */
final class MoneyNotice extends KheengzNotification
{
    public function __construct(
        private readonly string $noticeKind,
        private readonly string $noticeTitle,
        private readonly string $noticeBody,
        private readonly ?string $noticeLink,
        private readonly ?string $noticeVendorId = null,
    ) {}

    protected function kind(): string
    {
        return $this->noticeKind;
    }

    protected function title(): string
    {
        return $this->noticeTitle;
    }

    protected function body(): string
    {
        return $this->noticeBody;
    }

    protected function link(): ?string
    {
        return $this->noticeLink;
    }

    protected function vendorId(): ?string
    {
        return $this->noticeVendorId;
    }
}
