<?php

namespace App\Services;

use App\Enums\LedgerKind;
use App\Enums\PaymentMethod;
use App\Enums\ShopOrderStatus;
use App\Models\Payment;
use App\Models\ShopOrder;
use App\Notifications\MoneyNotice;
use App\Support\Phone;
use Illuminate\Support\Facades\DB;

/**
 * What a shop order puts on its shop's ledger (D41; docs/payments.md). Called inside the transaction that moves the
 * order, so the money and the step are written together or not at all.
 *
 *  - Paid online: the sale, its share of the gateway fee, the commission and the service fee.
 *  - Paid on delivery, when the buyer has it: the commission and the service fee, owed.
 *  - Cancelled or returned: the commission and service fee go back to the shop; a part paid online is owed back to
 *    the buyer in full (refund_due), posted against the shop, and the Admin is told to send it.
 */
class ShopOrderMoney
{
    public function __construct(
        private readonly ShopLedger $ledger,
        private readonly Fees $fees,
        private readonly Notifier $notifier,
    ) {}

    public function paid(ShopOrder $shopOrder, Payment $payment, int $gatewayFeeShare): void
    {
        $links = ['shop_order_id' => $shopOrder->id, 'payment_id' => $payment->id];
        $ref = $shopOrder->reference();
        $this->ledger->post($shopOrder->shop_id, LedgerKind::Sale, $shopOrder->total, $links, "{$ref}, paid by {$payment->method->value}");
        $this->ledger->post($shopOrder->shop_id, LedgerKind::GatewayFee, -$gatewayFeeShare, $links, $payment->gateway->value);
        $this->ledger->post($shopOrder->shop_id, LedgerKind::Commission, -$this->fees->commission($shopOrder), $links, $ref);
        $this->ledger->post($shopOrder->shop_id, LedgerKind::ServiceFee, -$this->fees->serviceFee(), $links, $ref);
    }

    public function moved(ShopOrder $shopOrder, ShopOrderStatus $to): void
    {
        $links = ['shop_order_id' => $shopOrder->id];
        $ref = $shopOrder->reference();

        // Paid into the shop's hands (on delivery, or cash or Mobile Money for a sale it recorded, D49): Kheengz's
        // share is owed when handed over. Walk-ins pay none (D27); the service fee only when Kheengz brought the buyer.
        if ($to->isCompleted() && $shopOrder->payment_method->isCollectedByShop()) {
            $channel = $shopOrder->loadMissing('order')->order->channel;
            $how = $shopOrder->payment_method === PaymentMethod::OnDelivery ? 'paid on delivery' : 'paid to the shop';
            if ($channel->chargesCommission()) {
                $this->ledger->post($shopOrder->shop_id, LedgerKind::CommissionOwed, -$this->fees->commission($shopOrder), $links, "{$ref}, {$how}");
            }
            if ($channel->chargesServiceFee()) {
                $this->ledger->post($shopOrder->shop_id, LedgerKind::ServiceFee, -$this->fees->serviceFee(), $links, $ref);
            }

            return;
        }

        if ($to !== ShopOrderStatus::Cancelled && $to !== ShopOrderStatus::Returned) {
            return;
        }

        $taken = -$this->ledger->postedFor($shopOrder->id, [LedgerKind::Commission, LedgerKind::CommissionOwed, LedgerKind::ServiceFee]);
        if ($taken > 0) {
            $this->ledger->post($shopOrder->shop_id, LedgerKind::CommissionReturned, $taken, $links, "{$ref} {$to->value}");
        }

        if ($shopOrder->isPaidOnline() && $shopOrder->refund_due === 0) {
            $shopOrder->forceFill(['refund_due' => $shopOrder->total])->save();
            $this->ledger->post($shopOrder->shop_id, LedgerKind::Refund, -$shopOrder->total, $links, "{$ref} {$to->value}: refund to the buyer");

            DB::afterCommit(function () use ($shopOrder, $ref) {
                $shopOrder->loadMissing('order', 'shop');
                $amount = 'UGX '.number_format($shopOrder->total);
                $phone = Phone::local($shopOrder->order->buyer_phone);
                $this->notifier->admins(new MoneyNotice('warning', "Refund {$amount} for {$ref}", "{$shopOrder->shop->name}'s part was paid online and is {$shopOrder->status->value}. Send it back to {$phone} and record it on Refunds.", '/dashboard/refunds?view=owed'));
                $this->notifier->smsAdmins("Kheengz: refund {$amount} to {$phone} for {$ref} ({$shopOrder->status->value}). Record it on Refunds.");
            });
        }
    }
}
