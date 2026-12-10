<?php

namespace App\Models;

use App\Contracts\HasSnapshotSchema;
use App\Models\Concerns\RefreshesStorefront;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * A place on Kheengz's one list (D40, D42): a country, or a place inside another, as deep as the country needs
 * (Uganda › Buganda › Kampala › Nakawa division › ... › village). Buyers find theirs by search; shops set terms on
 * any place, covering everything under it (ShopDeliveryArea). Kept by the Admin, listed by name. docs/orders.md.
 *
 * @property string $id
 * @property string|null $parent_id
 * @property string $name
 * @property string $level
 * @property string|null $latitude
 * @property string|null $longitude
 * @property bool $is_active
 * @property-read DeliveryArea|null $parent
 * @property-read int|null $places_count
 * @property-read int|null $shop_areas_count
 */
class DeliveryArea extends Model implements HasSnapshotSchema
{
    use HasUlids, RefreshesStorefront;

    /** Uganda's register is 7 deep (country to village); one spare level for a city that needs it. */
    public const MAX_DEPTH = 8;

    /** How many places above it a label names after the place itself. */
    private const LABEL_ABOVE = 3;

    /**
     * Every place that is off and everything under it, as one recursive query (MySQL 8 and SQLite both run it).
     * `is_active = 0` is written in, not bound: SQLite would compare a bound false as text.
     */
    private const OFF_BRANCHES = 'with recursive off_places(id) as ('
        .'select id from delivery_areas where is_active = 0 '
        .'union all select d.id from delivery_areas d join off_places o on d.parent_id = o.id'
        .') select id from off_places';

    protected $fillable = ['parent_id', 'name', 'level', 'latitude', 'longitude', 'is_active', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'latitude' => 'decimal:7', 'longitude' => 'decimal:7'];
    }

    /** @return array<string, array<string, mixed>> */
    public static function snapshotSchema(): array
    {
        return [
            'name' => ['label' => 'Name', 'type' => 'string'],
            'level' => ['label' => 'Level', 'type' => 'string'],
            'latitude' => ['label' => 'Latitude', 'type' => 'string'],
            'longitude' => ['label' => 'Longitude', 'type' => 'string'],
            'is_active' => ['label' => 'On', 'type' => 'boolean'],
        ];
    }

    /** @return BelongsTo<DeliveryArea, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** The places directly inside it. @return HasMany<DeliveryArea, $this> */
    public function places(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<ShopDeliveryArea, $this> */
    public function shopAreas(): HasMany
    {
        return $this->hasMany(ShopDeliveryArea::class);
    }

    /**
     * Places a buyer can choose: on, with nothing above them off.
     *
     * @param  Builder<DeliveryArea>  $query
     */
    public function scopeUsable(Builder $query): void
    {
        $query->where('delivery_areas.is_active', true)->whereRaw('delivery_areas.id not in ('.self::OFF_BRANCHES.')');
    }

    /**
     * The place and every place above it, top first, in one recursive query.
     *
     * @return Collection<int, DeliveryArea>
     */
    public function lineage(): Collection
    {
        $chain = self::query()
            ->fromRaw('(with recursive up as ('
                .'select delivery_areas.*, 0 as hops from delivery_areas where id = ? '
                .'union all select p.*, up.hops + 1 from delivery_areas p join up on p.id = up.parent_id'
                .') select * from up where hops < ?) as delivery_areas', [$this->id, self::MAX_DEPTH])
            ->orderByDesc('hops')
            ->get();

        return $chain->each(fn (DeliveryArea $place) => $place->offsetUnset('hops'))->values();
    }

    /** On, and nothing above it off. */
    public function isUsable(): bool
    {
        return $this->lineage()->every(fn (DeliveryArea $place) => $place->is_active);
    }

    /**
     * What a buyer, a rider and an SMS read: "Ntinda, Nakawa division, Kampala, Buganda". Uses the ancestors
     * TreeLineage set on a page of rows, else reads them.
     */
    public function label(): string
    {
        $above = $this->getAttribute('tree_ancestors');
        $names = is_array($above)
            ? [...array_column($above, 'name'), $this->name]
            : $this->lineage()->pluck('name')->all();

        return self::labelFrom($names);
    }

    /**
     * The place and up to three above it, most specific first; the country is left out below it, and a name the
     * level above repeats ("Nakawa division" as county and sub-county) is said once.
     *
     * @param  list<string>  $namesTopFirst
     */
    public static function labelFrom(array $namesTopFirst): string
    {
        $names = count($namesTopFirst) > 1 ? array_slice($namesTopFirst, 1) : $namesTopFirst;
        $said = [];
        foreach (array_reverse($names) as $name) {
            if ($said === [] || mb_strtolower(end($said)) !== mb_strtolower($name)) {
                $said[] = $name;
            }
        }

        return implode(', ', array_slice($said, 0, 1 + self::LABEL_ABOVE));
    }

    /** Every shop's terms name places, so a change refreshes the whole storefront (RefreshesStorefront). */
    public function storefrontShopId(): ?string
    {
        return null;
    }
}
