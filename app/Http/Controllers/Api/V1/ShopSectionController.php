<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ShopSectionResource;
use App\Models\Shop;
use App\Models\ShopSection;
use App\Support\ProductImage;
use App\Traits\LoggableTrait;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A shop's own sections (D32), inside each other as the shop likes (D53: Audio › Earphones › Wireless), named and
 * ordered by the vendor among the sections beside them. How deep and how many: config/catalogue.php. Every section
 * comes in one list with its parent, so screens draw the tree. docs/catalogue.md.
 */
#[Group('Products', 'Shop sections, products, variants and photos.', weight: 6)]
class ShopSectionController extends Controller
{
    use LoggableTrait;

    public function index(Shop $shop): AnonymousResourceCollection
    {
        return ShopSectionResource::collection($this->tree($shop));
    }

    /**
     * Every section of the shop with its path, in menu order: each followed by the sections inside it.
     *
     * @return list<ShopSection>
     */
    private function tree(Shop $shop): array
    {
        $all = $shop->sections()->withCount('products')->get();
        $byId = $all->keyBy('id');
        $all->each(function (ShopSection $s) use ($byId) {
            $line = $s->lineage($byId);
            $s->setAttribute('path_text', collect($line)->pluck('name')->implode(' › '));
            $s->setAttribute('depth_value', count($line));
        });
        $children = $all->groupBy(fn (ShopSection $s) => $s->parent_id ?? '');
        $ordered = [];
        $walk = function (string $parent) use (&$walk, &$ordered, $children) {
            foreach ($children[$parent] ?? [] as $s) {
                $ordered[] = $s;
                $walk($s->id);
            }
        };
        $walk('');

        return $ordered;
    }

    public function store(Request $request, Shop $shop): JsonResponse
    {
        abort_if($shop->sections()->count() >= ShopSection::maxPerShop(), 422, 'A shop can have '.ShopSection::maxPerShop().' sections. Join two, or remove one you no longer use.');
        $validated = $this->validated($request, $shop, null);
        $by = $request->user()->id;

        $section = $shop->sections()->create([
            'parent_id' => $validated['parent_id'] ?? null,
            'name' => $validated['name'],
            'slug' => $this->uniqueSlug($shop, $validated['name'], $validated['parent_id'] ?? null, null),
            'is_active' => $validated['is_active'] ?? true,
            'created_by' => $by,
            'updated_by' => $by,
        ]);
        $this->storePhoto($request, $section);

        $this->logActivity('shop_section_created', "Section {$section->name} added to {$shop->name}.", ['snapshot' => $this->buildModelSnapshot($section)], $section);

        return response()->json(['message' => "{$section->name} added.", 'data' => new ShopSectionResource($section)], 201);
    }

    /** Sent as multipart when a photo comes with it (POST with `_method=PUT`). */
    public function update(Request $request, Shop $shop, ShopSection $section): JsonResponse
    {
        $validated = $this->validated($request, $shop, $section);

        $before = $this->captureOriginal($section);
        $section->fill([...collect($validated)->except(['photo', 'remove_photo'])->all(), 'updated_by' => $request->user()->id]);
        if ($section->isDirty('parent_id')) {
            // Moved: last among its new neighbours.
            $section->sort_order = (int) $section->sortSiblings()->whereKeyNot($section->id)->max('sort_order') + 1;
        }
        if ($section->isDirty(['name', 'parent_id'])) {
            $section->slug = $this->uniqueSlug($shop, $section->name, $section->parent_id, $section->id);
        }
        $section->save();
        if ($request->boolean('remove_photo') && $section->photo_path) {
            Storage::disk('public')->delete($section->photo_path);
            $section->update(['photo_path' => null]);
        }
        $this->storePhoto($request, $section);

        $this->logActivity('shop_section_updated', "Section {$section->name} of {$shop->name} updated.", ['changes' => $this->buildChanges($section, $before)], $section);

        return response()->json(['message' => 'Saved.', 'data' => new ShopSectionResource($section->loadCount('products'))]);
    }

    /** Its products stay in the shop; they only leave this section. One with sections inside waits until they move. */
    public function destroy(Shop $shop, ShopSection $section): JsonResponse
    {
        if ($section->children()->exists()) {
            throw ValidationException::withMessages(['section' => ["{$section->name} has sections inside it. Move them out or remove them first."]]);
        }
        $snapshot = $this->buildModelSnapshot($section);
        DB::transaction(function () use ($section) {
            $section->products()->detach();
            $section->delete();
        });
        $this->logActivity('shop_section_deleted', "Section {$section->name} removed from {$shop->name}.", ['snapshot' => $snapshot], $section);

        return response()->json(['message' => "{$section->name} removed. Its products are still in the shop."]);
    }

