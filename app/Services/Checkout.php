<?php

namespace App\Services;

use App\Enums\Fulfilment;
use App\Enums\Gateway;
use App\Enums\OrderActor;
use App\Enums\PaymentMethod;
use App\Enums\ProductStatus;
use App\Enums\ShopOrderStatus;
use App\Exceptions\InsufficientStock;
use App\Jobs\LocateOrder;
use App\Models\Buyer;
use App\Models\DeliveryArea;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PlatformSettings;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopDeliveryArea;
use App\Models\StockLevel;
use App\Support\Quantity;
use App\Support\SerialCounter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Prices a cart and places it as an order (data model, section 5; D7, D33, D34, D40). docs/orders.md.
 *
 * The cart lives in the buyer's browser (D33), so everything is worked out here again from the variants: what is
 * on sale, prices with any price break, the location of each shop that can send every item, delivery to the
 * buyer's area or collection, and which payment methods that shop allows there. `quote` says all of it without
 * writing anything, with a problem on each line or shop that stops it; `place` does the same, then holds the stock
 * and writes the order in one transaction, so two buyers can never both get the last one.
 *
 * Each shop's part is paid its own way (D34): on delivery where the area allows it, or online by Mobile Money or
 * card where the shop takes them and Kheengz has them on. Parts paid online are paid together in one payment, one
 * way (D41): they are written as Awaiting payment, and PaymentService places them when the money lands.
 *
 * @phpstan-type CartLine array{variant_id: string, quantity: string}
 * @phpstan-type ShopChoice array{fulfilment?: string|null, payment_method?: string|null}
 */
class Checkout
{
    /** Per shop order, so a mistyped quantity cannot hold a whole store room. */
    public const MAX_LINES = 50;

    public function __construct(
        private readonly OrderNotices $notices,
    ) {}

    /**
     * @param  list<CartLine>  $lines
     * @param  array<string, ShopChoice>  $choices  by shop id
     * @return array<string, mixed>
     */
    public function quote(array $lines, ?string $areaId, array $choices = []): array
    {
        // The buyer's place, if it can be chosen (on, nothing above it off), and every place above it (D42).
        $lineage = $areaId === null ? collect() : (DeliveryArea::query()->find($areaId)?->lineage() ?? collect());
        $area = $lineage->isNotEmpty() && $lineage->every(fn (DeliveryArea $p) => $p->is_active) ? $lineage->last() : null;
        $variants = ProductVariant::query()
            ->whereKey(collect($lines)->pluck('variant_id')->all())
            ->with(['product.shop.vendor', 'product.photos' => fn ($q) => $q->limit(1), 'unit', 'priceBreaks', 'optionValues.option'])
            ->get()->keyBy('id');

        $groups = collect();
        $missing = [];
        foreach ($lines as $line) {
            $variant = $variants->get($line['variant_id']);
            if ($variant === null) {
                $missing[] = $line['variant_id'];

                continue;
            }
            $groups->put($variant->product->shop_id, [...($groups->get($variant->product->shop_id) ?? []), [$variant, $line['quantity']]]);
        }

        // Each shop's terms nearest the place, for all shops at once.
        $terms = $area === null ? collect() : ShopDeliveryArea::coveringFor($groups->keys()->all(), $lineage);
        $shops = $groups->map(fn (array $group, string $shopId) => $this->quoteShop($group[0][0]->product->shop, $group, $area, $terms->get($shopId), $choices[$shopId] ?? []))->values();

        $itemsTotal = (int) $shops->sum('items_total');
        $deliveryTotal = (int) $shops->sum('delivery_fee');
        $settings = PlatformSettings::current();

        return [
            'area' => $area === null ? null : ['id' => $area->id, 'name' => DeliveryArea::labelFrom($lineage->pluck('name')->all())],
            'shops' => $shops->all(),
            'missing' => $missing,
            'items_total' => $itemsTotal,
            'delivery_total' => $deliveryTotal,
            'total' => $itemsTotal + $deliveryTotal,
            // What is paid online now, and the ways to pay it.
            'pay_online' => [
                'total' => (int) $shops->filter(fn (array $s) => PaymentMethod::from($s['payment_method'])->isOnline())->sum('total'),
                'gateways' => $settings->onlineGateways(),
                'sandbox' => config('payments.driver') !== 'live',
            ],
            'can_place' => $shops->isNotEmpty() && $missing === [] && $shops->every(fn (array $s) => $s['problems'] === []),
        ];
    }

