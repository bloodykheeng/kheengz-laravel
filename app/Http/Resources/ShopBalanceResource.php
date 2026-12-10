<?php

namespace App\Http\Resources;

use App\Models\Shop;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A shop's place on Kheengz's books (docs/payments.md): its balance, selected as `balance` by MoneyController::shops,
 * and whether it is owing, warned or hidden for debt.
 *
 * @mixin Shop
 */
class ShopBalanceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'balance' => (int) $this->getAttribute('balance'),
            'owing_since' => $this->owing_since,
            'hidden_at' => $this->debt_hidden_at,
            'warned_at' => $this->debt_warned_at,
        ];
    }
}
