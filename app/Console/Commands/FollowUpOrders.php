<?php

namespace App\Console\Commands;

use App\Enums\OrderActor;
use App\Enums\PaymentStatus;
use App\Enums\ShopOrderStatus;
use App\Models\ShopOrder;
use App\Services\OrderFulfilment;
use App\Services\OrderNotices;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Orders a shop has not confirmed (D40): reminded once after REMIND_AFTER_HOURS, cancelled after CANCEL_AFTER_HOURS
 * with their stock released and the buyer told, both counted from when the shop was told (placed_at). Parts paid
 * online still unpaid an hour after the order are cancelled too (D41), unless a prompt is still out. Every five
 * minutes (routes/console.php). docs/orders.md.
 */
#[Signature('orders:follow-up')]
#[Description('Remind shops of orders waiting to be confirmed, and cancel those left too long or never paid')]
class FollowUpOrders extends Command
{
    public function handle(OrderFulfilment $fulfilment, OrderNotices $notices): int
    {
        $reminded = 0;
        ShopOrder::query()
            ->where('status', ShopOrderStatus::Placed)
            ->whereNull('reminded_at')
            ->where('placed_at', '<=', now()->subHours(ShopOrder::REMIND_AFTER_HOURS))
            ->where('placed_at', '>', now()->subHours(ShopOrder::CANCEL_AFTER_HOURS))
            ->with('order', 'shop.vendor')
            ->orderBy('placed_at')->orderBy('id')
            ->each(function (ShopOrder $shopOrder) use ($notices, &$reminded) {
                // Claimed first, so two overlapping runs never remind twice.
                $claimed = ShopOrder::query()->whereKey($shopOrder->id)->where('status', ShopOrderStatus::Placed)->whereNull('reminded_at')->update(['reminded_at' => now()]);
                if ($claimed === 1) {
                    $notices->reminder($shopOrder);
                    $reminded++;
                }
            });

        $cancelled = 0;
        ShopOrder::query()
            ->where('status', ShopOrderStatus::Placed)
            ->where('placed_at', '<=', now()->subHours(ShopOrder::CANCEL_AFTER_HOURS))
            ->orderBy('placed_at')->orderBy('id')
            ->each(function (ShopOrder $shopOrder) use ($fulfilment, &$cancelled) {
                try {
                    $fulfilment->move($shopOrder, ShopOrderStatus::Cancelled, OrderActor::Automatic, reason: 'Not confirmed within '.ShopOrder::CANCEL_AFTER_HOURS.' hours.');
                    $cancelled++;
                } catch (ValidationException) {
                    // The shop moved it at the same moment: nothing to do.
                }
            });

        $unpaid = 0;
        ShopOrder::query()
            ->where('status', ShopOrderStatus::AwaitingPayment)
            ->where('created_at', '<=', now()->subMinutes((int) config('payments.unpaid_cancel_after_minutes')))
            ->whereDoesntHave('order.payments', fn ($q) => $q->where('status', PaymentStatus::Pending))
            ->orderBy('created_at')->orderBy('id')
            ->each(function (ShopOrder $shopOrder) use ($fulfilment, &$unpaid) {
                try {
                    $fulfilment->move($shopOrder, ShopOrderStatus::Cancelled, OrderActor::Automatic, reason: 'Not paid within the hour.');
                    $unpaid++;
                } catch (ValidationException) {
                    // Its payment landed at the same moment: nothing to do.
                }
            });

        $this->info("Reminded {$reminded}, cancelled {$cancelled} not confirmed and {$unpaid} not paid.");

        return self::SUCCESS;
    }
}
