<?php

namespace App\Models;

use App\Contracts\HasSnapshotSchema;
use App\Enums\Gateway;
use App\Enums\MobileNetwork;
use App\Enums\PayoutMethod;
use App\Enums\PayoutStatus;
use App\Support\Like;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Money sent to a shop's payout destination (D12, D22, D41; docs/payments.md). The destination is copied as it was.
 * Queued and claimed only by App\Services\Payouts.
 *
 * @property string $id
 * @property string $reference
 * @property string $shop_id
 * @property string|null $payout_destination_id
 * @property Gateway $gateway
 * @property bool $is_sandbox
 * @property PayoutMethod $method
 * @property MobileNetwork|null $network
 * @property string|null $bank_name
 * @property string|null $bank_code
 * @property string $account_number
 * @property string $account_name
 * @property int $amount
 * @property int $fee
 * @property PayoutStatus $status
 * @property int $attempts
 * @property string|null $provider_reference
 * @property string|null $failure_reason
 * @property array<string, mixed>|null $callback_payload
 * @property Carbon|null $sent_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $failed_at
 * @property string|null $retried_by
 * @property Carbon $created_at
 * @property-read Shop $shop
 */
class Payout extends Model implements HasSnapshotSchema
{
    use HasUlids;

    protected $fillable = [
        'shop_id', 'payout_destination_id', 'gateway', 'is_sandbox', 'method', 'network', 'bank_name', 'bank_code',
        'account_number', 'account_name', 'amount', 'fee', 'status', 'attempts', 'provider_reference', 'failure_reason',
        'callback_payload', 'sent_at', 'paid_at', 'failed_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (Payout $payout) {
            $payout->reference ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'gateway' => Gateway::class,
            'is_sandbox' => 'boolean',
            'method' => PayoutMethod::class,
            'network' => MobileNetwork::class,
            'amount' => 'integer',
            'fee' => 'integer',
            'status' => PayoutStatus::class,
            'attempts' => 'integer',
            'callback_payload' => 'array',
            'sent_at' => 'datetime',
            'paid_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function snapshotSchema(): array
    {
        return [
            'reference' => ['label' => 'Reference', 'type' => 'string'],
            'gateway' => ['label' => 'Gateway', 'type' => 'string'],
            'method' => ['label' => 'Method', 'type' => 'string'],
            'account_number' => ['label' => 'Account', 'type' => 'string'],
            'account_name' => ['label' => 'Account name', 'type' => 'string'],
            'amount' => ['label' => 'Amount (UGX)', 'type' => 'number'],
            'fee' => ['label' => 'Fee (UGX)', 'type' => 'number'],
            'status' => ['label' => 'Status', 'type' => 'string'],
            'attempts' => ['label' => 'Tries', 'type' => 'number'],
            'failure_reason' => ['label' => 'Why it failed', 'type' => 'string'],
        ];
    }

    /** "MTN Mobile Money · 0772 123 456" or "Equity Bank · 60001256421". */
    public function destinationLabel(): string
    {
        return $this->method === PayoutMethod::MobileMoney
            ? ($this->network === null ? '' : $this->network->value.' ').'Mobile Money · '.Phone::local($this->account_number)
            : $this->bank_name.' · '.$this->account_number;
    }

    /**
     * A payout by its reference, the account it went to, or the shop; typed text, never a pattern (App\Support\Like).
     *
     * @param  Builder<Payout>  $query
     * @return Builder<Payout>
     */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        return $query->where(function (Builder $q) use ($term) {
            Like::contains($q, 'payouts.reference', $term);
            Like::contains($q, 'payouts.account_number', $term, 'or');
            $q->orWhereHas('shop', fn (Builder $s) => Like::contains($s, 'shops.name', $term));
        });
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<PayoutDestination, $this> */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(PayoutDestination::class, 'payout_destination_id');
    }

    /** @return BelongsTo<User, $this> */
    public function retriedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'retried_by');
    }
}
