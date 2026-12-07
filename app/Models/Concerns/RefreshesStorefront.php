<?php

namespace App\Models\Concerns;

use App\Jobs\RefreshStorefront;
use Illuminate\Database\Eloquent\Model;

/**
 * A row buyers see on the storefront: saving or deleting it refreshes the web app's cached pages of its shop
 * ([storefrontShopId]), or every storefront page when it belongs to none (docs/storefront.md, "Fresh after a
 * change"). The refresh is queued after the change is committed and sent once per shop however many rows changed.
 */
trait RefreshesStorefront
{
    public static function bootRefreshesStorefront(): void
    {
        $refresh = function (Model $model): void {
            /** @var self $model */
            RefreshStorefront::dispatch($model->storefrontShopId(), $model->storefrontSlugs());
        };
        static::saved($refresh);
        static::deleted($refresh);
    }

    /** The shop whose pages show this row; null for a row every shop's pages show (a category, a unit). */
    abstract public function storefrontShopId(): ?string;

    /**
     * Addresses to refresh besides the shop's current one (a shop's old or last slug).
     *
     * @return list<string>
     */
    public function storefrontSlugs(): array
    {
        return [];
    }
}
