<?php

namespace App\Services;

use App\Enums\Gateway;
use App\Enums\PaymentMethod;
use App\Enums\PayoutMethod;
use App\Models\PlatformSettings;
use App\Models\Shop;
use App\Models\ShopOrder;

/**
 * What each part of a sale costs the shop (D4, D22, D23, D41; docs/payments.md): commission on the items (never on
 * delivery) plus the fixed fee, the service fee, the gateway's fee and the payout fee. Every figure is whole
 * shillings, rounded half up.
 */
class Fees
{
    /** Commission on one shop order: the shop's rate (or the platform's) on its items, plus the fixed fee per order. */
    public function commission(ShopOrder $shopOrder): int
    {
        $settings = PlatformSettings::current();

        return (int) round($shopOrder->items_total * $this->commissionBps($shopOrder->shop) / 10_000) + $settings->fixed_fee_per_order;
    }

    public function commissionBps(Shop $shop): int
    {
        return $shop->commission_bps ?? PlatformSettings::current()->commission_bps;
    }

    public function serviceFee(): int
    {
        return PlatformSettings::current()->service_fee_per_order;
    }

    /** The published rate, used when the gateway's answer carries no fee of its own. */
    public function gatewayEstimate(Gateway $gateway, PaymentMethod $method, int $amount): int
    {
        $bps = match (true) {
            $gateway === Gateway::MarzPay && $method === PaymentMethod::Card => (int) config('payments.fees.marzpay_card_bps'),
            $gateway === Gateway::MarzPay => (int) config('payments.fees.marzpay_mobile_money_bps'),
            default => (int) config('payments.fees.olycash_mobile_money_bps'),
        };

        return (int) round($amount * $bps / 10_000);
    }

    /** The flat payout fee for sending this much, by the published bands. */
    public function payoutFee(PayoutMethod $method, int $amount): int
    {
        /** @var list<array{0: int, 1: int}> $bands */
        $bands = config($method === PayoutMethod::Bank ? 'payments.payouts.bank_fee_bands' : 'payments.payouts.mobile_money_fee_bands');
        foreach ($bands as [$upTo, $fee]) {
            if ($amount <= $upTo) {
                return $fee;
            }
        }

        return $bands[array_key_last($bands)][1];
    }

    /** The smallest payout worth sending to this kind of destination. */
    public function payoutMinimum(PayoutMethod $method): int
    {
        return (int) config($method === PayoutMethod::Bank ? 'payments.payouts.min_bank' : 'payments.payouts.min_mobile_money');
    }

    /**
     * Shares of one fee across the parts it was paid for, in proportion to their totals; the last part takes what
     * rounding leaves, so the shares always add up to the fee.
     *
     * @param  array<string, int>  $totals  by shop order id
     * @return array<string, int>
     */
    public function split(int $fee, array $totals): array
    {
        $sum = array_sum($totals);
        $shares = [];
        $left = $fee;
        $keys = array_keys($totals);
        foreach ($keys as $i => $key) {
            $share = $i === count($keys) - 1 ? $left : ($sum === 0 ? 0 : intdiv($fee * $totals[$key], $sum));
            $shares[$key] = $share;
            $left -= $share;
        }

        return $shares;
    }
}
