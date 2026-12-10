<?php

namespace App\Policies;

use App\Models\Shop;
use App\Models\User;

/**
 * Whose shop is it? Reviewers reach every shop; a vendor's Owner every shop of that vendor; Staff
 * only the shops they were given (Shop::scopeRunBy). Sending for review and closing are the Owner's.
 */
class ShopPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('view vendors') || $user->can('run shops');
    }

    public function view(User $user, Shop $shop): bool
    {
        return $user->can('view vendors') || $shop->isRunBy($user);
    }

    /**
     * Change its details and locations. Not while the Admin is reviewing it (the version reviewed is
     * the version approved), and not once suspended or closed.
     */
    public function update(User $user, Shop $shop): bool
    {
        return $user->can('run shops') && $shop->status->isEditableByVendor() && $shop->isRunBy($user);
    }

    /**
     * Add and change its products and sections (docs/catalogue.md): anyone who runs it, in any status
     * but Rejected or Closed (ShopStatus::allowsCatalogueEdits), including while it is reviewed.
     */
    public function manageCatalogue(User $user, Shop $shop): bool
    {
        return $user->can('run shops') && $shop->status->allowsCatalogueEdits() && $shop->isRunBy($user);
    }

    /**
     * Its orders and delivery (docs/orders.md): anyone who runs it, in any status, so a shop suspended or closed
     * with orders still open can finish them.
     */
    public function fulfil(User $user, Shop $shop): bool
    {
        return $user->can('run shops') && $shop->isRunBy($user);
    }

    /** Send for review, close: the vendor's Owner. */
    public function own(User $user, Shop $shop): bool
    {
        return $user->can('run shops') && $shop->vendor->isOwnedBy($user);
    }

    /** The shop's money (D41): its Owners, and Kheengz with `view payments`. A vendor's Staff never see payouts (D26). */
    public function viewMoney(User $user, Shop $shop): bool
    {
        return $user->can('view payments') || $this->own($user, $shop);
    }

    public function review(User $user, Shop $shop): bool
    {
        return $user->can('manage vendors');
    }
}
