<?php

namespace App\Services;

use App\Enums\LedgerKind;
use App\Models\ShopLedgerEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A shop's money as one signed sum (D41; docs/payments.md): above zero Kheengz holds it for the shop, below zero the
 * shop owes. Lines are only added, never changed. After each one is committed, ShopDebt looks at the shop again.
 */
class ShopLedger
{
    /**
     * Add a line. Nothing is written for zero.
     *
     * @param  array{shop_order_id?: string|null, payment_id?: string|null, payout_id?: string|null}  $links
     */
    public function post(string $shopId, LedgerKind $kind, int $amount, array $links = [], ?string $note = null, ?User $by = null): ?ShopLedgerEntry
    {
        if ($amount === 0) {
            return null;
        }

        $entry = ShopLedgerEntry::query()->create([
            'shop_id' => $shopId,
            'kind' => $kind,
            'amount' => $amount,
            'shop_order_id' => $links['shop_order_id'] ?? null,
            'payment_id' => $links['payment_id'] ?? null,
            'payout_id' => $links['payout_id'] ?? null,
            'note' => $note === null ? null : mb_substr($note, 0, 255),
            'created_by' => $by?->id,
        ]);

        DB::afterCommit(fn () => app(ShopDebt::class)->check($shopId));

        return $entry;
    }

    public function balance(string $shopId): int
    {
        return (int) ShopLedgerEntry::query()->where('shop_id', $shopId)->sum('amount');
    }

    /**
     * What has been posted for one shop order, of these kinds.
     *
     * @param  list<LedgerKind>  $kinds
     */
    public function postedFor(string $shopOrderId, array $kinds): int
    {
        return (int) ShopLedgerEntry::query()->where('shop_order_id', $shopOrderId)
            ->whereIn('kind', array_map(fn (LedgerKind $k) => $k->value, $kinds))->sum('amount');
    }
}
