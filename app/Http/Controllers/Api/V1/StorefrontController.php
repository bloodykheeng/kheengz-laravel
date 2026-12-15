<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\Shop;
use App\Models\ShopSection;
use App\Services\Storefront;
use App\Support\Like;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What buyers read, with no account (D19, D32, D38): the marketplace home, categories with their filters, search,
 * and each open shop's homepage, sections and products. Only what is on sale (Product::onSale) of shops that are
 * selling ever shows. The vendor's preview of a shop not open yet is the one signed-in route. docs/storefront.md.
 */
#[Group('Storefront', 'A shop\'s look, its homepage and the public storefront.', weight: 7)]
class StorefrontController extends Controller
{
    private const SORTS = ['newest', 'price_asc', 'price_desc', 'name'];

    public function __construct(private readonly Storefront $storefront) {}

    /** The marketplace's front page: its top categories, what is new, and the shops selling. */
    public function home(): JsonResponse
    {
        $shops = Shop::query()->selling()->with('vendor')->latest('approved_at')->limit(12)->get();

        return response()->json(['data' => [
            'categories' => $this->storefront->topCategories(),
            'new_in' => $this->storefront->page(Product::query()->onSale(), 'newest', 1, 12)['data'],
            'shops' => $shops->map(fn (Shop $s) => $this->storefront->shopCard($s))->values(),
        ]]);
    }

    public function categories(): JsonResponse
    {
        return response()->json(['data' => $this->storefront->topCategories()]);
    }

    /** A category's products with its filters: `filter[<attribute id>]=<option id>,<option id>`. */
    public function category(Request $request, string $slug): JsonResponse
    {
        $category = Category::query()->where('slug', $slug)->where('is_active', true)->firstOrFail();
        $query = $this->listQuery($request);

        // Only the category's own List filters count; anything else in the address is ignored.
        $allowed = $category->effectiveAttributes()->map(fn (ProductAttribute $a) => $a->id)->all();
        $chosen = collect((array) $request->query('filter', []))
            ->only($allowed)
            ->map(fn ($value) => array_values(array_filter(array_map('trim', explode(',', (string) $value)))))
            ->filter()
            ->all();

        return response()->json([
            'category' => [
                'name' => $category->name,
                'slug' => $category->slug,
                'path' => $category->path(),
                'parent' => $category->parent ? ['name' => $category->parent->name, 'slug' => $category->parent->slug] : null,
                'children' => $category->children()->where('is_active', true)->orderBy('sort_order')->get()->map(fn (Category $c) => ['name' => $c->name, 'slug' => $c->slug])->values(),
            ],
            'facets' => $this->storefront->facets($category, $chosen),
            ...$this->storefront->page($this->storefront->inCategory($category, $chosen), $query['sort'], $query['page']),
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $query = $this->listQuery($request, true);

        return response()->json($this->storefront->page($this->storefront->search($query['q']), $query['sort'], $query['page']));
    }

    /** An open shop's front page. */
    public function shop(string $slug): JsonResponse
    {
        return response()->json(['data' => $this->storefront->shop($this->sellingShop($slug))]);
    }

    /** A shop's products: all of them, one section's, or a search within the shop. */
    public function shopProducts(Request $request, string $slug): JsonResponse
    {
        $shop = $this->sellingShop($slug);
        $query = $this->listQuery($request);
        $section = $request->filled('section')
            ? $shop->sections()->where('slug', (string) $request->query('section'))->where('is_active', true)->firstOrFail()
            : null;

        $products = $this->storefront->ofShop($shop)
            // With what is in the sections inside it (D53).
            ->when($section, fn (Builder $q) => $q->whereHas('sections', fn (Builder $s) => $s->whereIn('shop_sections.id', $section?->branchIds() ?? [])))
            ->when($query['q'] !== '', fn (Builder $q) => Like::contains($q, 'products.name', $query['q']));

        return response()->json([
            'section' => $section ? [
                'name' => $section->name,
                'slug' => $section->slug,
                'photo_url' => $section->photoUrl(),
                // The sections above it, top first, and the ones inside it that are on (D53): the page's trail and chips.
                'trail' => collect($section->lineage())->slice(0, -1)->map(fn (ShopSection $s) => ['name' => $s->name, 'slug' => $s->slug])->values(),
                'children' => $section->children()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get()->map(fn (ShopSection $s) => ['name' => $s->name, 'slug' => $s->slug])->values(),
            ] : null,
            ...$this->storefront->page($products, $query['sort'], $query['page']),
        ]);
    }

    public function shopProduct(string $slug, string $productSlug): JsonResponse
    {
        $shop = $this->sellingShop($slug);
        $product = $this->storefront->ofShop($shop)->where('products.slug', $productSlug)->firstOrFail();

        return response()->json(['data' => $this->storefront->product($product)]);
    }

    /** The vendor's view of their shop's page as buyers will see it, open or not yet. */
    public function preview(Shop $shop): JsonResponse
    {
        return response()->json(['data' => $this->storefront->shop($shop, true)]);
    }

    private function sellingShop(string $slug): Shop
    {
        return Shop::query()->selling()->where('slug', $slug)->firstOrFail();
    }

    /** @return array{q: string, sort: string, page: int} */
    private function listQuery(Request $request, bool $needsTerm = false): array
    {
        $validated = $request->validate([
            'q' => [$needsTerm ? 'required' : 'sometimes', 'nullable', 'string', 'min:2', 'max:100'],
            'sort' => ['sometimes', 'nullable', Rule::in(self::SORTS)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
        ], ['q.required' => 'Type what you are looking for.', 'q.min' => 'Type at least 2 letters.']);

        return ['q' => trim((string) ($validated['q'] ?? '')), 'sort' => $validated['sort'] ?? 'newest', 'page' => (int) ($validated['page'] ?? 1)];
    }
}
