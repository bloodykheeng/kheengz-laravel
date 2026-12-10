<?php

namespace App\Models;

use App\Casts\Moment;
use App\Contracts\HasSnapshotSchema;
use App\Enums\CornerStyle;
use App\Enums\FontPair;
use App\Enums\ShopStatus;
use App\Enums\ShopType;
use App\Enums\VendorMemberRole;
use App\Enums\VendorStatus;
use App\Models\Concerns\RefreshesStorefront;
use Database\Factories\ShopFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * A shop of a vendor, approved on its own before it sells (D31). docs/vendors-and-shops.md.
 *
 * @property string $id
 * @property string $vendor_id
 * @property string $name
 * @property string $slug
 * @property ShopType $shop_type
 * @property ShopStatus $status
 * @property string|null $status_reason
 * @property int|null $commission_bps
 * @property int|null $debt_limit_amount
 * @property int|null $debt_limit_days
 * @property bool $allows_pickup
 * @property bool $accepts_mobile_money
 * @property bool $accepts_card
 * @property Carbon|null $owing_since
 * @property Carbon|null $debt_hidden_at
 * @property Carbon|null $debt_warned_at
 * @property string|null $logo_path
 * @property string|null $banner_path
 * @property string|null $brand_primary
 * @property string|null $brand_accent
 * @property FontPair|null $font_pair
 * @property CornerStyle|null $corner_style
 * @property string|null $tagline
 * @property-read Vendor $vendor
 */
class Shop extends Model implements HasSnapshotSchema
{
    /** @use HasFactory<ShopFactory> */
    use HasFactory, HasUlids, RefreshesStorefront;

    /**
     * Address names no shop may take: they are the platform's own hosts and pages, or they would
     * pass for the platform (a phishing shop at `admin.kheengz.com`).
     */
    public const RESERVED_SLUGS = [
        'www', 'api', 'app', 'admin', 'dashboard', 'mail', 'email', 'smtp', 'ftp', 'cdn', 'static', 'assets',
        'media', 'files', 'storage', 'help', 'support', 'status', 'blog', 'shop', 'shops', 'store', 'stores',
        'login', 'signin', 'register', 'signup', 'account', 'accounts', 'billing', 'pay', 'payment', 'payments',
        'checkout', 'cart', 'orders', 'kheengz', 'marketplace', 'sell', 'seller', 'sellers', 'vendor', 'vendors',
        'reverb', 'ws', 'test', 'staging', 'dev', 'demo',
    ];

    protected $fillable = [
        'vendor_id',
        'name',
        'slug',
        'shop_type',
        'description',
        'phone',
        'email',
        'in_business_since',
        'status',
        'status_reason',
        'approved_at',
        'approved_by',
        'payout_destination_id',
        'allows_pickup',
        'accepts_mobile_money',
        'accepts_card',
        'commission_bps',
        'debt_limit_amount',
        'debt_limit_days',
        'logo_path',
        'banner_path',
        'brand_primary',
        'brand_accent',
        'font_pair',
        'corner_style',
        'tagline',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'shop_type' => ShopType::class,
            'status' => ShopStatus::class,
            'approved_at' => 'datetime',
            'in_business_since' => Moment::class,
            'allows_pickup' => 'boolean',
            'accepts_mobile_money' => 'boolean',
            'accepts_card' => 'boolean',
            'owing_since' => 'datetime',
            'debt_hidden_at' => 'datetime',
            'debt_warned_at' => 'datetime',
            'commission_bps' => 'integer',
            'debt_limit_amount' => 'integer',
            'debt_limit_days' => 'integer',
            'font_pair' => FontPair::class,
            'corner_style' => CornerStyle::class,
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function snapshotSchema(): array
    {
        return [
            'name' => ['label' => 'Name', 'type' => 'string'],
            'slug' => ['label' => 'Address name', 'type' => 'string'],
            'shop_type' => ['label' => 'Shop type', 'type' => 'string'],
            'description' => ['label' => 'Description', 'type' => 'string'],
            'phone' => ['label' => 'Phone', 'type' => 'string'],
            'email' => ['label' => 'Email', 'type' => 'string'],
            'in_business_since' => ['label' => 'In business since', 'type' => 'datetime'],
            'status' => ['label' => 'Status', 'type' => 'string'],
            'status_reason' => ['label' => 'Reason', 'type' => 'string'],
            'allows_pickup' => ['label' => 'Buyers may collect', 'type' => 'boolean'],
            'accepts_mobile_money' => ['label' => 'Takes Mobile Money', 'type' => 'boolean'],
            'accepts_card' => ['label' => 'Takes cards', 'type' => 'boolean'],
            'debt_hidden_at' => ['label' => 'Hidden for what it owes', 'type' => 'datetime'],
            'commission_bps' => ['label' => 'Commission (basis points)', 'type' => 'number'],
            'debt_limit_amount' => ['label' => 'Debt limit (UGX)', 'type' => 'number'],
            'debt_limit_days' => ['label' => 'Debt limit (days)', 'type' => 'number'],
            'logo_path' => ['label' => 'Logo', 'type' => 'file'],
            'banner_path' => ['label' => 'Banner', 'type' => 'file'],
            'brand_primary' => ['label' => 'Main colour', 'type' => 'string'],
            'brand_accent' => ['label' => 'Accent colour', 'type' => 'string'],
            'font_pair' => ['label' => 'Fonts', 'type' => 'string'],
            'corner_style' => ['label' => 'Corners', 'type' => 'string'],
            'tagline' => ['label' => 'Tagline', 'type' => 'string'],
        ];
    }

    /**
     * Its look as buyers see it: what the vendor chose, and the shop type's defaults for the rest (D19, D38).
     *
     * @return array{primary: string, accent: string, font_pair: string, corner_style: string, logo_url: string|null, banner_url: string|null, tagline: string|null, custom: bool}
     */
    public function look(): array
    {
        $palette = $this->shop_type->defaultPalette();

        return [
            'primary' => $this->brand_primary ?? $palette['primary'],
            'accent' => $this->brand_accent ?? $palette['accent'],
            'font_pair' => ($this->font_pair ?? FontPair::Modern)->value,
            'corner_style' => ($this->corner_style ?? CornerStyle::Rounded)->value,
            'logo_url' => $this->logo_path === null ? null : Storage::disk(ProductPhoto::DISK)->url($this->logo_path),
            'banner_url' => $this->banner_path === null ? null : Storage::disk(ProductPhoto::DISK)->url($this->banner_path),
            'tagline' => $this->tagline,
            'custom' => $this->brand_primary !== null || $this->brand_accent !== null || $this->font_pair !== null || $this->corner_style !== null,
        ];
    }

    /** Where buyers find it: `homenest.kheengz.com` (config app.shops_domain, D26). */
    public function address(): string
    {
        return $this->slug.'.'.config('app.shops_domain');
    }

    /**
     * Shops selling now (the query twin of isSelling): Active, of an Approved vendor, not hidden for debt (D28).
     *
     * @param  Builder<Shop>  $query
     * @return Builder<Shop>
     */
    public function scopeSelling(Builder $query): Builder
    {
        return $query->where('status', ShopStatus::Active)->whereNull('debt_hidden_at')
            ->whereHas('vendor', fn (Builder $v) => $v->where('status', VendorStatus::Approved));
    }

    /** Selling now: an Active shop of an Approved vendor, not hidden for what it owes. */
    public function isSelling(): bool
    {
        return $this->status === ShopStatus::Active && $this->debt_hidden_at === null && $this->vendor->status === VendorStatus::Approved;
    }

    /**
     * Shops this account may run: every shop of a vendor they own, and the shops they were given as
     * Staff. Platform people (Admin, Staff) reach shops through `manage vendors`, not this.
     *
     * @param  Builder<Shop>  $query
     * @return Builder<Shop>
     */
    public function scopeRunBy(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereIn('vendor_id', fn ($owned) => $owned->select('vendor_id')->from('vendor_users')
                ->where('user_id', $user->id)->where('role', VendorMemberRole::Owner->value))
            ->orWhereIn('id', fn ($given) => $given->select('shop_id')->from('shop_user')->where('user_id', $user->id)));
    }

