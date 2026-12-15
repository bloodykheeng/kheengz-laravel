<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use App\Services\CategoryTree;
use App\Support\Like;
use App\Support\PerPage;
use App\Support\TreeLineage;
use App\Traits\LoggableTrait;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The marketplace's category tree (D32): read by vendors to place products, kept by the Admin
 * (`manage catalogue`). Read a level or a search at a time, paged (D42), never the whole tree.
 * docs/catalogue.md.
 */
#[Group('Catalogue', 'Categories, attributes, units and category requests.', weight: 5)]
class CategoryController extends Controller
{
    use LoggableTrait;

    public function __construct(private CategoryTree $tree) {}

    /**
     * One level of the tree, paged (D42: never the whole tree): `filter[parent_id]` (none for the top), in the
     * Admin's order. `filter[search]` looks through every level instead, by name, each row with its path.
     * Pickers add `filter[active]=1` (on, under parents that are on) and `filter[can_hold]` (`new`, or the id of
     * the category being moved: only categories it may go inside, never its own branch, never too deep).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'filter.parent_id' => ['sometimes', 'nullable', 'string'],
            'filter.search' => ['sometimes', 'nullable', 'string', 'max:80'],
            'filter.active' => ['sometimes', 'boolean'],
            'filter.can_hold' => ['sometimes', 'string'],
        ]);
        $search = trim((string) $request->input('filter.search'));

        $query = Category::query()->withCount(['products', 'children']);
        if ($search !== '') {
            Like::contains($query, 'name', $search)->orderBy('name');
        } else {
            $parentId = $request->input('filter.parent_id');
            $query->where('parent_id', $parentId ?: null)->orderBy('sort_order')->orderBy('name');
        }
        if ($request->boolean('filter.active')) {
            $off = Category::query()->where('is_active', false)->pluck('id')->map(fn ($id) => (string) $id)->all();
            $query->whereNotIn('id', [...$off, ...TreeLineage::descendantIds(Category::class, $off, Category::maxDepth())]);
        }
        if ($request->filled('filter.can_hold')) {
            $this->onlyThoseThatCanHold($query, (string) $request->input('filter.can_hold'));
        }

        $page = $query->orderBy('id')->paginate(PerPage::from($request))->appends($request->query());
        TreeLineage::apply($page->getCollection(), Category::class, Category::maxDepth());

        return CategoryResource::collection($page);
    }

    /** One category with its own attributes, its parents (for breadcrumbs) and, for the product form, their attributes too. */
    public function show(Category $category): CategoryResource
    {
        $category->load('productAttributes.options')->loadCount(['products', 'children']);
        $category->setRelation('effectiveAttributes', $category->effectiveAttributes());
        TreeLineage::apply([$category], Category::class, Category::maxDepth());

        return new CategoryResource($category);
    }

    public function store(Request $request): JsonResponse
    {
        $category = $this->tree->create($this->validated($request, null), $request->user());

        $this->logActivity('category_created', "Category {$category->path()} created.", ['snapshot' => $this->buildModelSnapshot($category)], $category);

        return response()->json(['message' => "{$category->name} added.", 'data' => new CategoryResource($category)], 201);
    }

    public function update(Request $request, Category $category): JsonResponse
    {
        $validated = $this->validated($request, $category);

        $before = $this->captureOriginal($category);
        $category->fill($validated);
        if ($category->isDirty(['name', 'parent_id'])) {
            $category->slug = $this->tree->uniqueSlug($category->name, $category->parent_id, $category->id);
        }
        $category->updated_by = $request->user()->id;
        $category->save();

        $this->logActivity('category_updated', "Category {$category->path()} updated.", ['changes' => $this->buildChanges($category, $before)], $category);

        return response()->json(['message' => 'Saved.', 'data' => new CategoryResource($category)]);
    }

    /** Only an empty one, never used: anything else is turned off instead, so no product loses its place. */
    public function destroy(Category $category): JsonResponse
    {
        abort_if($category->children()->exists(), 422, 'Move or delete the categories inside it first.');
        abort_if($category->products()->exists(), 422, 'Products are in this category. Turn it off instead, so they keep their place until moved.');
        abort_if(DB::table('category_requests')->where('category_id', $category->id)->orWhere('parent_id', $category->id)->exists(), 422, 'A vendor\'s request points at this category. Turn it off instead.');

        $snapshot = $this->buildModelSnapshot($category);
        $path = $category->path();
        DB::transaction(function () use ($category) {
            $category->productAttributes()->detach();
            $category->delete();
        });
        $this->logActivity('category_deleted', "Category {$path} deleted.", ['snapshot' => $snapshot], $category);

        return response()->json(['message' => "{$category->name} deleted."]);
    }

