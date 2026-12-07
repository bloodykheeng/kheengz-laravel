<?php

namespace App\Models;

use App\Contracts\HasSnapshotSchema;
use App\Models\Concerns\HasSortOrder;
use App\Models\Concerns\RefreshesStorefront;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A unit of sale: piece, dozen, kg, metre (D17). The Admin keeps the list; a shop type suggests its
 * own first (ShopType::suggestedUnits). docs/catalogue.md.
 *
 * @property string $id
 * @property string $name
 * @property string $plural
 * @property bool $allows_decimals
 * @property int $sort_order
 * @property bool $is_active
 */
class Unit extends Model implements HasSnapshotSchema
{
    use HasSortOrder, HasUlids, RefreshesStorefront;

    protected $fillable = [
        'name',
        'plural',
        'allows_decimals',
        'sort_order',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'allows_decimals' => 'boolean',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function snapshotSchema(): array
    {
        return [
            'name' => ['label' => 'Name', 'type' => 'string'],
            'plural' => ['label' => 'Plural', 'type' => 'string'],
            'allows_decimals' => ['label' => 'Takes decimals', 'type' => 'boolean'],
            'sort_order' => ['label' => 'Order', 'type' => 'number'],
            'is_active' => ['label' => 'On', 'type' => 'boolean'],
        ];
    }

    /** Every shop's pages show it, so a change refreshes the whole storefront (RefreshesStorefront). */
    public function storefrontShopId(): ?string
    {
        return null;
    }
}