    public function isRunBy(User $user): bool
    {
        return self::query()->runBy($user)->whereKey($this->id)->exists();
    }

    /** @return BelongsTo<Vendor, $this> */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /**
     * Staff given this shop (Owners run every shop of their vendor and are not listed).
     *
     * @return BelongsToMany<User, $this>
     */
    public function staff(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    /** @return BelongsTo<PayoutDestination, $this> */
    public function payoutDestination(): BelongsTo
    {
        return $this->belongsTo(PayoutDestination::class);
    }

    /** @return HasMany<Location, $this> */
    public function locations(): HasMany
    {
        return $this->hasMany(Location::class);
    }

    /** @return HasMany<ShopDeliveryArea, $this> */
    public function deliveryAreas(): HasMany
    {
        return $this->hasMany(ShopDeliveryArea::class);
    }

    /** @return HasMany<ShopOrder, $this> */
    public function shopOrders(): HasMany
    {
        return $this->hasMany(ShopOrder::class);
    }

    /**
     * Who runs it and hears about it: the vendor's Owners and the Staff given this shop.
     *
     * @return Collection<int, User>
     */
    public function people(): Collection
    {
        return $this->vendor->members()->wherePivot('role', VendorMemberRole::Owner->value)->get()
            ->merge($this->staff()->get())->unique('id')->values();
    }

    /** @return HasMany<ShopLedgerEntry, $this> */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(ShopLedgerEntry::class);
    }

    /** @return HasMany<Payout, $this> */
    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class);
    }

    /** @return HasMany<ShopReview, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(ShopReview::class);
    }

    /** @return HasMany<ShopSection, $this> */
    public function sections(): HasMany
    {
        return $this->hasMany(ShopSection::class)->orderBy('sort_order')->orderBy('name');
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** @return HasMany<ShopHomeSection, $this> */
    public function homeSections(): HasMany
    {
        return $this->hasMany(ShopHomeSection::class)->orderBy('sort_order');
    }

    /** @return HasMany<CategoryRequest, $this> */
    public function categoryRequests(): HasMany
    {
        return $this->hasMany(CategoryRequest::class);
    }

    /** @return HasMany<DeliveryAreaRequest, $this> */
    public function deliveryAreaRequests(): HasMany
    {
        return $this->hasMany(DeliveryAreaRequest::class);
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** The shop whose storefront pages show it (RefreshesStorefront). */
    public function storefrontShopId(): ?string
    {
        return $this->id;
    }

    /**
     * The old address after a rename, and the last one of a shop being deleted (its row is gone when the refresh runs).
     *
     * @return list<string>
     */
    public function storefrontSlugs(): array
    {
        return array_values(array_filter([
            $this->exists ? null : $this->slug,
            $this->wasChanged('slug') ? (string) $this->getOriginal('slug') : null,
        ]));
    }
}