    /** One place up or down in the shop's menu (HasSortOrder). */
    public function move(Request $request, Shop $shop, ShopSection $section): JsonResponse
    {
        $direction = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]])['direction'];
        $section->moveInOrder($direction);
        $this->logActivity('shop_section_moved', "Section {$section->name} of {$shop->name} moved {$direction}.", ['direction' => $direction], $section);

        return response()->json(['message' => 'Order saved.', 'data' => ShopSectionResource::collection($this->tree($shop))]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Shop $shop, ?ShopSection $section): array
    {
        $required = $section === null ? 'required' : 'sometimes';

        $validated = $request->validate([
            'name' => [$required, 'string', 'min:2', 'max:60'],
            'parent_id' => ['sometimes', 'nullable', 'string', Rule::exists('shop_sections', 'id')->where('shop_id', $shop->id)],
            'is_active' => ['sometimes', 'boolean'],
            'photo' => ['sometimes', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:15360'],
            'remove_photo' => ['sometimes', 'boolean'],
        ], ['photo.max' => 'The photo is over 15 MB.', 'parent_id.exists' => 'That section is not in this shop.']);

        $parentId = array_key_exists('parent_id', $validated) ? $validated['parent_id'] : $section?->parent_id;
        if ($parentId !== null && array_key_exists('parent_id', $validated)) {
            $this->checkPlace($shop, $section, $parentId);
        }

        // "School" and "school" are one section to a buyer, whatever the database's collation says; the same name may
        // sit under two different sections ("Clothing" under Women and under Men).
        $name = isset($validated['name']) ? trim($validated['name']) : $section?->name;
        if (isset($validated['name']) || array_key_exists('parent_id', $validated)) {
            $taken = $shop->sections()->whereRaw('lower(name) = ?', [mb_strtolower((string) $name)])
                ->when($parentId, fn ($q) => $q->where('parent_id', $parentId), fn ($q) => $q->whereNull('parent_id'))
                ->when($section, fn ($q) => $q->whereKeyNot($section->id))->exists();
            if ($taken) {
                throw ValidationException::withMessages(['name' => [$parentId ? 'That section already has one with this name inside it.' : 'Your shop already has a section with that name.']]);
            }
        }
        if (isset($validated['name'])) {
            $validated['name'] = $name;
        }

        return $validated;
    }

    /** Never inside itself or a section inside it, and never deeper than config/catalogue.php allows (D53). */
    private function checkPlace(Shop $shop, ?ShopSection $section, string $parentId): void
    {
        $branches = ShopSection::branchesOf($shop->id);
        if ($section !== null && in_array($parentId, $branches[$section->id] ?? [$section->id], true)) {
            throw ValidationException::withMessages(['parent_id' => ['A section cannot go inside itself or a section inside it.']]);
        }
        $byId = $shop->sections()->get()->keyBy('id');
        $parentDepth = count($byId[$parentId]->lineage($byId));
        // How many levels the section brings with it: 1, or more when it has sections inside.
        $height = 1;
        if ($section !== null) {
            $height = collect($branches[$section->id] ?? [])->map(fn (string $id) => count($byId[$id]->lineage($byId)) - count($section->lineage($byId)) + 1)->max() ?? 1;
        }
        if ($parentDepth + $height > ShopSection::maxDepth()) {
            throw ValidationException::withMessages(['parent_id' => ['Sections can sit at most '.ShopSection::maxDepth().' levels deep. Choose a higher section.']]);
        }
    }

    private function storePhoto(Request $request, ShopSection $section): void
    {
        if (! $request->hasFile('photo')) {
            return;
        }
        $stored = ProductImage::store((string) $request->file('photo')?->get(), "shops/{$section->shop_id}/sections", 'photo');
        Storage::disk('public')->delete($stored['path']);
        $old = $section->photo_path;
        $section->update(['photo_path' => $stored['thumb_path']]);
        if ($old) {
            Storage::disk('public')->delete($old);
        }
    }

    /** Its own name's slug; one inside another that is taken gets its parent's slug in front ("men-clothing"). */
    private function uniqueSlug(Shop $shop, string $name, ?string $parentId, ?string $ignore): string
    {
        $base = Str::slug($name) ?: 'section';
        $taken = fn (string $slug) => $shop->sections()->where('slug', $slug)->when($ignore, fn ($q) => $q->whereKeyNot($ignore))->exists();
        if ($parentId !== null && $taken($base)) {
            $base = Str::limit(ShopSection::query()->whereKey($parentId)->value('slug').'-'.$base, 70, '');
        }
        $slug = $base;
        for ($n = 2; $taken($slug); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }
}
