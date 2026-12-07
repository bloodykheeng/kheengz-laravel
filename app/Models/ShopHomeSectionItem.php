<?php

namespace App\Models;

use App\Models\Concerns\RefreshesStorefront;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One question and its answer in a homepage Questions block.
 *
 * @property string $id
 * @property string $shop_home_section_id
 * @property string $question
 * @property string $answer
 * @property int $position
 */
class ShopHomeSectionItem extends Model
{
    use HasUlids, RefreshesStorefront;

    protected $fillable = ['shop_home_section_id', 'question', 'answer', 'position'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /** @return BelongsTo<ShopHomeSection, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(ShopHomeSection::class, 'shop_home_section_id');
    }

    /** The shop whose storefront pages show it (RefreshesStorefront). */
    public function storefrontShopId(): ?string
    {
        return ShopHomeSection::query()->whereKey($this->shop_home_section_id)->value('shop_id');
    }
}
