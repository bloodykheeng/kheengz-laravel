<?php

namespace App\Console\Commands;

use App\Models\Shop;
use App\Services\ShopDebt;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The daily look at every shop that owes or is hidden (D28, D41): a day limit passes with no ledger line to notice
 * it. Each shop is also looked at after every ledger line (ShopLedger). docs/payments.md.
 */
#[Signature('shops:check-debts')]
#[Description('Warn or hide shops that owe past their limits, and show those that paid')]
class CheckShopDebts extends Command
{
    public function handle(ShopDebt $debt): int
    {
        $checked = 0;
        Shop::query()->where(fn ($q) => $q->whereNotNull('owing_since')->orWhereNotNull('debt_hidden_at'))
            ->select('id')->chunkById(200, function ($shops) use ($debt, &$checked) {
                foreach ($shops as $shop) {
                    $debt->check($shop->id);
                    $checked++;
                }
            });

        $this->info("Checked {$checked} shop(s).");

        return self::SUCCESS;
    }
}
