<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Location;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\Shop;
use App\Models\ShopSection;
use App\Models\Unit;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What the phone app's product form needs to work offline (plan-mobile-app.md step 3, docs/phone-app.md), in one
 * small download kept on the phone and refreshed now and then: the active categories with their paths and the
 * details each asks for, those details with their choices, the units, and the person's shops with their sections and
 * places. The tree is small (hundreds of rows, D42): sent whole here because the phone cannot ask for a level while
 * offline.
 */
#[Group('Phone app', 'What the phone app keeps to work offline.', weight: 20)]
class PhoneCatalogueController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $shops = Shop::query()->runBy($request->user())
            ->with(['sections' => fn ($q) => $q->where('is_active', true), 'locations:id,shop_id,name,is_default'])
            ->orderBy('name')
            ->get(['id', 'name', 'shop_type']);
        abort_if($shops->isEmpty(), 403, 'Only people who run a shop can add products.');

        $all = Category::query()->get(['id', 'name', 'parent_id', 'is_active', 'sort_order']);
        $byId = $all->keyBy('id');
        $rootIdByName = $all->whereNull('parent_id')->where('is_active', true)->pluck('id', 'name');
        // Each category's own details, in their order: plain rows from the link table.
        $detailsOf = [];
        foreach (DB::table('category_product_attribute')->orderBy('position')->get(['category_id', 'product_attribute_id', 'is_required']) as $link) {
            $detailsOf[(string) $link->category_id][] = ['id' => (string) $link->product_attribute_id, 'is_required' => (bool) $link->is_required];
        }

        $path = function (Category $category) use ($byId): string {
            $names = [$category->name];
            $parentId = $category->parent_id;
            for ($depth = 0; $parentId !== null && $depth < Category::maxDepth(); $depth++) {
                $parent = $byId[$parentId] ?? null;
                if ($parent === null) {
                    break;
                }
                array_unshift($names, $parent->name);
                $parentId = $parent->parent_id;
            }

            return implode(' › ', $names);
        };

        return response()->json([
            'categories' => $all->where('is_active', true)->map(fn (Category $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'parent_id' => $c->parent_id,
                'path' => $path($c),
                'sort_order' => $c->sort_order,
                // Its own details; the phone adds its parents' (Category::effectiveAttributes).
                'attributes' => $detailsOf[$c->id] ?? [],
            ])->sortBy('path')->values(),
            'attributes' => ProductAttribute::query()->with('options')->orderBy('name')->get()->map(fn (ProductAttribute $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'input_type' => $a->input_type,
                'unit' => $a->unit,
                'hint' => $a->hint,
                'options' => $a->options->map(fn (ProductAttributeOption $o) => ['id' => $o->id, 'value' => $o->value])->values(),
            ])->values(),
            'units' => Unit::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get()->map(fn (Unit $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'plural' => $u->plural,
                'allows_decimals' => (bool) $u->allows_decimals,
            ])->values(),
            'shops' => $shops->map(fn (Shop $s) => [
                'id' => $s->id,
                'name' => $s->name,
                // The top categories its type sells in, offered first on the form (ShopType::categoryRoots, D52).
                'category_ids' => collect($s->shop_type->categoryRoots())->map(fn (string $name) => $rootIdByName[$name] ?? null)->filter()->values(),
                // With where each sits ("Audio › Earphones"), D53.
                'sections' => $s->sections->map(fn (ShopSection $x) => ['id' => $x->id, 'name' => $x->name, 'parent_id' => $x->parent_id, 'path' => $x->path($s->sections->keyBy('id'))])->values(),
                'locations' => $s->locations->map(fn (Location $l) => ['id' => $l->id, 'name' => $l->name, 'is_default' => (bool) $l->is_default])->values(),
            ])->values(),
        ]);
    }
}
