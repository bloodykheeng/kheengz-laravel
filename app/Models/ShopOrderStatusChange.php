<?php

namespace App\Models;

use App\Enums\OrderActor;
use App\Enums\ShopOrderStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One step of a shop order: from, to, who and why. Written only by OrderFulfilment and checkout. A step sent from the
 * phone app keeps the phone's id (a repeat is the same step) and when it happened (`moved_at`); `created_at` is when
 * it reached Kheengz (docs/phone-app.md).
 *
 * @property string $id
 * @property string $shop_order_id
 * @property ShopOrderStatus|null $from_status
 * @property ShopOrderStatus $to_status
 * @property OrderActor $actor
 * @property string|null $user_id
 * @property string|null $reason
 * @property Carbon $moved_at
 * @property string|null $device
 * @property Carbon $created_at
 */
class ShopOrderStatusChange extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $fillable = ['shop_order_id', 'from_status', 'to_status', 'actor', 'user_id', 'reason', 'moved_at', 'device'];

    protected function casts(): array
    {
        return ['from_status' => ShopOrderStatus::class, 'to_status' => ShopOrderStatus::class, 'actor' => OrderActor::class, 'moved_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
