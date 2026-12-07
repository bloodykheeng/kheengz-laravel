<?php

namespace App\Models;

use App\Models\Concerns\RefreshesStorefront;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One value of a product option (Size: 20 L). When its option feeds an attribute, it may count as one
 * of that attribute's choices for filters.
 *
 * @property string $id
 * @property string $product_option_id
 * @property string $value
 * @property string|null $product_attribute_option_id
 * @property int $position
 * @property-read ProductOption $option
 */
class ProductOptionValue extends Model
{
    use HasUlids, RefreshesStorefront;

    protected $fillable = ['product_option_id', 'value', 'product_attribute_option_id', 'position'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /** @return BelongsTo<ProductOption, $this> */
    public function option(): BelongsTo
    {
        return $this->belongsTo(ProductOption::class, 'product_option_id');
    }

    /** @return BelongsTo<ProductAttributeOption, $this> */
    public function attributeOption(): BelongsTo
    {
        return $this->belongsTo(ProductAttributeOption::class, 'product_attribute_option_id');
    }

    /** The shop whose storefront pages show it (RefreshesStorefront). */
    public function storefrontShopId(): ?string
    {
        return Product::query()->whereHas('options', fn ($o) => $o->whereKey($this->product_option_id))->value('shop_id');
    }
}
