<?php

namespace App\Jobs;

use App\Models\Shop;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

/**
 * Tells the web app's storefront cache that what buyers see has changed, so the next visit is rebuilt instead of
 * waiting for the timed refresh (docs/storefront.md, "Fresh after a change"). The web app marks the tagged pages
 * stale (`revalidateTag(tag, 'max')`): the next visitor still gets the old page once while the new one is built.
 *
 * Queued after the change is committed, so the web app never reads the old data back; unique while it waits, so a
 * product saved with twenty variants, photos and prices sends one call. `$shopId` null means every storefront page
 * (a category, a unit, a vendor's status).
 */
class RefreshStorefront implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    /**
     * @param  list<string>  $slugs  addresses to refresh besides the shop's current one: the old one after a rename,
     *                               the last one of a shop being deleted
     */
    public function __construct(
        public readonly ?string $shopId,
        public readonly array $slugs = [],
    ) {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return ($this->shopId ?? 'all').'|'.implode(',', $this->slugs);
    }

    /** @return list<string> */
    public function tags(): array
    {
        if ($this->shopId === null && $this->slugs === []) {
            return ['storefront'];
        }
        $slugs = $this->slugs;
        if ($this->shopId !== null && ($current = Shop::query()->whereKey($this->shopId)->value('slug')) !== null) {
            $slugs[] = $current;
        }

        return ['market', ...array_map(fn (string $slug) => "shop:{$slug}", array_values(array_unique($slugs)))];
    }

    public function handle(): void
    {
        $url = config('services.storefront.revalidate_url');
        if (! $url) {
            return; // No web app to tell (tests, a machine without one): pages follow their timed refresh.
        }

        Http::timeout(10)
            ->withToken((string) config('services.storefront.revalidate_secret'))
            ->acceptJson()
            ->post($url, ['tags' => $this->tags()])
            ->throw();
    }
}
