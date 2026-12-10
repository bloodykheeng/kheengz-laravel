<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where a buyer has had things delivered, offered first at their next checkout.
 *
 * @property string $id
 * @property string $buyer_id
 * @property string $delivery_area_id
 * @property string $street
 * @property string|null $directions
 * @property-read DeliveryArea $area
 */
class BuyerAddress extends Model
{
    use HasUlids;

    protected $fillable = ['buyer_id', 'delivery_area_id', 'street', 'directions', 'latitude', 'longitude', 'last_used_at'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime', 'latitude' => 'decimal:7', 'longitude' => 'decimal:7'];
    }

    /** @return BelongsTo<DeliveryArea, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(DeliveryArea::class, 'delivery_area_id');
    }
}
