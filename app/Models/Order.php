<?php

namespace App\Models;

use App\Enums\OrderChannel;
use App\Enums\ShopOrderStatus;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One checkout, one number for the buyer (data model, section 5), split into a shop order per shop. Its status is
 * read from its shop orders, never stored (summary()). docs/orders.md.
 *
 * @property string $id
 * @property string $number
 * @property string $checkout_id
 * @property string|null $buyer_id
 * @property string $buyer_name
 * @property string|null $buyer_phone
 * @property string|null $buyer_email
 * @property OrderChannel $channel
 * @property string|null $recorded_by
 * @property Carbon|null $recorded_at
 * @property string|null $recorded_device
 * @property string|null $delivery_area_id
 * @property string|null $delivery_area_name
 * @property string|null $street
 * @property string|null $directions
 * @property string|null $note
 * @property int $items_total
 * @property int $delivery_total
 * @property int $total
 * @property Carbon $created_at
 * @property-read Collection<int, ShopOrder> $shopOrders
 */
class Order extends Model
{
    use HasUlids;

    public const NUMBER_PREFIX = 'KZ';

    protected $fillable = [
        'number', 'checkout_id', 'buyer_id', 'buyer_name', 'buyer_phone', 'buyer_email',
        'delivery_area_id', 'delivery_area_name', 'street', 'directions', 'latitude', 'longitude', 'note',
        'items_total', 'delivery_total', 'total',
        'ip', 'country', 'region', 'city', 'device', 'platform', 'browser', 'source', 'referrer',
        'channel', 'recorded_by', 'recorded_at', 'recorded_device',
    ];

    protected function casts(): array
    {
        return ['items_total' => 'integer', 'delivery_total' => 'integer', 'total' => 'integer', 'latitude' => 'decimal:7', 'longitude' => 'decimal:7', 'channel' => OrderChannel::class, 'recorded_at' => 'datetime'];
    }

    /**
     * One word for the whole order, read from its parts: Cancelled when every part is; Completed when every part
     * that was not cancelled reached the buyer; otherwise In progress.
     */
    public function summary(): string
    {
        $statuses = $this->shopOrders->map(fn (ShopOrder $s) => $s->status);
        if ($statuses->every(fn (ShopOrderStatus $s) => $s === ShopOrderStatus::Cancelled)) {
            return 'Cancelled';
        }
        $live = $statuses->reject(fn (ShopOrderStatus $s) => in_array($s, [ShopOrderStatus::Cancelled, ShopOrderStatus::Returned], true));
        if ($live->isNotEmpty() && $live->every(fn (ShopOrderStatus $s) => $s->isCompleted())) {
            return 'Completed';
        }

        if ($statuses->contains(ShopOrderStatus::AwaitingPayment) && ! $statuses->contains(fn (ShopOrderStatus $s) => $s->isOpen() && $s !== ShopOrderStatus::AwaitingPayment)) {
            return 'Awaiting payment';
        }

        return $statuses->contains(fn (ShopOrderStatus $s) => $s->isOpen()) ? 'In progress' : 'Closed';
    }

    /** What is still to pay online: the parts awaiting payment. */
    public function toPayOnline(): int
    {
        return (int) $this->shopOrders->filter(fn (ShopOrder $s) => $s->status === ShopOrderStatus::AwaitingPayment)->sum('total');
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return HasOne<Payment, $this> */
    public function latestPayment(): HasOne
    {
        return $this->hasOne(Payment::class)->latestOfMany();
    }

    /** @return BelongsTo<Buyer, $this> */
    public function buyer(): BelongsTo
    {
        return $this->belongsTo(Buyer::class);
    }

    /** @return HasMany<ShopOrder, $this> */
    public function shopOrders(): HasMany
    {
        return $this->hasMany(ShopOrder::class)->orderBy('sequence');
    }
}