    /** One place up or down among its siblings (HasSortOrder): the marketplace menu follows. */
    public function move(Request $request, Category $category): JsonResponse
    {
        $direction = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]])['direction'];
        $category->moveInOrder($direction);
        $this->logActivity('category_moved', "Category {$category->path()} moved {$direction} in the order.", ['direction' => $direction], $category);

        return response()->json(['message' => 'Order saved.']);
    }

    /** Its own attributes, in the order given; children inherit them. */
    public function syncAttributes(Request $request, Category $category): JsonResponse
    {
        $validated = $request->validate([
            'attributes' => ['present', 'array', 'max:30'],
            'attributes.*.id' => ['required', 'string', 'distinct', Rule::exists('product_attributes', 'id')],
            'attributes.*.is_required' => ['sometimes', 'boolean'],
        ]);

        $inherited = collect($category->effectiveAttributes())->where('from_category_id', '!=', $category->id)->pluck('name', 'id');
        foreach ($validated['attributes'] as $i => $row) {
            if ($inherited->has($row['id'])) {
                throw ValidationException::withMessages(["attributes.{$i}.id" => ["{$inherited[$row['id']]} already comes from a category above this one."]]);
            }
        }

        $before = $this->captureOriginal($category);
        $category->productAttributes()->sync(collect($validated['attributes'])->values()->mapWithKeys(fn ($row, $i) => [
            $row['id'] => ['position' => $i, 'is_required' => (bool) ($row['is_required'] ?? false)],
        ])->all());
        $this->logActivity('category_attributes_updated', "Attributes of {$category->path()} updated.", ['changes' => $this->buildChanges($category, $before)], $category);

        return response()->json(['message' => 'Saved.', 'data' => $this->show($category)]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Category $category): array
    {
        $required = $category === null ? 'required' : 'sometimes';

        $validated = $request->validate([
            'name' => [$required, 'string', 'min:2', 'max:80'],
            'parent_id' => ['sometimes', 'nullable', 'string', Rule::exists('categories', 'id')],
            'icon' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^pi-[a-z0-9-]+$/'],
            'is_active' => ['sometimes', 'boolean'],
        ], ['icon.regex' => 'Choose an icon from the list.']);

        // A new category is checked by CategoryTree::create; an edit here, against where it ends up.
        if ($category !== null) {
            $parentId = array_key_exists('parent_id', $validated) ? $validated['parent_id'] : $category->parent_id;
            $this->tree->assertNameFree($validated['name'] ?? $category->name, $parentId, $category->id);
            if (array_key_exists('parent_id', $validated)) {
                $this->tree->assertPlacement($category, $parentId);
            }
        }

        return $validated;
    }

    /**
     * Narrows a picker to the categories `$moving` may go inside: `new` (a category not made yet) fits under
     * anything above the deepest level; an existing one never under itself or its own branch, and only where its
     * branch still ends within Category::maxDepth().
     *
     * @param  Builder<Category>  $query
     */
    private function onlyThoseThatCanHold(Builder $query, string $moving): void
    {
        $height = 1;
        $branch = [];
        if ($moving !== 'new') {
            $category = Category::query()->findOrFail($moving);
            $level = [(string) $category->id];
            $branch = [(string) $category->id];
            while (($level = Category::query()->whereIn('parent_id', $level)->pluck('id')->map(fn ($id) => (string) $id)->all()) !== []) {
                $branch = [...$branch, ...$level];
                $height++;
            }
        }

        // The ids at each depth, top first, one query a level: a parent may sit at most MAX_DEPTH - height deep.
        $allowed = [];
        $level = Category::query()->whereNull('parent_id')->pluck('id')->map(fn ($id) => (string) $id)->all();
        for ($depth = 1; $depth <= Category::maxDepth() - $height && $level !== []; $depth++) {
            $allowed = [...$allowed, ...$level];
            $level = Category::query()->whereIn('parent_id', $level)->pluck('id')->map(fn ($id) => (string) $id)->all();
        }

        $query->whereIn('id', array_values(array_diff($allowed, $branch)));
    }
}
