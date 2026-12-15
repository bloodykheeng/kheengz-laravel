<?php

namespace App\Services;

use App\Enums\AttributeInputType;
use App\Enums\HomeProductSource;
use App\Enums\HomeSectionKind;
use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\Location;
use App\Models\PriceBreak;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\ProductAttributeValue;
use App\Models\ProductOption;
use App\Models\ProductPhoto;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopHomeSection;
use App\Models\ShopHomeSectionItem;
use App\Models\ShopSection;
use App\Support\BusinessDate;
use App\Support\Like;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What buyers see (D19, D32, D38): the one place that decides which products are on sale (Product::onSale), how
 * a product card reads (its cover, its lowest price, whether any of it is in stock) and what a product page, a shop's
 * page and a category page carry. Every public endpoint and the vendor's preview build from here, so the preview is
 * exactly the storefront. docs/storefront.md.
 */
class Storefront
{
    /** Products on a storefront page: a grid of 24 fits a phone's scroll and a desktop's rows. */
    public const PER_PAGE = 24;

    /** On hand minus held for a variant, over every location, as SQL (stock levels: docs/stock.md). */
    private const FREE = '(select coalesce(sum(sl.on_hand - sl.reserved), 0) from stock_levels sl where sl.product_variant_id = v.id)';

    // ── Product cards ──────────────────────────────────────────────────────────

    /**
     * The fields a product card needs, on any query of products.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function withCardFields(Builder $query): Builder
    {
        $active = fn ($q) => $q->where('is_active', true);

        return $query
            ->with(['shop:id,name,slug,shop_type', 'photos' => fn ($q) => $q->limit(1)])
            ->withMin(['variants as min_price' => $active], 'price')
            ->withMax(['variants as was_price' => $active], 'compare_at_price')
            ->addSelect(['in_stock' => DB::table('product_variants as v')
                ->selectRaw('count(*) > 0')
                ->whereColumn('v.product_id', 'products.id')
                ->where('v.is_active', true)
                ->where(fn ($q) => $q->where('v.track_stock', false)->orWhereRaw(self::FREE.' > 0'))]);
    }

    /** @return array<string, mixed> */
    public function card(Product $product): array
    {
        /** @var ProductPhoto|null $cover */
        $cover = $product->photos->first();
        $min = (int) $product->getAttribute('min_price');
        $was = $product->getAttribute('was_price');

        return [
            'id' => $product->id,
            'slug' => $product->slug,
            'name' => $product->name,
            'cover' => $cover === null ? null : ['url' => $cover->url(), 'thumb_url' => $cover->thumbUrl(), 'width' => $cover->width, 'height' => $cover->height],
            'price' => $min,
            'was_price' => $was !== null && (int) $was > $min ? (int) $was : null,
            'in_stock' => (bool) $product->getAttribute('in_stock'),
            'shop' => ['name' => $product->shop->name, 'slug' => $product->shop->slug],
        ];
    }

