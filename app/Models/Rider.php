<?php

namespace App\Models;

use App\Contracts\HasSnapshotSchema;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One of a vendor's boda riders (D7): saved once, picked when a shop order goes out. Switched off rather than
 * deleted once it has carried an order.
 *
 * @property string $id
 * @property string $vendor_id
 * @property string $name
 * @property string $phone
 * @property string|null $plate
 * @property bool $is_active
 * @property-read Vendor $vendor
 * @property-read int|null $shop_orders_count
 */
class Rider extends Model implements HasSnapshotSchema
{
    use HasUlids;

    protected $fillable = ['vendor_id', 'name', 'phone', 'plate', 'is_active', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return array<string, array<string, mixed>> */
    public static function snapshotSchema(): array
    {
        return [
            'name' => ['label' => 'Name', 'type' => 'string'],
            'phone' => ['label' => 'Phone', 'type' => 'string'],
            'plate' => ['label' => 'Plate', 'type' => 'string'],
            'is_active' => ['label' => 'Active', 'type' => 'boolean'],
        ];
    }

    /** @return HasMany<ShopOrder, $this> */
    public function shopOrders(): HasMany
    {
        return $this->hasMany(ShopOrder::class);
    }

    /** @return BelongsTo<Vendor, $this> */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }
}
