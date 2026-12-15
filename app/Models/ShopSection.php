<?php

namespace App\Models;

use App\Contracts\HasSnapshotSchema;
use App\Models\Concerns\HasSortOrder;
use App\Models\Concerns\RefreshesStorefront;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * A shop's own group of products, named as the vendor likes (D32). docs/catalogue.md.
 *
 * @property string $id
 * @property string $shop_id
 * @property string|null $parent_id
 * @property string $name
 * @property string $slug
 * @property string|null $photo_path
 * @property int $sort_order
 * @property bool $is_active
 * @property-read Shop $shop
 */
class ShopSection extends Model implements HasSnapshotSchema
{
    use HasSortOrder, HasUlids, RefreshesStorefront;

    /** A shop's sections at every level together: config/catalogue.php (D53). */
    public static function maxPerShop(): int
    {
        return max(1, (int) config('catalogue.max_sections_per_shop', 300));
    }

    /** How deep sections may sit inside each other: config/catalogue.php (D53). */
    public static function maxDepth(): int
    {
        return max(1, (int) config('catalogue.max_section_depth', 5));
    }

    protected $fillable = [
        'shop_id',
        'parent_id',
        'name',
        'slug',
        'photo_path',
        'sort_order',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** Ordered within its shop. */
    public function sortParentColumn(): ?string
    {
        return 'shop_id';
    }

    /**
     * Ordered among the sections beside it: same shop, same parent (Up and Down never jump levels).
     *
     * @return Builder<static>
     */
    public function sortSiblings(): Builder
    {
        return static::query()->where('shop_id', $this->shop_id)
            ->when($this->parent_id, fn (Builder $q) => $q->where('parent_id', $this->parent_id), fn (Builder $q) => $q->whereNull('parent_id'));
    }

    /**
     * Each of a shop's sections with the ids of every section inside it, itself first (D53): a section's page, filter
     * and homepage row show what is in the sections inside it too. A shop has a few hundred at most, so it is worked
     * out from one read.
     *
     * @return array<string, list<string>> section id => itself and everything below it
     */
    public static function branchesOf(string $shopId): array
    {
        $children = static::query()->where('shop_id', $shopId)->get(['id', 'parent_id'])->groupBy('parent_id');
        $branch = function (string $id, int $depth) use (&$branch, $children): array {
            $ids = [$id];
            if ($depth < static::maxDepth() + 1) {
                foreach ($children[$id] ?? [] as $child) {
                    array_push($ids, ...$branch($child->id, $depth + 1));
                }
            }

            return $ids;
        };

        return $children->flatten(1)->mapWithKeys(fn (self $s) => [$s->id => $branch($s->id, 1)])->all();
    }

    /** Its own id and every section's inside it. @return list<string> */
    public function branchIds(): array
    {
        return static::branchesOf($this->shop_id)[$this->id] ?? [$this->id];
    }

    /**
     * Its parents then itself, top first ("Audio › Earphones"), read from its shop's sections.
     *
     * @param  Collection<string, self>|null  $byId  the shop's sections by id, when the caller has them
     * @return list<self>
     */
    public function lineage(?Collection $byId = null): array
    {
        $byId ??= static::query()->where('shop_id', $this->shop_id)->get()->keyBy('id');
        $line = [$this];
        for ($parentId = $this->parent_id; $parentId !== null && count($line) <= static::maxDepth(); $parentId = $byId[$parentId]->parent_id ?? null) {
            if (! isset($byId[$parentId])) {
                break;
            }
            array_unshift($line, $byId[$parentId]);
        }

        return $line;
    }

    /** "Audio › Earphones". @param  Collection<string, self>|null  $byId */
    public function path(?Collection $byId = null): string
    {
        return collect($this->lineage($byId))->pluck('name')->implode(' › ');
    }

    /** @return BelongsTo<ShopSection, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<ShopSection, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** The photo goes with the row. */
    protected static function booted(): void
    {
        static::deleted(function (ShopSection $section) {
            if ($section->photo_path !== null) {
                Storage::disk(ProductPhoto::DISK)->delete($section->photo_path);
            }
        });
    }

    /** @return array<string, array<string, mixed>> */
    public static function snapshotSchema(): array
    {
        return [
            'name' => ['label' => 'Name', 'type' => 'string'],
            'parent_id' => ['label' => 'Inside', 'type' => 'relation', 'resolve' => fn ($id) => self::query()->whereKey($id)->value('name')],
            'slug' => ['label' => 'Address name', 'type' => 'string'],
            'photo_path' => ['label' => 'Photo', 'type' => 'file'],
            'sort_order' => ['label' => 'Order', 'type' => 'number'],
            'is_active' => ['label' => 'On', 'type' => 'boolean'],
            'shop_id' => ['hidden' => true],
        ];
    }

    public function photoUrl(): ?string
    {
        return $this->photo_path === null ? null : Storage::disk(ProductPhoto::DISK)->url($this->photo_path);
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsToMany<Product, $this> */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class)->withPivot('position')->withTimestamps();
    }

    /** The shop whose storefront pages show it (RefreshesStorefront). */
    public function storefrontShopId(): ?string
    {
        return $this->shop_id;
    }
}
