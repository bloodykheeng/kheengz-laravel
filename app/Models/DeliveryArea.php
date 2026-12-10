<?php

namespace App\Models;

use App\Contracts\HasSnapshotSchema;
use App\Models\Concerns\HasSortOrder;
use App\Models\Concerns\RefreshesStorefront;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A place on Kheengz's one list of delivery areas (D40): a region (no parent) or an area in it. Buyers pick an
 * area; shops price the areas they serve (ShopDeliveryArea). Kept by the Admin, ordered with Up and Down within
 * its region.
 *
 * @property string $id
 * @property string|null $parent_id
 * @property string $name
 * @property bool $is_active
 * @property int $sort_order
 * @property-read DeliveryArea|null $parent
 * @property-read int|null $shop_areas_count
 */
class DeliveryArea extends Model implements HasSnapshotSchema
{
    use HasSortOrder, HasUlids, RefreshesStorefront;

    protected $fillable = ['parent_id', 'name', 'sort_order', 'is_active', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    /** @return array<string, array<string, mixed>> */
    public static function snapshotSchema(): array
    {
        return [
            'name' => ['label' => 'Name', 'type' => 'string'],
            'is_active' => ['label' => 'On', 'type' => 'boolean'],
        ];
    }

    public function sortParentColumn(): ?string
    {
        return 'parent_id';
    }

    /** @return BelongsTo<DeliveryArea, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<DeliveryArea, $this> */
    public function areas(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<ShopDeliveryArea, $this> */
    public function shopAreas(): HasMany
    {
        return $this->hasMany(ShopDeliveryArea::class);
    }

    /** "Ntinda, Kampala": what a buyer, a rider and an SMS read. */
    public function fullName(): string
    {
        return $this->parent_id === null ? $this->name : "{$this->name}, {$this->parent?->name}";
    }

    /** Every shop's delivery choices name areas, so a change refreshes the whole storefront (RefreshesStorefront). */
    public function storefrontShopId(): ?string
    {
        return null;
    }
}
