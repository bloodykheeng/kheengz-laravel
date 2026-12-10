<?php

namespace App\Models;

use App\Models\Concerns\RefreshesStorefront;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An area a shop delivers to (D7, D34, D40): its fee, how long it usually takes, and whether the buyer may pay on
 * delivery there, up to what shop order total.
 *
 * @property string $id
 * @property string $shop_id
 * @property string $delivery_area_id
 * @property int $fee
 * @property string $usual_time
 * @property bool $allows_pay_on_delivery
 * @property int|null $pay_on_delivery_up_to
 * @property-read DeliveryArea $area
 */
class ShopDeliveryArea extends Model
{
    use HasUlids, RefreshesStorefront;

    protected $fillable = ['shop_id', 'delivery_area_id', 'fee', 'usual_time', 'allows_pay_on_delivery', 'pay_on_delivery_up_to', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['fee' => 'integer', 'allows_pay_on_delivery' => 'boolean', 'pay_on_delivery_up_to' => 'integer'];
    }

    /** Pay on delivery allowed here for a shop order of this total. */
    public function allowsPayOnDeliveryFor(int $total): bool
    {
        return $this->allows_pay_on_delivery && ($this->pay_on_delivery_up_to === null || $total <= $this->pay_on_delivery_up_to);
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
