<?php

namespace App\Models;

use App\Enums\LedgerKind;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One signed line of a shop's money (D41; docs/payments.md). Written only by App\Services\ShopLedger, never edited.
 *
 * @property string $id
 * @property string $shop_id
 * @property LedgerKind $kind
 * @property int $amount
 * @property string|null $shop_order_id
 * @property string|null $payment_id
 * @property string|null $payout_id
 * @property string|null $note
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read ShopOrder|null $shopOrder
 */
class ShopLedgerEntry extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $fillable = ['shop_id', 'kind', 'amount', 'shop_order_id', 'payment_id', 'payout_id', 'note', 'created_by'];

    protected function casts(): array
    {
        return [
            'kind' => LedgerKind::class,
            'amount' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function shopOrder(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class);
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return BelongsTo<Payout, $this> */
    public function payout(): BelongsTo
    {
        return $this->belongsTo(Payout::class);
    }
}
