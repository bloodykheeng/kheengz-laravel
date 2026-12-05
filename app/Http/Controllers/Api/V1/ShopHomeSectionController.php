<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\HomeProductSource;
use App\Enums\HomeSectionKind;
use App\Http\Controllers\Controller;
use App\Http\Resources\ShopHomeSectionResource;
use App\Models\Shop;
use App\Models\ShopHomeSection;
use App\Services\ShopHomepage;
use App\Traits\LoggableTrait;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * A shop's homepage blocks (D19, D38): added, filled, turned off, moved up and down and removed by whoever runs the
 * shop. The kinds and their rules are in ShopHomepage. A short list, so not paged. docs/storefront.md.
 */
#[Group('Storefront', 'A shop\'s look, its homepage and the public storefront.', weight: 7)]
class ShopHomeSectionController extends Controller
{
    use LoggableTrait;

    public function __construct(private readonly ShopHomepage $homepage) {}

    public function index(Shop $shop): AnonymousResourceCollection
    {
        return $this->blocks($shop);
    }

    public function store(Request $request, Shop $shop): JsonResponse
    {
        $block = $this->homepage->save($shop, null, $this->validated($request, $shop, null), $this->image($request), false, $request->user());

        $this->logActivity('shop_home_section_created', "{$block->kind->value} block added to the homepage of {$shop->name}.", ['snapshot' => $this->buildModelSnapshot($block)], $block);

        return response()->json(['message' => "{$block->kind->value} block added.", 'data' => $this->blocks($shop)], 201);
    }

    /** Only what changes (a field left out keeps its value). Sent as multipart (POST with `_method=PUT`) when an image comes with it. */
    public function update(Request $request, Shop $shop, ShopHomeSection $homeSection): JsonResponse
    {
        $before = $this->captureOriginal($homeSection);
        $block = $this->homepage->save($shop, $homeSection, $this->validated($request, $shop, $homeSection), $this->image($request), $request->boolean('remove_image'), $request->user());

        $this->logActivity('shop_home_section_updated', "{$block->kind->value} block on the homepage of {$shop->name} updated.", ['changes' => $this->buildChanges($block, $before)], $block);

        return response()->json(['message' => 'Saved.', 'data' => $this->blocks($shop)]);
    }

    public function destroy(Shop $shop, ShopHomeSection $homeSection): JsonResponse
    {
        $snapshot = $this->buildModelSnapshot($homeSection);
        $this->homepage->delete($homeSection);
        $this->logActivity('shop_home_section_deleted', "{$homeSection->kind->value} block removed from the homepage of {$shop->name}.", ['snapshot' => $snapshot], $homeSection);

        return response()->json(['message' => "{$homeSection->kind->value} block removed.", 'data' => $this->blocks($shop)]);
    }

    /** One place up or down the page (HasSortOrder). */
    public function move(Request $request, Shop $shop, ShopHomeSection $homeSection): JsonResponse
    {
        $direction = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]])['direction'];
        $homeSection->moveInOrder($direction);
        $this->logActivity('shop_home_section_moved', "{$homeSection->kind->value} block on the homepage of {$shop->name} moved {$direction}.", ['direction' => $direction], $homeSection);

        return response()->json(['message' => 'Order saved.', 'data' => $this->blocks($shop)]);
    }

    private function blocks(Shop $shop): AnonymousResourceCollection
    {
        return ShopHomeSectionResource::collection($shop->homeSections()->with(['products', 'items'])->get());
    }

    private function image(Request $request): ?UploadedFile
    {
        $file = $request->file('image');

        return $file instanceof UploadedFile ? $file : null;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Shop $shop, ?ShopHomeSection $block): array
    {
        return $request->validate([
            'kind' => [$block === null ? 'required' : 'prohibited', Rule::enum(HomeSectionKind::class)],
            'title' => ['sometimes', 'nullable', 'string', 'max:80'],
            'body' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'image' => ['sometimes', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:15360'],
            'remove_image' => ['sometimes', 'boolean'],
            'product_source' => ['sometimes', 'nullable', Rule::enum(HomeProductSource::class)],
            'shop_section_id' => ['sometimes', 'nullable', Rule::exists('shop_sections', 'id')->where('shop_id', $shop->id)],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after:now'],
            'is_active' => ['sometimes', 'boolean'],
            'product_ids' => ['sometimes', 'array', 'max:'.ShopHomeSection::MAX_PRODUCTS],
            'product_ids.*' => ['string', 'distinct', Rule::exists('products', 'id')->where('shop_id', $shop->id)],
            'items' => ['sometimes', 'array', 'max:'.ShopHomeSection::MAX_QUESTIONS],
            'items.*.question' => ['required', 'string', 'max:200'],
            'items.*.answer' => ['required', 'string', 'max:1000'],
        ], [
            'kind.prohibited' => 'A block keeps its kind. Remove it and add another kind instead.',
            'image.max' => 'The picture is over 15 MB.',
            'ends_at.after' => 'The promotion must end in the future.',
            'product_ids.max' => 'A row shows at most '.ShopHomeSection::MAX_PRODUCTS.' products.',
            'product_ids.*.exists' => 'One of the products is not in this shop.',
            'shop_section_id.exists' => 'That section is not in this shop.',
            'items.max' => 'Keep it to '.ShopHomeSection::MAX_QUESTIONS.' questions.',
            'items.*.question.required' => 'Write the question.',
            'items.*.answer.required' => 'Write the answer.',
        ]);
    }
}
