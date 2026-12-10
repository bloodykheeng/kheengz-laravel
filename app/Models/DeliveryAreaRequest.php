<?php

namespace App\Models;

use App\Contracts\HasSnapshotSchema;
use App\Enums\DeliveryAreaRequestStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A shop's request for a place the list lacks (D42), inside a place that is on it. docs/orders.md.
 *
 * @property string $id
 * @property string $shop_id
 * @property string $name
 * @property string $parent_id
 * @property string|null $note
 * @property DeliveryAreaRequestStatus $status
 * @property string|null $delivery_area_id
 * @property string|null $answer
 * @property string|null $created_by
 * @property-read Shop $shop
 * @property-read DeliveryArea $parent
 * @property-read DeliveryArea|null $area
 */
class DeliveryAreaRequest extends Model implements HasSnapshotSchema
{
    use HasUlids;

    protected $fillable = [
        'shop_id',
        'name',
        'parent_id',
        'note',
        'status',
        'delivery_area_id',
        'answer',
        'decided_at',
        'decided_by',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => DeliveryAreaRequestStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function snapshotSchema(): array
    {
        return [
            'name' => ['label' => 'Asked for', 'type' => 'string'],
            'parent_id' => ['label' => 'Inside', 'type' => 'relation', 'resolve' => fn ($id) => DeliveryArea::query()->find($id)?->label()],
            'note' => ['label' => 'Note', 'type' => 'text'],
            'status' => ['label' => 'Status', 'type' => 'string'],
            'delivery_area_id' => ['label' => 'Place', 'type' => 'relation', 'resolve' => fn ($id) => DeliveryArea::query()->find($id)?->label()],
            'answer' => ['label' => 'Answer', 'type' => 'text'],
            'shop_id' => ['hidden' => true],
            'decided_at' => ['hidden' => true],
            'decided_by' => ['hidden' => true],
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<DeliveryArea, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(DeliveryArea::class, 'parent_id');
    }

    /** @return BelongsTo<DeliveryArea, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(DeliveryArea::class, 'delivery_area_id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
