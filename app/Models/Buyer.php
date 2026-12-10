<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Someone who buys: a phone number, confirmed once with a code (D40). No password. Name and email are the last
 * ones given; each order keeps its own copy.
 *
 * @property string $id
 * @property string $phone
 * @property string|null $name
 * @property string|null $email
 * @property Carbon|null $phone_confirmed_at
 */
class Buyer extends Model
{
    use HasUlids;

    protected $fillable = ['phone', 'name', 'email', 'phone_confirmed_at', 'last_seen_at'];

    protected function casts(): array
    {
        return ['phone_confirmed_at' => 'datetime', 'last_seen_at' => 'datetime'];
    }

    /** @return HasMany<BuyerAddress, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(BuyerAddress::class);
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
