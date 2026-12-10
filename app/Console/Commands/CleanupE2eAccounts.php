<?php

namespace App\Console\Commands;

use App\Models\Buyer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Shop;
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
 * memberships, homepage blocks, logos and banners, delivery terms, riders, and the orders placed with
 * those shops, with any buyer left with no other order), so Users and Vendors are not cluttered by test runs. Playwright's global teardown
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
                    $this->deleteOrders($shop);
                    $shop->deliveryAreas()->delete();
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
                $vendor->riders()->delete();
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

    /**
     * The shop's orders, before its products can go: each part with its items and steps, then every order left
     * with no part, then every buyer left with no order (with their saved addresses).
     */
    private function deleteOrders(Shop $shop): void
    {
        $parts = $shop->shopOrders()->get();
        $orderIds = $parts->pluck('order_id')->unique();

        // Its money first: the ledger points at payouts, payments and shop orders.
        $shop->ledgerEntries()->delete();
        $shop->payouts()->delete();
        Payment::query()->where('shop_id', $shop->id)->delete();

        foreach ($parts as $part) {
            $part->items()->delete();
            $part->changes()->delete();
            $part->delete();
        }

        $orders = Order::query()->whereIn('id', $orderIds)->whereDoesntHave('shopOrders')->get();
        $buyerIds = $orders->pluck('buyer_id')->unique();
        Payment::query()->whereIn('order_id', $orders->pluck('id'))->delete();
        $orders->each->delete();

        Buyer::query()->whereIn('id', $buyerIds)->whereDoesntHave('orders')->get()->each(function (Buyer $buyer) {
            $buyer->addresses()->delete();
            $buyer->delete();
        });
    }
}
