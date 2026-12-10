<?php

namespace App\Services;

use App\Jobs\SendSmsJob;
use App\Models\PlatformSettings;
use App\Models\Shop;
use App\Notifications\MoneyNotice;
use App\Traits\LoggableTrait;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * What a shop owes and what follows from it (D14, D28, D41; docs/payments.md). Looked at after every ledger line and
 * once a day (shops:check-debts):
 *
 *  - `owing_since` is when the balance went below zero; cleared when it is back at zero or above.
 *  - Past the shop's amount limit, or owing longer than its day limit, the shop is hidden from buyers (its pages and
 *    products disappear, checkout refuses it) until it has paid everything.
 *  - Before that it is warned once: three days before the day limit, or past 80% of the amount limit.
 */
class ShopDebt
{
    use LoggableTrait;

    public function __construct(private readonly ShopLedger $ledger) {}

    public function check(string $shopId): void
    {
        $outcome = DB::transaction(function () use ($shopId) {
            /** @var Shop|null $shop */
            $shop = Shop::query()->whereKey($shopId)->lockForUpdate()->first();
            if ($shop === null) {
                return null;
            }
            $owed = max(0, -$this->ledger->balance($shopId));
            [$limitAmount, $limitDays] = $this->limits($shop);

            if ($owed === 0) {
                Shop::query()->whereKey($shopId)->update(['owing_since' => null, 'debt_warned_at' => null]);
                if ($shop->debt_hidden_at !== null) {
                    $shop->forceFill(['debt_hidden_at' => null])->save();

                    return ['event' => 'back', 'shop' => $shop, 'owed' => 0];
                }

                return null;
            }

            $since = $shop->owing_since ?? now();
            if ($shop->owing_since === null) {
                Shop::query()->whereKey($shopId)->update(['owing_since' => $since]);
            }
            $deadline = $since->copy()->addDays($limitDays);

            if ($shop->debt_hidden_at === null && ($owed > $limitAmount || now()->gte($deadline))) {
                $shop->forceFill(['debt_hidden_at' => now()])->save();

                return ['event' => 'hidden', 'shop' => $shop, 'owed' => $owed, 'deadline' => $deadline];
            }

            $nearAmount = $owed >= (int) ceil($limitAmount * (float) config('payments.debt_warning.share_of_amount'));
            $nearDays = now()->gte($deadline->copy()->subDays((int) config('payments.debt_warning.days_before')));
            if ($shop->debt_hidden_at === null && $shop->debt_warned_at === null && ($nearAmount || $nearDays)) {
                Shop::query()->whereKey($shopId)->update(['debt_warned_at' => now()]);

                return ['event' => 'warned', 'shop' => $shop, 'owed' => $owed, 'deadline' => $deadline];
            }

            return null;
        });

        if ($outcome !== null) {
            $this->tell($outcome['shop'], $outcome['event'], $outcome['owed'], $outcome['deadline'] ?? null);
        }
    }

    /**
     * The shop's limits: its own, or the platform's.
     *
     * @return array{0: int, 1: int}
     */
    public function limits(Shop $shop): array
    {
        $settings = PlatformSettings::current();

        return [$shop->debt_limit_amount ?? $settings->debt_limit_amount, $shop->debt_limit_days ?? $settings->debt_limit_days];
    }

    private function tell(Shop $shop, string $event, int $owed, ?Carbon $deadline): void
    {
        $amount = 'UGX '.number_format($owed);
        [$title, $body, $sms] = match ($event) {
            'hidden' => [
                "{$shop->name} is hidden from buyers",
                "It owes Kheengz {$amount}, past its limit. Pay it from the Money page and it is back at once.",
                "Kheengz: {$shop->name} is hidden from buyers until it pays the {$amount} it owes. Pay from your Money page: ".$this->moneyLink($shop),
            ],
            'warned' => [
                "{$shop->name} owes {$amount}",
                'Pay it by '.$deadline?->timezone((string) config('app.business_timezone'))->format('j M').' or keep it under the limit, or buyers stop seeing the shop.',
                "Kheengz: {$shop->name} owes {$amount}. Pay it soon or buyers stop seeing the shop: ".$this->moneyLink($shop),
            ],
            default => [
                "{$shop->name} is back on sale",
                'It has paid what it owed, so buyers see it again.',
                "Kheengz: thank you. {$shop->name} has paid what it owed and is back on sale.",
            ],
        };

        Notification::send($shop->people(), new MoneyNotice($event === 'back' ? 'shop' : 'warning', $title, $body, "/dashboard/shops/{$shop->id}/money", $shop->vendor_id));
        if (filled($shop->phone)) {
            SendSmsJob::dispatch((string) $shop->phone, $sms);
        }

        $this->logActivity("shop_debt_{$event}", "{$title}. Owed {$amount}.", ['owed' => $owed], $shop);
    }

    private function moneyLink(Shop $shop): string
    {
        return rtrim((string) config('app.frontend_url'), '/')."/dashboard/shops/{$shop->id}/money";
    }
}
