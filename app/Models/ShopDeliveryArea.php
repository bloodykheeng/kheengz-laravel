<?php

namespace App\Models;

use App\Models\Concerns\RefreshesStorefront;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * A shop's terms on a place (D7, D34, D40, D42), covering everything under it: its fee, how long it usually takes,
 * and whether the buyer may pay on delivery, up to what shop order total. Or "not delivered", for a place inside a
 * covered one. The nearest place with terms wins (coveringFor).
 *
 * @property string $id
 * @property string $shop_id
 * @property string $delivery_area_id
 * @property bool $delivers
 * @property int|null $fee
 * @property string|null $usual_time
 * @property bool $allows_pay_on_delivery
 * @property int|null $pay_on_delivery_up_to
 * @property-read DeliveryArea $area
 * @property-read Shop $shop
 */
class ShopDeliveryArea extends Model
{
    use HasUlids, RefreshesStorefront;

    /** A shop's terms cover whole districts or towns at a time; more rows than this is a mistake. */
    public const MAX_PER_SHOP = 300;

    protected $fillable = ['shop_id', 'delivery_area_id', 'delivers', 'fee', 'usual_time', 'allows_pay_on_delivery', 'pay_on_delivery_up_to', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['delivers' => 'boolean', 'fee' => 'integer', 'allows_pay_on_delivery' => 'boolean', 'pay_on_delivery_up_to' => 'integer'];
    }

    /** Pay on delivery allowed here for a shop order of this total. */
    public function allowsPayOnDeliveryFor(int $total): bool
    {
        return $this->delivers && $this->allows_pay_on_delivery && ($this->pay_on_delivery_up_to === null || $total <= $this->pay_on_delivery_up_to);
    }

    /**
     * For each shop, its terms nearest the place: the terms on the place itself, else on the place above it, and so
     * on up (D42). A shop missing from the answer has no terms anywhere above the place. One query for all shops.
     *
     * @param  list<string>  $shopIds
     * @param  Collection<int, DeliveryArea>  $lineage  the place and those above it, top first (DeliveryArea::lineage)
     * @return Collection<string, ShopDeliveryArea> by shop id
     */
    public static function coveringFor(array $shopIds, Collection $lineage): Collection
    {
        $depthOf = $lineage->values()->mapWithKeys(fn (DeliveryArea $place, int $i) => [$place->id => $i]);

        return self::query()->whereIn('shop_id', $shopIds)->whereIn('delivery_area_id', $depthOf->keys()->all())->get()
            ->groupBy('shop_id')
            ->map(fn (Collection $terms) => $terms->sortByDesc(fn (ShopDeliveryArea $t) => $depthOf[$t->delivery_area_id])->first());
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<DeliveryArea, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(DeliveryArea::class, 'delivery_area_id');
    }

    /** The shop whose storefront pages show it (RefreshesStorefront). */
    public function storefrontShopId(): ?string
    {
        return $this->shop_id;
    }
}
