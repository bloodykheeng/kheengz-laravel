<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\CornerStyle;
use App\Enums\FontPair;
use App\Http\Controllers\Controller;
use App\Http\Resources\ShopHomeSectionResource;
use App\Models\Shop;
use App\Support\Contrast;
use App\Support\ProductImage;
use App\Traits\LoggableTrait;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * How a shop looks to buyers (D19, D38): its logo, banner, two colours, fonts, corners and tagline, each falling
 * back to its shop type's defaults. Changed by whoever runs the shop while its catalogue may change.
 * docs/storefront.md.
 */
#[Group('Storefront', 'A shop\'s look, its homepage and the public storefront.', weight: 7)]
class ShopLookController extends Controller
{
    use LoggableTrait;

    private const HEX = 'regex:/^#[0-9A-Fa-f]{6}$/';

    /** The look, the type's defaults to go back to, and the homepage blocks. */
    public function show(Shop $shop): JsonResponse
    {
        return response()->json(['data' => $this->payload($shop)]);
    }

    /** Sent as multipart (POST with `_method=PUT`) when a logo or banner comes with it. A colour left empty goes back to the default. */
    public function update(Request $request, Shop $shop): JsonResponse
    {
        $validated = $request->validate([
            'brand_primary' => ['sometimes', 'nullable', self::HEX],
            'brand_accent' => ['sometimes', 'nullable', self::HEX],
            'font_pair' => ['sometimes', 'nullable', Rule::enum(FontPair::class)],
            'corner_style' => ['sometimes', 'nullable', Rule::enum(CornerStyle::class)],
            'tagline' => ['sometimes', 'nullable', 'string', 'max:120'],
            'logo' => ['sometimes', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:15360'],
            'banner' => ['sometimes', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:15360'],
            'remove_logo' => ['sometimes', 'boolean'],
            'remove_banner' => ['sometimes', 'boolean'],
        ], [
            'brand_primary.regex' => 'Pick the colour from the picker, or type it as #RRGGBB.',
            'brand_accent.regex' => 'Pick the colour from the picker, or type it as #RRGGBB.',
            'logo.max' => 'The logo is over 15 MB.',
            'banner.max' => 'The banner is over 15 MB.',
        ]);

        // Prices, links and the text on buttons are drawn in the main colour, so buyers must be able to read it.
        $primary = $validated['brand_primary'] ?? null;
        if ($primary !== null && ! Contrast::readableOnWhite($primary)) {
            $ratio = number_format(Contrast::ratio($primary, '#FFFFFF'), 1);
            throw ValidationException::withMessages(['brand_primary' => ["That colour is too light to read on white ({$ratio} to 1; it needs ".Contrast::MIN_TEXT.'). Pick a darker shade.']]);
        }

        $before = $this->captureOriginal($shop);
        $fields = collect($validated)->only(['brand_primary', 'brand_accent', 'font_pair', 'corner_style', 'tagline'])
            ->map(fn ($value, string $key) => in_array($key, ['brand_primary', 'brand_accent'], true) && $value !== null ? strtoupper($value) : $value)
            ->map(fn ($value) => is_string($value) ? (trim($value) ?: null) : $value);
        $shop->fill([...$fields->all(), 'updated_by' => $request->user()->id]);

        $old = [];
        foreach (['logo' => [512, 128], 'banner' => [1920, 960]] as $field => [$max, $thumb]) {
            $column = "{$field}_path";
            $file = $request->file($field);
            if ($file instanceof UploadedFile) {
                $stored = ProductImage::store((string) $file->get(), "shops/{$shop->id}/brand", $field, $max, $thumb, $field === 'logo' ? 200 : ProductImage::MIN_SIDE);
                Storage::disk('public')->delete($stored['thumb_path']);
                $old[] = $shop->{$column};
                $shop->{$column} = $stored['path'];
            } elseif ($request->boolean("remove_{$field}")) {
                $old[] = $shop->{$column};
                $shop->{$column} = null;
            }
        }
        $shop->save();
        // The files go once the row no longer points at them.
        foreach (array_filter($old) as $path) {
            Storage::disk('public')->delete($path);
        }

        $this->logActivity('shop_look_updated', "The look of {$shop->name} changed.", ['changes' => $this->buildChanges($shop, $before)], $shop);

        return response()->json(['message' => 'Saved. Buyers see the new look now.', 'data' => $this->payload($shop)]);
    }

    /** @return array<string, mixed> */
    private function payload(Shop $shop): array
    {
        return [
            'look' => $shop->look(),
            'chosen' => [
                'brand_primary' => $shop->brand_primary,
                'brand_accent' => $shop->brand_accent,
                'font_pair' => $shop->font_pair,
                'corner_style' => $shop->corner_style,
                'tagline' => $shop->tagline,
            ],
            'defaults' => $shop->shop_type->defaultPalette(),
            'address' => $shop->address(),
            'home_sections' => ShopHomeSectionResource::collection($shop->homeSections()->with(['products', 'items'])->get()),
        ];
    }
}
