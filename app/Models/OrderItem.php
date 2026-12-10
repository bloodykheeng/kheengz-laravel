<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line of a shop order as it was when ordered.
 *
 * @property string $id
 * @property string $shop_order_id
 * @property string $product_id
 * @property string $product_variant_id
 * @property string $product_name
 * @property string|null $variant_label
 * @property string $unit_name
 * @property string $unit_plural
 * @property string $quantity
 * @property int $unit_price
 * @property int $regular_unit_price
 * @property int $line_total
 * @property-read ProductVariant $variant
 * @property-read Product $product
 */
class OrderItem extends Model
{
    use HasUlids;

    protected $fillable = [
        'shop_order_id', 'product_id', 'product_variant_id', 'product_name', 'variant_label', 'unit_name', 'unit_plural',
        'quantity', 'unit_price', 'regular_unit_price', 'line_total',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'unit_price' => 'integer', 'regular_unit_price' => 'integer', 'line_total' => 'integer'];
    }

    /** @return BelongsTo<ProductVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function shopOrder(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class);
    }
}
