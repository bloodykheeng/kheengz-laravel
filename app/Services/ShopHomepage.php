<?php

namespace App\Services;

use App\Enums\HomeProductSource;
use App\Enums\HomeSectionKind;
use App\Models\Shop;
use App\Models\ShopHomeSection;
use App\Models\User;
use App\Support\ProductImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * A shop's homepage blocks (D19, D38): the four every shop starts with, and saving one by its kind's rules. The
 * kinds are a fixed list in code, so a vendor arranges and fills blocks but never adds code. docs/storefront.md.
 */
class ShopHomepage
{
    /** A new shop's page, until its vendor changes it: a hero, its sections, what is new, where to find it. */
    public function ensureDefaults(Shop $shop, ?User $by): void
    {
        if ($shop->homeSections()->exists()) {
            return;
        }

        DB::transaction(function () use ($shop, $by) {
            foreach ([
                ['kind' => HomeSectionKind::Hero],
                ['kind' => HomeSectionKind::ShopSections, 'title' => 'Shop by section'],
                ['kind' => HomeSectionKind::Products, 'title' => 'New in', 'product_source' => HomeProductSource::Newest],
                ['kind' => HomeSectionKind::VisitUs, 'title' => 'Visit us'],
            ] as $block) {
                $shop->homeSections()->create([...$block, 'created_by' => $by?->id, 'updated_by' => $by?->id]);
            }
        });
    }

    /**
     * Make or change one block. `$data` is validated by ShopHomeSectionController::rules(); what depends on the kind
     * (a Products row's source, a promo's title, the questions) is checked here.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(Shop $shop, ?ShopHomeSection $section, array $data, ?UploadedFile $image, bool $removeImage, User $by): ShopHomeSection
    {
        $kind = $section->kind ?? HomeSectionKind::from($data['kind']);
        $this->check($shop, $section, $kind, $data);

        return DB::transaction(function () use ($shop, $section, $kind, $data, $image, $removeImage, $by) {
            $section ??= new ShopHomeSection(['shop_id' => $shop->id, 'kind' => $kind, 'created_by' => $by->id]);
            $section->fill([
                'title' => array_key_exists('title', $data) ? (trim((string) $data['title']) ?: null) : $section->title,
                'body' => array_key_exists('body', $data) ? (trim((string) $data['body']) ?: null) : $section->body,
                'product_source' => $kind === HomeSectionKind::Products ? ($data['product_source'] ?? $section->product_source->value ?? HomeProductSource::Newest->value) : null,
                'shop_section_id' => in_array($kind, [HomeSectionKind::Products, HomeSectionKind::PromoBanner], true) ? ($data['shop_section_id'] ?? null) : null,
                'ends_at' => $kind === HomeSectionKind::PromoBanner ? ($data['ends_at'] ?? null) : null,
                'is_active' => (bool) ($data['is_active'] ?? $section->is_active ?? true),
                'updated_by' => $by->id,
            ]);
            if ($section->product_source !== HomeProductSource::Section && $kind === HomeSectionKind::Products) {
                $section->shop_section_id = null;
            }
            $section->save();

            if ($removeImage && $section->image_path !== null) {
                Storage::disk('public')->delete($section->image_path);
                $section->update(['image_path' => null]);
            }
            if ($image !== null) {
                // A wide picture across the page: kept at up to 1920 px on its long side.
                $stored = ProductImage::store((string) $image->get(), "shops/{$shop->id}/home", 'image', 1920);
                Storage::disk('public')->delete($stored['thumb_path']);
                $old = $section->image_path;
                $section->update(['image_path' => $stored['path']]);
                if ($old) {
                    Storage::disk('public')->delete($old);
                }
            }

            // Only a "Chosen" row keeps a list; any other source drops it, so no stale picks wait behind it.
            if ($kind === HomeSectionKind::Products) {
                $chosen = $section->product_source === HomeProductSource::Chosen ? array_values($data['product_ids'] ?? []) : [];
                $section->products()->sync(collect($chosen)->mapWithKeys(fn (string $id, int $i) => [$id => ['position' => $i]])->all());
            }
            if ($kind === HomeSectionKind::Questions) {
                $section->items()->delete();
                foreach (array_values($data['items'] ?? []) as $i => $item) {
                    $section->items()->create(['question' => trim($item['question']), 'answer' => trim($item['answer']), 'position' => $i]);
                }
            }

            return $section->refresh();
        });
    }

    /** @param  array<string, mixed>  $data */
    private function check(Shop $shop, ?ShopHomeSection $section, HomeSectionKind $kind, array $data): void
    {
        if ($section === null) {
            if ($shop->homeSections()->count() >= ShopHomeSection::MAX_PER_SHOP) {
                $this->fail('kind', 'A homepage holds '.ShopHomeSection::MAX_PER_SHOP.' blocks. Remove one to add another.');
            }
            if ($kind->onlyOne() && $shop->homeSections()->where('kind', $kind)->exists()) {
                $this->fail('kind', "The page already has a {$kind->value} block.");
            }
        }

        $source = $kind === HomeSectionKind::Products ? HomeProductSource::tryFrom((string) ($data['product_source'] ?? $section->product_source->value ?? 'Newest')) : null;
        if ($source === HomeProductSource::Section && empty($data['shop_section_id'])) {
            $this->fail('shop_section_id', 'Choose the section whose products it shows.');
        }
        if ($source === HomeProductSource::Chosen && empty($data['product_ids'])) {
            $this->fail('product_ids', 'Choose the products it shows.');
        }
        if ($kind === HomeSectionKind::PromoBanner && trim((string) ($data['title'] ?? $section->title ?? '')) === '') {
            $this->fail('title', 'Say what the promotion is, like "Back to school: 20% off basins".');
        }
        if ($kind === HomeSectionKind::OurStory && trim((string) ($data['body'] ?? $section->body ?? '')) === '') {
            $this->fail('body', 'Tell buyers your story in a few lines.');
        }
        if ($kind === HomeSectionKind::Questions && empty($data['items']) && ($section === null || $section->items()->doesntExist())) {
            $this->fail('items', 'Add at least one question with its answer.');
        }
    }

    /** A block goes with its picks and its questions. */
    public function delete(ShopHomeSection $section): void
    {
        DB::transaction(function () use ($section) {
            $section->products()->detach();
            $section->items()->delete();
            $section->delete();
        });
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