    /**
     * A page of cards: newest first, or by price.
     *
     * @param  Builder<Product>  $query
     * @return array{data: list<array<string, mixed>>, meta: array{total: int, per_page: int, current_page: int, last_page: int}}
     */
    public function page(Builder $query, ?string $sort, int $page, int $perPage = self::PER_PAGE): array
    {
        $query = $this->withCardFields($query);
        match ($sort) {
            'price_asc' => $query->orderBy('min_price')->orderBy('products.id'),
            'price_desc' => $query->orderByDesc('min_price')->orderBy('products.id'),
            'name' => $query->orderBy('products.name')->orderBy('products.id'),
            default => $query->orderByDesc('products.published_at')->orderByDesc('products.id'),
        };

        /** @var LengthAwarePaginator<int, Product> $rows */
        $rows = $query->paginate($perPage, ['products.*'], 'page', $page);

        return [
            'data' => $rows->getCollection()->map(fn (Product $p) => $this->card($p))->values()->all(),
            'meta' => ['total' => $rows->total(), 'per_page' => $rows->perPage(), 'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage()],
        ];
    }

    // ── A product ──────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function product(Product $product): array
    {
        $product->load([
            'category',
            'shop.locations',
            'sections',
            'photos',
            'options.values',
            'attributeValues.productAttribute',
            'attributeValues.option',
            'variants' => fn ($q) => $q->where('is_active', true)->with(['optionValues.option', 'unit', 'priceBreaks']),
        ]);
        $free = $this->freeByVariant($product->variants->pluck('id')->all());

        return [
            'id' => $product->id,
            'slug' => $product->slug,
            'name' => $product->name,
            'description' => $product->description,
            'collect_only' => $product->collect_only,
            'category' => ['name' => $product->category->name, 'slug' => $product->category->slug, 'path' => $product->category->path()],
            'sections' => $product->sections->where('is_active', true)->map(fn (ShopSection $s) => ['name' => $s->name, 'slug' => $s->slug])->values(),
            'photos' => $product->photos->map(fn (ProductPhoto $p) => ['id' => $p->id, 'url' => $p->url(), 'thumb_url' => $p->thumbUrl(), 'width' => $p->width, 'height' => $p->height, 'variant_id' => $p->product_variant_id])->values(),
            'details' => $product->attributeValues->map(fn (ProductAttributeValue $v) => ['name' => $v->productAttribute->name, 'value' => $v->display()])->values(),
            'options' => $product->options->map(fn (ProductOption $o) => ['name' => $o->name, 'values' => $o->values->pluck('value')->values()])->values(),
            'variants' => $product->variants->map(function (ProductVariant $v) use ($free) {
                $available = $free[$v->id] ?? 0;
                $line = $v->low_stock_at === null ? null : Quantity::toMilli($v->low_stock_at);

                return [
                    'id' => $v->id,
                    'label' => $v->label(),
                    'option_values' => $v->optionValues->sortBy(fn ($ov) => $ov->option->position)->pluck('value')->values(),
                    'price' => $v->price,
                    'was_price' => $v->compare_at_price,
                    'unit' => ['name' => $v->unit->name, 'plural' => $v->unit->plural, 'allows_decimals' => $v->unit->allows_decimals],
                    'price_breaks' => $v->priceBreaks->map(fn (PriceBreak $b) => ['min_quantity' => (float) $b->min_quantity, 'unit_price' => $b->unit_price])->values(),
                    // What a buyer is told, never the exact count unless it is low (docs/storefront.md).
                    'stock' => match (true) {
                        ! $v->track_stock => ['state' => 'In stock', 'left' => null],
                        $available <= 0 => ['state' => 'Sold out', 'left' => 0],
                        $line !== null && $available <= $line => ['state' => 'Few left', 'left' => (float) Quantity::fromMilli($available)],
                        default => ['state' => 'In stock', 'left' => null],
                    },
                ];
            })->values(),
            'shop' => $this->shopCard($product->shop),
        ];
    }

    /**
     * What is free of each variant, in thousandths.
     *
     * @param  list<string>  $variantIds
     * @return array<string, int>
     */
    private function freeByVariant(array $variantIds): array
    {
        return DB::table('stock_levels')->whereIn('product_variant_id', $variantIds)
            ->groupBy('product_variant_id')
            ->selectRaw('product_variant_id, coalesce(sum(on_hand - reserved), 0) as free')
            ->pluck('free', 'product_variant_id')
            ->map(fn ($free) => Quantity::toMilli((string) $free))
            ->all();
    }

    // ── A shop ─────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function shopCard(Shop $shop): array
    {
        return [
            'name' => $shop->name,
            'slug' => $shop->slug,
            'shop_type' => $shop->shop_type,
            'address' => $shop->address(),
            'phone' => $shop->phone,
            'look' => $shop->look(),
        ];
    }

    /**
     * A shop's front page: its look, its sections, its locations and its homepage blocks, resolved.
     *
     * @return array<string, mixed>
     */
    public function shop(Shop $shop, bool $preview = false): array
    {
        $shop->load(['locations', 'homeSections' => fn ($q) => $q->where('is_active', true)->with(['items', 'shopSection'])]);
        // Which sections each product on sale is in; a section counts what is in the sections inside it too (D53).
        $placed = $this->ofShop($shop, $preview)
            ->join('product_shop_section as pss', 'pss.product_id', '=', 'products.id')
            ->get(['pss.shop_section_id as section_id', 'products.id as product_id'])
            ->groupBy('section_id')->map(fn ($rows) => $rows->pluck('product_id')->all());
        $branches = ShopSection::branchesOf($shop->id);
        $active = $shop->sections()->where('is_active', true)->get()->keyBy('id');
        // A section shows only when it and every section above it are on.
        $shown = $active->filter(function (ShopSection $s) use ($active) {
            for ($parentId = $s->parent_id, $hops = 0; $parentId !== null && $hops <= ShopSection::maxDepth(); $hops++) {
                if (! isset($active[$parentId])) {
                    return false;
                }
                $parentId = $active[$parentId]->parent_id;
            }

            return true;
        });
        $sections = $shown
            ->map(fn (ShopSection $s) => [
                'name' => $s->name,
                'slug' => $s->slug,
                'parent_slug' => $s->parent_id !== null ? ($shown[$s->parent_id]->slug ?? null) : null,
                'photo_url' => $s->photoUrl(),
                'products_count' => collect($branches[$s->id] ?? [$s->id])->filter(fn (string $id) => isset($shown[$id]))
                    ->flatMap(fn (string $id) => $placed[$id] ?? [])->unique()->count(),
            ])
            ->values();

        return [
            ...$this->shopCard($shop),
            'description' => $shop->description,
            // The business day it began (D42), for "In business since 2019".
            'in_business_since' => $shop->in_business_since === null ? null : BusinessDate::dayOf($shop->in_business_since)->toDateString(),
            'sections' => $sections,
            'locations' => $shop->locations->map(fn (Location $l) => ['name' => $l->name, 'address' => $l->address, 'area' => $l->area, 'opening_hours' => $l->opening_hours, 'is_default' => $l->is_default])->values(),
            // Whether buyers may collect (D40). Delivery to a place is priced at checkout, by the shop's nearest terms (D42).
            'delivery' => ['allows_pickup' => (bool) $shop->allows_pickup],
            'home' => $shop->homeSections->map(fn (ShopHomeSection $h) => $this->block($shop, $h, $preview))->filter()->values(),
        ];
    }

    /**
     * One homepage block as the storefront draws it; null when it has nothing to show (a Products row with no
     * product on sale, a promo whose countdown has ended).
     *
     * @return array<string, mixed>|null
     */
    private function block(Shop $shop, ShopHomeSection $h, bool $preview): ?array
    {
        $base = ['id' => $h->id, 'kind' => $h->kind, 'title' => $h->title, 'body' => $h->body, 'image_url' => $h->imageUrl()];

        return match ($h->kind) {
            HomeSectionKind::Products => ($products = $this->blockProducts($shop, $h, $preview)) === [] ? null : [
                ...$base,
                'products' => $products,
                'section' => $h->product_source === HomeProductSource::Section && $h->shopSection ? ['name' => $h->shopSection->name, 'slug' => $h->shopSection->slug] : null,
            ],
            HomeSectionKind::PromoBanner => $h->ends_at !== null && $h->ends_at->isPast() ? null : [
                ...$base,
                'ends_at' => $h->ends_at?->toISOString(),
                'section' => $h->shopSection ? ['name' => $h->shopSection->name, 'slug' => $h->shopSection->slug] : null,
            ],
            HomeSectionKind::Questions => $h->items->isEmpty() ? null : [...$base, 'items' => $h->items->map(fn (ShopHomeSectionItem $i) => ['question' => $i->question, 'answer' => $i->answer])->values()],
            default => $base,
        };
    }

    /** @return list<array<string, mixed>> */
    private function blockProducts(Shop $shop, ShopHomeSection $h, bool $preview): array
    {
        $query = $this->withCardFields($this->ofShop($shop, $preview));
        match ($h->product_source) {
            HomeProductSource::Section => $query->whereHas('sections', fn ($q) => $q->whereIn('shop_sections.id', ShopSection::branchesOf($shop->id)[(string) $h->shop_section_id] ?? [$h->shop_section_id]))->orderByDesc('products.published_at')->orderByDesc('products.id'),
            HomeProductSource::Chosen => $query->join('shop_home_section_product as hsp', fn ($j) => $j->on('hsp.product_id', '=', 'products.id')->where('hsp.shop_home_section_id', $h->id))->orderBy('hsp.position')->orderBy('products.id'),
            default => $query->orderByDesc('products.published_at')->orderByDesc('products.id'),
        };

        return $query->limit(ShopHomeSection::MAX_PRODUCTS)->get(['products.*'])->map(fn (Product $p) => $this->card($p))->values()->all();
    }

    /**
     * A shop's products buyers see; in the vendor's preview, every product that is on sale whether or not the shop
     * is open yet, so a shop under review can be seen as it will look.
     *
     * @return Builder<Product>
     */
    public function ofShop(Shop $shop, bool $preview = false): Builder
    {
        $query = $preview
            ? Product::query()->where('products.status', ProductStatus::Active)->whereNull('products.blocked_at')
            : Product::query()->onSale();

        return $query->where('products.shop_id', $shop->id);
    }

    // ── The marketplace ────────────────────────────────────────────────────────

    /**
     * The ids of a category and everything under it, from one read of the tree.
     *
     * @return list<string>
     */
    public function branch(Category $category): array
    {
        $children = Category::query()->where('is_active', true)->get(['id', 'parent_id'])->groupBy('parent_id');
        $ids = [$category->id];
        for ($i = 0; $i < count($ids); $i++) {
            foreach ($children[$ids[$i]] ?? [] as $child) {
                $ids[] = $child->id;
            }
        }

        return $ids;
    }

    /**
     * Products on sale in a category's branch, narrowed by the chosen choices of its List attributes
     * (`{attributeId: [optionId, ...]}`): a product matches a choice through its details, or through one of its
     * own option values counted as that choice (D32). Several choices of one attribute widen; attributes narrow.
     *
     * @param  array<string, list<string>>  $chosen
     * @return Builder<Product>
     */
    public function inCategory(Category $category, array $chosen): Builder
    {
        $query = Product::query()->onSale()->whereIn('products.category_id', $this->branch($category));
        foreach ($chosen as $optionIds) {
            $query->where(fn (Builder $q) => $this->matchesChoices($q, $optionIds));
        }

        return $query;
    }

    /**
     * The filters a category offers, each choice with how many products on sale have it (within the other chosen
     * filters, as shops' filters count).
     *
     * @param  array<string, list<string>>  $chosen
     * @return list<array<string, mixed>>
     */
    public function facets(Category $category, array $chosen): array
    {
        $facets = [];
        foreach ($category->effectiveAttributes()->filter(fn (ProductAttribute $a) => $a->input_type === AttributeInputType::List) as $attribute) {
            $others = array_diff_key($chosen, [$attribute->id => true]);
            $base = $this->inCategory($category, $others)->pluck('products.id');
            if ($base->isEmpty()) {
                continue;
            }
            $choices = $attribute->options->map(fn (ProductAttributeOption $o) => [
                'id' => $o->id,
                'value' => $o->value,
                'count' => Product::query()->whereIn('products.id', $base)->where(fn (Builder $q) => $this->matchesChoices($q, [$o->id]))->count(),
                'chosen' => in_array($o->id, $chosen[$attribute->id] ?? [], true),
            ])->filter(fn (array $c) => $c['count'] > 0 || $c['chosen'])->values();
            if ($choices->isNotEmpty()) {
                $facets[] = ['id' => $attribute->id, 'name' => $attribute->name, 'choices' => $choices];
            }
        }

        return $facets;
    }

    /**
     * @param  Builder<Product>  $q
     * @param  list<string>  $optionIds
     */
    private function matchesChoices(Builder $q, array $optionIds): void
    {
        $q->whereIn('products.id', DB::table('product_attribute_values')->whereIn('product_attribute_option_id', $optionIds)->select('product_id'))
            ->orWhereIn('products.id', DB::table('product_options as po')
                ->join('product_option_values as pov', 'pov.product_option_id', '=', 'po.id')
                ->whereIn('pov.product_attribute_option_id', $optionIds)
                ->select('po.product_id'));
    }

    /**
     * The marketplace's search: product, shop and category names, on sale only.
     *
     * @return Builder<Product>
     */
    public function search(string $term): Builder
    {
        return Product::query()->onSale()->where(fn (Builder $q) => Like::contains($q, 'products.name', $term)
            ->orWhereHas('shop', fn (Builder $s) => Like::contains($s, 'shops.name', $term))
            ->orWhereHas('category', fn (Builder $c) => Like::contains($c, 'categories.name', $term)));
    }

    /**
     * The top categories with how many products are on sale under each.
     *
     * @return Collection<int, array{name: string, slug: string, icon: string|null, products_count: int}>
     */
    public function topCategories(): Collection
    {
        return Category::query()->where('is_active', true)->whereNull('parent_id')->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (Category $c) => ['name' => $c->name, 'slug' => $c->slug, 'icon' => $c->icon, 'products_count' => Product::query()->onSale()->whereIn('products.category_id', $this->branch($c))->count()])
            ->values();
    }
}
