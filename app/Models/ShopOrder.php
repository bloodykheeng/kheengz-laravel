<?php

namespace App\Models;

use App\Enums\Fulfilment;
use App\Enums\PaymentMethod;
use App\Enums\ShopOrderStatus;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The part of an order one shop fulfils (D7, D34, D40). Moved on only by App\Services\OrderFulfilment, which keeps
 * its stock and its history in step. docs/orders.md.
 *
 * @property string $id
 * @property string $order_id
 * @property int $sequence
 * @property string $shop_id
 * @property string $location_id
 * @property Fulfilment $fulfilment
 * @property PaymentMethod $payment_method
 * @property ShopOrderStatus $status
 * @property int $delivery_fee
 * @property string|null $usual_time
 * @property int $items_total
 * @property int $total
 * @property string|null $rider_id
 * @property string|null $rider_name
 * @property string|null $rider_phone
 * @property Carbon|null $placed_at
 * @property Carbon|null $reminded_at
 * @property Carbon|null $paid_at
 * @property int $refund_due
 * @property Carbon|null $refunded_at
 * @property string|null $refund_reference
 * @property string|null $refunded_by
 * @property Carbon $created_at
 * @property-read Order $order
 * @property-read Shop $shop
 * @property-read Location $location
 * @property-read Collection<int, OrderItem> $items
 * @property-read Collection<int, ShopOrderStatusChange> $changes
 */
class ShopOrder extends Model
{
    use HasUlids;

    /** Hours a shop has to confirm before it is reminded, and before its part is cancelled (D40). */
    public const REMIND_AFTER_HOURS = 2;

    public const CANCEL_AFTER_HOURS = 24;

    protected $fillable = [
        'order_id', 'sequence', 'shop_id', 'location_id', 'fulfilment', 'payment_method', 'status',
        'delivery_fee', 'usual_time', 'items_total', 'total', 'rider_id', 'rider_name', 'rider_phone', 'placed_at', 'reminded_at',
    ];

    protected function casts(): array
    {
        return [
            'fulfilment' => Fulfilment::class,
            'payment_method' => PaymentMethod::class,
            'status' => ShopOrderStatus::class,
            'sequence' => 'integer',
            'delivery_fee' => 'integer',
            'items_total' => 'integer',
            'total' => 'integer',
            'placed_at' => 'datetime',
            'reminded_at' => 'datetime',
            'paid_at' => 'datetime',
            'refund_due' => 'integer',
            'refunded_at' => 'datetime',
        ];
    }

    /** KZ12260042-1: the order's number and this part's place in it. */
    public function reference(): string
    {
        return "{$this->order->number}-{$this->sequence}";
    }

    /** When it is cancelled if the shop has not confirmed it (D40). */
    public function confirmBy(): Carbon
    {
        return ($this->placed_at ?? $this->created_at)->copy()->addHours(self::CANCEL_AFTER_HOURS);
    }

    /**
     * The shop orders of shops this account runs (Shop::scopeRunBy).
     *
     * @param  Builder<ShopOrder>  $query
     * @return Builder<ShopOrder>
     */
    public function scopeRunBy(Builder $query, User $user): Builder
    {
        return $query->whereIn('shop_id', Shop::query()->runBy($user)->select('id'));
    }

    /** The moves a dashboard counts and its cards' links open (docs/dashboard.md). */
    public const MOVES = ['placed', 'handed_over', 'stopped'];

    /** Handed over to the buyer: the sale is done. */
    public const HANDED_OVER = [ShopOrderStatus::Delivered, ShopOrderStatus::Collected];

    /** Stopped: cancelled before, or came back after, it went out. */
    public const STOPPED = [ShopOrderStatus::Cancelled, ShopOrderStatus::Returned];

    /**
     * Shop orders that made a move between two moments: `placed` (the shop was told), `handed_over` (delivered or
     * collected) or `stopped` (cancelled or returned), the last two by the step's own time in the history. The one
     * definition the dashboard's figures and the orders list share, so a card's arrow opens exactly what it counted.
     *
     * @param  Builder<ShopOrder>  $query
     * @return Builder<ShopOrder>
     */
    public function scopeMovedWithin(Builder $query, string $move, \DateTimeInterface $from, \DateTimeInterface $to): Builder
    {
        if ($move === 'placed') {
            return $query->whereBetween('shop_orders.placed_at', [$from, $to]);
        }
        $statuses = $move === 'handed_over' ? self::HANDED_OVER : self::STOPPED;

        return $query->whereIn('shop_orders.id', DB::table('shop_order_status_changes')->select('shop_order_id')
            ->whereIn('to_status', array_map(fn (ShopOrderStatus $s) => $s->value, $statuses))
            ->whereBetween('created_at', [$from, $to]));
    }

    /**
     * A shop order by its order (number, buyer's name, buyer's phone typed the local way), its refund's reference, or
     * the shop: the Refunds list's search. Typed text, never a pattern (App\Support\Like).
     *
     * @param  Builder<ShopOrder>  $query
     * @return Builder<ShopOrder>
     */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $digits = ltrim((string) preg_replace('/\D/', '', $term), '0');

        return $query->where(function (Builder $q) use ($term, $digits) {
            Like::contains($q, 'shop_orders.refund_reference', $term);
            $q->orWhereHas('order', function (Builder $o) use ($term, $digits) {
                $o->where(function (Builder $w) use ($term, $digits) {
                    Like::contains($w, 'orders.number', mb_strtoupper($term));
                    Like::contains($w, 'orders.buyer_name', $term, 'or');
                    if ($digits !== '') {
                        Like::contains($w, 'orders.buyer_phone', $digits, 'or');
                    }
                });
            })->orWhereHas('shop', fn (Builder $s) => Like::contains($s, 'shops.name', $term));
        });
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<Rider, $this> */
    public function rider(): BelongsTo
    {
        return $this->belongsTo(Rider::class);
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** @return HasMany<ShopOrderStatusChange, $this> */
    /** Paid online and not yet refunded: what a cancel or return owes the buyer back (D41). */
    public function isPaidOnline(): bool
    {
        return $this->payment_method->isOnline() && $this->paid_at !== null;
    }

    /** @return HasMany<ShopLedgerEntry, $this> */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(ShopLedgerEntry::class);
    }

    /** @return BelongsTo<User, $this> */
    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }

    public function changes(): HasMany
    {
        return $this->hasMany(ShopOrderStatusChange::class)->orderBy('created_at')->orderBy('id');
    }
}
