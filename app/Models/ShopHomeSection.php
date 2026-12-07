<?php

namespace App\Models;

use App\Contracts\HasSnapshotSchema;
use App\Enums\HomeProductSource;
use App\Enums\HomeSectionKind;
use App\Models\Concerns\HasSortOrder;
use App\Models\Concerns\RefreshesStorefront;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * One block of a shop's homepage, in the vendor's order (D19, D38). docs/storefront.md.
 *
 * @property string $id
 * @property string $shop_id
 * @property HomeSectionKind $kind
 * @property string|null $title
 * @property string|null $body
 * @property string|null $image_path
 * @property HomeProductSource|null $product_source
 * @property string|null $shop_section_id
 * @property Carbon|null $ends_at
 * @property int $sort_order
 * @property bool $is_active
 * @property-read Shop $shop
 * @property-read ShopSection|null $shopSection
 */
class ShopHomeSection extends Model implements HasSnapshotSchema
{
    use HasSortOrder, HasUlids, RefreshesStorefront;

    /** A page longer than this stops being a homepage. */
    public const MAX_PER_SHOP = 12;

    /** A Products row and a "Chosen" list show at most this many. */
    public const MAX_PRODUCTS = 12;

    public const MAX_QUESTIONS = 12;

    protected $fillable = [
        'shop_id',
        'kind',
        'title',
        'body',
        'image_path',
        'product_source',
        'shop_section_id',
        'ends_at',
        'sort_order',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'kind' => HomeSectionKind::class,
            'product_source' => HomeProductSource::class,
            'ends_at' => 'datetime',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** Its image goes with the row. */
    protected static function booted(): void
    {
        static::deleted(function (ShopHomeSection $section) {
            if ($section->image_path !== null) {
                Storage::disk(ProductPhoto::DISK)->delete($section->image_path);
            }
        });
    }

    /** Ordered within its shop's page. */
    public function sortParentColumn(): ?string
    {
        return 'shop_id';
    }

    /** A block has no name: ties between equal positions fall to the key. */
    public function sortNameColumn(): ?string
    {
        return null;
    }

    /** @return array<string, array<string, mixed>> */
    public static function snapshotSchema(): array
    {
        return [
            'kind' => ['label' => 'Block', 'type' => 'string'],
            'title' => ['label' => 'Title', 'type' => 'string'],
            'body' => ['label' => 'Text', 'type' => 'text'],
            'image_path' => ['label' => 'Image', 'type' => 'file'],
            'product_source' => ['label' => 'Products', 'type' => 'string'],
            'shop_section_id' => ['label' => 'Section', 'type' => 'relation', 'resolve' => fn ($id) => ShopSection::query()->whereKey($id)->value('name')],
            'ends_at' => ['label' => 'Ends', 'type' => 'datetime'],
            'sort_order' => ['label' => 'Order', 'type' => 'number'],
            'is_active' => ['label' => 'On', 'type' => 'boolean'],
            'shop_id' => ['hidden' => true],
        ];
    }

    public function imageUrl(): ?string
    {
        return $this->image_path === null ? null : Storage::disk(ProductPhoto::DISK)->url($this->image_path);
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<ShopSection, $this> */
    public function shopSection(): BelongsTo
    {
        return $this->belongsTo(ShopSection::class);
    }

    /** @return BelongsToMany<Product, $this> */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'shop_home_section_product')->withPivot('position')->withTimestamps()->orderByPivot('position');
    }

    /** @return HasMany<ShopHomeSectionItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ShopHomeSectionItem::class)->orderBy('position');
    }

    /** The shop whose storefront pages show it (RefreshesStorefront). */
    public function storefrontShopId(): ?string
    {
        return $this->shop_id;
    }
}
