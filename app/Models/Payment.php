<?php

namespace App\Models;

use App\Contracts\HasSnapshotSchema;
use App\Enums\Gateway;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One attempt to collect money through a gateway (D15, D41; docs/payments.md): an order's parts paid online, or what
 * a shop owes. Its outcome is applied only by App\Services\PaymentService, under a row lock.
 *
 * @property string $id
 * @property string $reference
 * @property PaymentPurpose $purpose
 * @property string|null $order_id
 * @property string|null $shop_id
 * @property Gateway $gateway
 * @property bool $is_sandbox
 * @property PaymentMethod $method
 * @property string|null $phone
 * @property int $amount
 * @property int $gateway_fee
 * @property PaymentStatus $status
 * @property string|null $provider_reference
 * @property string|null $provider_code
 * @property string|null $failure_reason
 * @property string $callback_token
 * @property string|null $redirect_url
 * @property array<string, mixed>|null $request_payload
 * @property array<string, mixed>|null $callback_payload
 * @property bool $is_duplicate
 * @property Carbon|null $paid_at
 * @property Carbon|null $refunded_at
 * @property string|null $refund_reference
 * @property string|null $refunded_by
 * @property Carbon $created_at
 * @property-read Order|null $order
 * @property-read Shop|null $shop
 */
class Payment extends Model implements HasSnapshotSchema
{
    use HasUlids;

    protected $fillable = [
        'purpose', 'order_id', 'shop_id', 'gateway', 'is_sandbox', 'method', 'phone', 'amount', 'gateway_fee', 'status',
        'provider_reference', 'provider_code', 'failure_reason', 'redirect_url', 'request_payload', 'callback_payload',
    ];

    /** The OlyCash callback carries this token in its URL: its body is not signed. */
    protected $hidden = ['callback_token'];

    protected static function booted(): void
    {
        static::creating(function (Payment $payment) {
            $payment->reference ??= (string) Str::uuid();
            $payment->callback_token ??= Str::random(48);
        });
    }

    protected function casts(): array
    {
        return [
            'purpose' => PaymentPurpose::class,
            'gateway' => Gateway::class,
            'is_sandbox' => 'boolean',
            'method' => PaymentMethod::class,
            'amount' => 'integer',
            'gateway_fee' => 'integer',
            'status' => PaymentStatus::class,
            'request_payload' => 'array',
            'callback_payload' => 'array',
            'is_duplicate' => 'boolean',
            'paid_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function snapshotSchema(): array
    {
        return [
            'reference' => ['label' => 'Reference', 'type' => 'string'],
            'purpose' => ['label' => 'For', 'type' => 'string'],
            'gateway' => ['label' => 'Gateway', 'type' => 'string'],
            'method' => ['label' => 'Method', 'type' => 'string'],
            'phone' => ['label' => 'Phone', 'type' => 'string'],
            'amount' => ['label' => 'Amount (UGX)', 'type' => 'number'],
            'gateway_fee' => ['label' => 'Gateway fee (UGX)', 'type' => 'number'],
            'status' => ['label' => 'Status', 'type' => 'string'],
            'provider_reference' => ['label' => 'Gateway reference', 'type' => 'string'],
            'failure_reason' => ['label' => 'Why it failed', 'type' => 'string'],
            'is_duplicate' => ['label' => 'Paid twice', 'type' => 'boolean'],
            'refund_reference' => ['label' => 'Refund reference', 'type' => 'string'],
        ];
    }

    public function isPending(): bool
    {
        return $this->status === PaymentStatus::Pending;
    }

    /** Money that landed with nothing left to pay for, and has not been given back yet. */
    public function refundDue(): bool
    {
        return $this->is_duplicate && $this->refunded_at === null;
    }

    /**
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        // A phone typed the local way (0772...) matches the stored 256772...
        $digits = ltrim((string) preg_replace('/\D/', '', $term), '0');

        // Typed text is text, never a pattern: "%" finds a "%", not everything (App\Support\Like).
        return $query->where(function (Builder $q) use ($term, $digits) {
            Like::contains($q, 'payments.reference', $term);
            Like::contains($q, 'payments.provider_reference', $term, 'or');
            if ($digits !== '') {
                Like::contains($q, 'payments.phone', $digits, 'or');
            }
            $q->orWhereHas('order', fn (Builder $o) => Like::contains($o, 'orders.number', mb_strtoupper($term)))
                ->orWhereHas('shop', fn (Builder $s) => Like::contains($s, 'shops.name', $term));
        });
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<User, $this> */
    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }
}
