<?php

namespace App\Policies;

use App\Enums\ShopOrderStatus;
use App\Models\ShopOrder;
use App\Models\User;

/**
 * A shop order is the shop's to move on; Kheengz sees every one (`view orders`) and may cancel one (`manage
 * orders`) when a shop cannot be reached. docs/orders.md.
 */
class ShopOrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('view orders') || $user->can('run shops');
    }

    public function view(User $user, ShopOrder $shopOrder): bool
    {
        // A part awaiting payment is not the shop's yet (D41): only Kheengz sees it.
        return $user->can('view orders') || ($shopOrder->status !== ShopOrderStatus::AwaitingPayment && $shopOrder->shop->isRunBy($user));
    }

    public function fulfil(User $user, ShopOrder $shopOrder): bool
    {
        return $user->can('run shops') && $shopOrder->shop->isRunBy($user);
    }

    public function cancelAsKheengz(User $user, ShopOrder $shopOrder): bool
    {
        return $user->can('manage orders');
    }
}
