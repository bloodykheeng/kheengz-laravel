<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\Vendor;
use App\Services\ProductCatalogue;
use App\Services\ShopHomepage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Removes the throwaway accounts the browser suite creates (`e2e-…@example.com`), and the vendors
 * that only they run (with their shops and everything in them, payout destinations, papers and
 * memberships, homepage blocks, logos and banners), so Users and Vendors are not cluttered by test runs. Playwright's global teardown
 * runs it after every suite (kheengz-nextjs/e2e/global-teardown.ts).
 * Never in production: there it refuses and deletes nothing.
 */
#[Signature('e2e:cleanup')]
#[Description('Delete the throwaway accounts and vendors the browser suite creates (local and testing only)')]
class CleanupE2eAccounts extends Command
{
    public const PATTERN = 'e2e-%@example.com';

    public function handle(ProductCatalogue $catalogue, ShopHomepage $homepage): int
    {
        if (app()->isProduction()) {
            $this->error('Refused: e2e:cleanup never runs in production.');

            return self::FAILURE;
        }

        $users = User::query()->where('email', 'like', self::PATTERN)->get();
        $ids = $users->pluck('id');

        // Vendors whose every member is a throwaway account: nobody real works there.
        $vendors = Vendor::query()
            ->whereHas('members', fn ($m) => $m->whereIn('users.id', $ids))
            ->whereDoesntHave('members', fn ($m) => $m->whereNotIn('users.id', $ids))
            ->with(['shops', 'documents'])
            ->get();

        DB::transaction(function () use ($users, $vendors, $catalogue, $homepage) {
            foreach ($vendors as $vendor) {
                foreach ($vendor->shops as $shop) {
                    $shop->homeSections()->get()->each(fn ($block) => $homepage->delete($block)); // with their pictures
                    $shop->products()->get()->each(fn ($product) => $catalogue->delete($product));
                    $shop->sections()->get()->each->delete(); // each, so the photos go too
                    $shop->categoryRequests()->delete();
                    $shop->staff()->detach();
                    $shop->locations()->delete();
                    $shop->reviews()->delete();
                    Storage::disk('public')->delete(array_filter([$shop->logo_path, $shop->banner_path]));
                    $shop->delete();
                }
                $vendor->payoutDestinations()->delete();
                $vendor->documents->each->delete(); // each, so the files go too
                $vendor->members()->detach();
                $vendor->delete();
            }

            foreach ($users as $user) {
                $user->staffShops()->detach();
                $user->vendors()->detach();
                $user->delete();
            }
        });

        $this->info("Deleted {$vendors->count()} throwaway vendor(s) and {$users->count()} account(s).");

        return self::SUCCESS;
    }
}