    /**
     * Hold the stock and write the order. Throws a ValidationException naming what stops it.
     *
     * The browser sends one `checkout_id` per checkout: a second tap, or a retry after a dropped connection,
     * returns the order the first one placed instead of placing it twice.
     *
     * @param  array{checkout_id: string, name: string, email?: string|null, delivery_area_id?: string|null, street?: string|null, directions?: string|null, latitude?: float|null, longitude?: float|null, note?: string|null, lines: list<CartLine>, shops?: array<string, ShopChoice>, gateway?: string|null}  $data
     * @param  array{ip?: string|null, device?: string|null, platform?: string|null, browser?: string|null, source?: string|null, referrer?: string|null}  $origin
     * @param  bool  $confirmed  whether the buyer proved the phone (D40): only then are their saved name, email and
     *                           places updated; an order placed without a code (D47) changes nothing but itself
     * @return array{order: Order, created: bool}
     */
    public function place(Buyer $buyer, array $data, array $origin = [], bool $confirmed = true): array
    {
        return Cache::lock('checkout:'.$data['checkout_id'], 30)->block(10, function () use ($buyer, $data, $origin, $confirmed) {
            $placed = Order::query()->where('checkout_id', $data['checkout_id'])->first();
            if ($placed !== null) {
                if ($placed->buyer_id !== $buyer->id) {
                    throw ValidationException::withMessages(['checkout_id' => ['Start the checkout again.']]);
                }

                return ['order' => $placed, 'created' => false];
            }

            return ['order' => $this->write($buyer, $data, $origin, $confirmed), 'created' => true];
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|null>  $origin
     */
    private function write(Buyer $buyer, array $data, array $origin, bool $confirmed = true): Order
    {
        $quote = $this->quote($data['lines'], $data['delivery_area_id'] ?? null, $data['shops'] ?? []);
        $this->assertPlaceable($quote, $data);

        try {
            $order = DB::transaction(function () use ($buyer, $data, $origin, $quote, $confirmed) {
                $order = Order::query()->create([
                    'number' => SerialCounter::take(Order::query(), 'number', Order::NUMBER_PREFIX.SerialCounter::monthStem(), 3),
                    'checkout_id' => $data['checkout_id'],
                    'buyer_id' => $buyer->id,
                    'buyer_name' => trim($data['name']),
                    'buyer_phone' => $buyer->phone,
                    'buyer_email' => filled($data['email'] ?? null) ? trim((string) $data['email']) : null,
                    'delivery_area_id' => $quote['area']['id'] ?? null,
                    'delivery_area_name' => $quote['area']['name'] ?? null,
                    'street' => $quote['area'] === null ? null : trim((string) ($data['street'] ?? '')),
                    'directions' => $quote['area'] === null ? null : ($data['directions'] ?? null),
                    'latitude' => $data['latitude'] ?? null,
                    'longitude' => $data['longitude'] ?? null,
                    'note' => $data['note'] ?? null,
                    'items_total' => $quote['items_total'],
                    'delivery_total' => $quote['delivery_total'],
                    'total' => $quote['total'],
                    ...array_intersect_key($origin, array_flip(['ip', 'device', 'platform', 'browser', 'source', 'referrer'])),
                ]);

                foreach ($quote['shops'] as $i => $part) {
                    $status = PaymentMethod::from($part['payment_method'])->isOnline() ? ShopOrderStatus::AwaitingPayment : ShopOrderStatus::Placed;
                    $shopOrder = $order->shopOrders()->create([
                        'sequence' => $i + 1,
                        'shop_id' => $part['shop']['id'],
                        'location_id' => $part['location']['id'],
                        'fulfilment' => $part['fulfilment'],
                        'payment_method' => $part['payment_method'],
                        'status' => $status,
                        'placed_at' => $status === ShopOrderStatus::Placed ? now() : null,
                        'delivery_fee' => $part['delivery_fee'],
                        'usual_time' => $part['fulfilment'] === Fulfilment::Delivery->value ? $part['delivery']['usual_time'] : null,
                        'items_total' => $part['items_total'],
                        'total' => $part['total'],
                    ]);
                    $location = Location::query()->findOrFail($part['location']['id']);
                    foreach ($part['items'] as $line) {
                        /** @var OrderItem $item */
                        $item = $shopOrder->items()->create([
                            'product_id' => $line['product_id'],
                            'product_variant_id' => $line['variant_id'],
                            'product_name' => $line['product_name'],
                            'variant_label' => $line['variant_label'] === '' ? null : $line['variant_label'],
                            'unit_name' => $line['unit']['name'],
                            'unit_plural' => $line['unit']['plural'],
                            'quantity' => $line['quantity'],
                            'unit_price' => $line['unit_price'],
                            'regular_unit_price' => $line['regular_unit_price'],
                            'line_total' => $line['line_total'],
                        ]);
                        app(StockLedger::class)->hold($item->variant, $location, $line['quantity'], 'shop_order', $shopOrder->id);
                    }
                    $shopOrder->changes()->create(['from_status' => null, 'to_status' => $status, 'actor' => OrderActor::Buyer, 'moved_at' => now()]);
                }

                if ($confirmed) {
                    $buyer->forceFill(['name' => trim($data['name']), 'email' => $order->buyer_email ?? $buyer->email, 'last_seen_at' => now()])->save();
                }
                if ($confirmed && $quote['area'] !== null) {
                    $address = $buyer->addresses()->firstOrNew(['delivery_area_id' => $quote['area']['id'], 'street' => $order->street]);
                    $address->fill(['directions' => $order->directions, 'latitude' => $order->latitude, 'longitude' => $order->longitude, 'last_used_at' => now()])->save();
                }

                return $order;
            });
        } catch (InsufficientStock $e) {
            // Someone else took the last ones between the quote and the hold.
            throw ValidationException::withMessages(['lines' => ['Some items just sold out. Your cart has been updated: check it and order again.']]);
        }

        $this->notices->placed($order->load('shopOrders.shop.vendor', 'shopOrders.items', 'shopOrders.order'));
        LocateOrder::dispatch($order->id);

        return $order;
    }

    /**
     * @param  list<array{0: ProductVariant, 1: string}>  $group
     * @param  ShopChoice  $choice
     * @return array<string, mixed>
     */
    private function quoteShop(Shop $shop, array $group, ?DeliveryArea $area, ?ShopDeliveryArea $nearest, array $choice): array
    {
        $problems = [];
        $selling = $shop->isSelling();
        if (! $selling) {
            $problems[] = "{$shop->name} is not taking orders just now.";
        }

        $locations = $shop->locations()->orderByDesc('is_default')->orderBy('name')->get();
        $location = $this->bestLocation($locations, $group);

        $items = [];
        $collectOnly = false;
        foreach ($group as [$variant, $quantity]) {
            $items[] = $this->quoteLine($variant, $quantity, $location, $selling);
            $collectOnly = $collectOnly || $variant->product->collect_only;
        }
        foreach ($items as $item) {
            if ($item['problem'] !== null) {
                $problems[] = "{$item['product_name']}: {$item['problem']}";
            }
        }
        $itemsTotal = (int) array_sum(array_column($items, 'line_total'));

        // Delivery to the buyer's place on the shop's nearest terms (D42), or collection from the location.
        $served = $nearest !== null && $nearest->delivers ? $nearest : null;
        $delivery = match (true) {
            $collectOnly => ['available' => false, 'fee' => null, 'usual_time' => null, 'reason' => 'Some items here are for collection only.'],
            $area === null => ['available' => false, 'fee' => null, 'usual_time' => null, 'reason' => 'Choose your area to see delivery.'],
            $served === null => ['available' => false, 'fee' => null, 'usual_time' => null, 'reason' => "{$shop->name} does not deliver to {$area->name} yet."],
            default => ['available' => true, 'fee' => $served->fee, 'usual_time' => $served->usual_time, 'reason' => null],
        };
        $collect = $shop->allows_pickup
            ? ['available' => true, 'reason' => null]
            : ['available' => false, 'reason' => "{$shop->name} only delivers."];

        $asked = Fulfilment::tryFrom((string) ($choice['fulfilment'] ?? ''));
        $fulfilment = match (true) {
            $asked === Fulfilment::Delivery && $delivery['available'], $asked === Fulfilment::Collect && $collect['available'] => $asked,
            $asked === null && $delivery['available'] => Fulfilment::Delivery,
            $asked === null && $collect['available'] => Fulfilment::Collect,
            default => null,
        };
        if ($fulfilment === null) {
            $problems[] = $asked === Fulfilment::Collect ? $collect['reason'] : ($delivery['reason'] ?? "{$shop->name} cannot get this to you.");
        }
        $deliveryFee = $fulfilment === Fulfilment::Delivery ? (int) $delivery['fee'] : 0;
        $total = $itemsTotal + $deliveryFee;

        // Pay on delivery: always at collection; on delivery where the area allows it, up to its limit (D34).
        $onDelivery = match (true) {
            $fulfilment === Fulfilment::Collect => ['available' => true, 'reason' => null],
            $fulfilment === Fulfilment::Delivery && $served !== null && $served->allowsPayOnDeliveryFor($total) => ['available' => true, 'reason' => null],
            $fulfilment === Fulfilment::Delivery && $served !== null && $served->allows_pay_on_delivery => ['available' => false, 'reason' => "{$shop->name} takes pay on delivery up to UGX ".number_format((int) $served->pay_on_delivery_up_to).' in '.$area?->name.'.'],
            $fulfilment === Fulfilment::Delivery => ['available' => false, 'reason' => "{$shop->name} asks for payment before delivery to ".$area?->name.'.'],
            default => ['available' => false, 'reason' => null],
        };
        $settings = PlatformSettings::current();
        if (! $settings->pay_on_delivery_enabled) {
            $onDelivery = ['available' => false, 'reason' => 'Kheengz is not taking pay on delivery just now.'];
        }
        $online = $total <= (int) config('payments.max_amount');
        $mobileMoney = match (true) {
            ! $shop->accepts_mobile_money => ['available' => false, 'reason' => "{$shop->name} does not take Mobile Money online."],
            ! $settings->marzpay_enabled && ! $settings->olycash_enabled => ['available' => false, 'reason' => 'Mobile Money payments are off just now.'],
            ! $online => ['available' => false, 'reason' => 'One online payment is at most UGX '.number_format((int) config('payments.max_amount')).'.'],
            default => ['available' => true, 'reason' => null],
        };
        $card = match (true) {
            ! $shop->accepts_card => ['available' => false, 'reason' => "{$shop->name} does not take cards."],
            ! $settings->card_enabled || ! $settings->marzpay_enabled => ['available' => false, 'reason' => 'Card payments are off just now.'],
            ! $online => ['available' => false, 'reason' => 'One online payment is at most UGX '.number_format((int) config('payments.max_amount')).'.'],
            default => ['available' => true, 'reason' => null],
        };
        $methods = [
            ['method' => PaymentMethod::OnDelivery->value, ...$onDelivery],
            ['method' => PaymentMethod::MobileMoney->value, ...$mobileMoney],
            ['method' => PaymentMethod::Card->value, ...$card],
        ];
        // Asked for nothing: pay on delivery where it can be, else the first way open online.
        $askedMethod = PaymentMethod::tryFrom((string) ($choice['payment_method'] ?? ''))
            ?? PaymentMethod::from(collect($methods)->firstWhere('available', true)['method'] ?? PaymentMethod::OnDelivery->value);
        $method = collect($methods)->firstWhere('method', $askedMethod->value);
        if ($fulfilment !== null && ($method === null || ! $method['available'])) {
            $problems[] = ($method['reason'] ?? null) ?: "{$shop->name} does not take {$askedMethod->value} here.";
        }

        return [
            'shop' => ['id' => $shop->id, 'name' => $shop->name, 'slug' => $shop->slug, 'phone' => $shop->phone, 'primary' => $shop->look()['primary']],
            'location' => $location === null ? null : ['id' => $location->id, 'name' => $location->name, 'address' => $location->address, 'area' => $location->area, 'opening_hours' => $location->opening_hours],
            'items' => $items,
            'delivery' => $delivery,
            'collect' => $collect,
            'fulfilment' => $fulfilment?->value,
            'payment_methods' => $methods,
            'payment_method' => $askedMethod->value,
            'items_total' => $itemsTotal,
            'delivery_fee' => $deliveryFee,
            'total' => $total,
            'problems' => array_values(array_unique(array_filter($problems))),
        ];
    }

    /**
     * One line, priced, with what stops it if anything.
     *
     * @return array<string, mixed>
     */
    private function quoteLine(ProductVariant $variant, string $quantity, ?Location $location, bool $selling): array
    {
        $product = $variant->product;
        $milli = Quantity::toMilli($quantity);
        $quantity = Quantity::fromMilli($milli);
        $onSale = $selling && $product->status === ProductStatus::Active && ! $product->isBlocked() && $variant->is_active;

        $problem = match (true) {
            ! $onSale => 'no longer on sale.',
            $milli <= 0 => 'choose how many.',
            ! $variant->unit->allows_decimals && ! Quantity::isWhole($quantity) => "whole {$variant->unit->plural} only.",
            $variant->track_stock && $location === null => 'sold out.',
            default => null,
        };
        $available = $variant->track_stock && $location !== null ? $this->availableAt($variant, $location) : null;
        if ($problem === null && $available !== null && $available < $milli) {
            $problem = $available <= 0 ? 'sold out.' : 'only '.Quantity::tidy(Quantity::fromMilli($available)).' left.';
        }

        $unitPrice = $variant->unitPriceFor($quantity);

        return [
            'variant_id' => $variant->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_slug' => $product->slug,
            'variant_label' => $variant->label(),
            'photo_url' => $product->photos->first()?->thumbUrl(),
            'unit' => ['name' => $variant->unit->name, 'plural' => $variant->unit->plural, 'allows_decimals' => $variant->unit->allows_decimals],
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'regular_unit_price' => $variant->price,
            'line_total' => (int) round($unitPrice * $milli / 1000),
            'available' => $available === null ? null : Quantity::fromMilli(max(0, $available)),
            'problem' => $problem,
        ];
    }

    /**
     * The location that can send the most of these lines, the default first: one shop order ships from one place.
     *
     * @param  Collection<int, Location>  $locations
     * @param  list<array{0: ProductVariant, 1: string}>  $group
     */
    private function bestLocation(Collection $locations, array $group): ?Location
    {
        return $locations->sortByDesc(fn (Location $location) => collect($group)
            ->filter(fn (array $line) => ! $line[0]->track_stock || $this->availableAt($line[0], $location) >= Quantity::toMilli($line[1]))
            ->count() * 2 + ($location->is_default ? 1 : 0))->first();
    }

    /** Free at one location, in thousandths. */
    private function availableAt(ProductVariant $variant, Location $location): int
    {
        $level = StockLevel::query()->where('product_variant_id', $variant->id)->where('location_id', $location->id)->first();

        return $level === null ? 0 : Quantity::toMilli($level->on_hand) - Quantity::toMilli($level->reserved);
    }

    /**
     * @param  array<string, mixed>  $quote
     * @param  array<string, mixed>  $data
     */
    private function assertPlaceable(array $quote, array $data): void
    {
        if ($quote['shops'] === [] || $quote['missing'] !== []) {
            throw ValidationException::withMessages(['lines' => ['Your cart has items that are no longer on Kheengz. Remove them and order again.']]);
        }
        $problems = collect($quote['shops'])->flatMap(fn (array $s) => $s['problems'])->values()->all();
        if ($problems !== []) {
            throw ValidationException::withMessages(['lines' => $problems]);
        }
        $online = collect($quote['shops'])->pluck('payment_method')->filter(fn (string $m) => PaymentMethod::from($m)->isOnline())->unique();
        if ($online->count() > 1) {
            throw ValidationException::withMessages(['shops' => ['Pay online one way for the whole order: all by Mobile Money or all by card.']]);
        }
        if ($online->isNotEmpty()) {
            $total = $quote['pay_online']['total'];
            if ($total < (int) config('payments.min_amount') || $total > (int) config('payments.max_amount')) {
                throw ValidationException::withMessages(['shops' => ['One online payment is UGX '.number_format((int) config('payments.min_amount')).' to '.number_format((int) config('payments.max_amount')).'. Pay some of it on delivery.']]);
            }
            if ($online->first() === PaymentMethod::MobileMoney->value && ! in_array($data['gateway'] ?? null, $quote['pay_online']['gateways'], true)) {
                throw ValidationException::withMessages(['gateway' => ['Choose MarzPay or OlyCash to pay by Mobile Money.']]);
            }
        }
        $delivers = collect($quote['shops'])->contains(fn (array $s) => $s['fulfilment'] === Fulfilment::Delivery->value);
        if ($delivers && blank($data['street'] ?? null)) {
            throw ValidationException::withMessages(['street' => ['Say where to deliver: the street, building or a landmark.']]);
        }
    }
}
