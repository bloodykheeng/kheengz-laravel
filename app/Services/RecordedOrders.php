<?php

namespace App\Services;

use App\Enums\Fulfilment;
use App\Enums\OrderActor;
use App\Enums\OrderChannel;
use App\Enums\PaymentMethod;
use App\Enums\ShopOrderStatus;
use App\Exceptions\InsufficientStock;
use App\Models\Buyer;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Shop;
use App\Models\ShopOrder;
use App\Models\User;
use App\Support\Quantity;
use App\Support\SerialCounter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A sale or an order the shop took itself, recorded on the phone app, maybe offline (D49; docs/phone-app.md): a
 * walk-in handed over and paid at once, or an order by phone call or WhatsApp to deliver or collect. Written as an
 * order like any other (one shop order), so stock, the orders list, the figures and the money stay in one place. The
 * id is the phone's (`checkout_id`): the same sale sent twice is the same order.
 */
final class RecordedOrders
{
    public function __construct(
        private readonly StockLedger $stock,
        private readonly OrderNotices $notices,
        private readonly ShopOrderMoney $money,
    ) {}

    /**
     * @param  array{id: string, channel: string, recorded_at?: string|null, name?: string|null, phone?: string|null, email?: string|null, fulfilment?: string|null, payment_method: string, delivery_fee?: int|null, street?: string|null, directions?: string|null, note?: string|null, lines: list<array{variant_id: string, quantity: string, unit_price?: int|null}>}  $data
     * @return array{order: Order, created: bool}
     */
    public function record(Shop $shop, User $by, array $data, ?string $device): array
    {
        $id = strtolower($data['id']);

        return Cache::lock("recorded-order:{$id}", 30)->block(10, function () use ($shop, $by, $data, $device, $id) {
            $saved = Order::query()->where('checkout_id', $id)->with('shopOrders')->first();
            if ($saved !== null) {
                abort_if($saved->shopOrders->first()?->shop_id !== $shop->id, 409, 'That sale belongs to another shop.');

                return ['order' => $saved, 'created' => false];
            }

            return ['order' => $this->write($shop, $by, $data, $device, $id), 'created' => true];
        });
    }

    /** @param  array<string, mixed>  $data */
    private function write(Shop $shop, User $by, array $data, ?string $device, string $id): Order
    {
        $channel = OrderChannel::from((string) $data['channel']);
        $walkIn = $channel === OrderChannel::WalkIn;
        $fulfilment = $walkIn ? Fulfilment::Collect : Fulfilment::from((string) $data['fulfilment']);
        $method = PaymentMethod::from((string) $data['payment_method']);
        $at = $this->clamped($data['recorded_at'] ?? null);
        $location = $shop->locations()->orderByDesc('is_default')->orderBy('name')->first()
            ?? throw ValidationException::withMessages(['lines' => ['Add a location to the shop first: stock is kept at a location.']]);

        $lines = $this->lines($shop, $data['lines']);
        $itemsTotal = (int) array_sum(array_column($lines, 'line_total'));
        $deliveryFee = $fulfilment === Fulfilment::Delivery ? max(0, (int) ($data['delivery_fee'] ?? 0)) : 0;
        $phone = filled($data['phone'] ?? null) ? (string) $data['phone'] : null;
        $name = trim((string) ($data['name'] ?? '')) ?: 'Walk-in buyer';
        $status = $walkIn ? ShopOrderStatus::Collected : ShopOrderStatus::Confirmed;

        try {
            $order = DB::transaction(function () use ($shop, $by, $data, $device, $id, $channel, $walkIn, $fulfilment, $method, $at, $location, $lines, $itemsTotal, $deliveryFee, $phone, $name, $status) {
                $buyer = $phone === null ? null : Buyer::query()->firstOrCreate(['phone' => $phone], ['name' => $name]);
                $order = Order::query()->create([
                    'number' => SerialCounter::take(Order::query(), 'number', Order::NUMBER_PREFIX.SerialCounter::monthStem(), 3),
                    'checkout_id' => $id,
                    'buyer_id' => $buyer?->id,
                    'buyer_name' => $name,
                    'buyer_phone' => $phone,
                    'buyer_email' => filled($data['email'] ?? null) ? trim((string) $data['email']) : null,
                    'street' => $fulfilment === Fulfilment::Delivery ? ($data['street'] ?? null) : null,
                    'directions' => $fulfilment === Fulfilment::Delivery ? ($data['directions'] ?? null) : null,
                    'note' => $data['note'] ?? null,
                    'items_total' => $itemsTotal,
                    'delivery_total' => $deliveryFee,
                    'total' => $itemsTotal + $deliveryFee,
                    'channel' => $channel,
                    'recorded_by' => $by->id,
                    'recorded_at' => $at,
                    'recorded_device' => $device,
                ]);
                $shopOrder = $order->shopOrders()->create([
                    'sequence' => 1,
                    'shop_id' => $shop->id,
                    'location_id' => $location->id,
                    'fulfilment' => $fulfilment,
                    'payment_method' => $method,
                    'status' => $status,
                    'placed_at' => $at,
                    'delivery_fee' => $deliveryFee,
                    'items_total' => $itemsTotal,
                    'total' => $itemsTotal + $deliveryFee,
                ]);
                // Paid there and then (cash or Mobile Money to the shop). Set on its own: paid_at is not mass assignable,
                // since only a payment may set it otherwise, and passed in create() it was silently dropped.
                if ($method !== PaymentMethod::OnDelivery) {
                    $shopOrder->forceFill(['paid_at' => $at])->save();
                }
                foreach ($lines as $line) {
                    $item = $shopOrder->items()->create($line['item']);
                    $this->stock->hold($line['variant'], $location, $line['item']['quantity'], 'shop_order', $shopOrder->id);
                    if ($walkIn) {
                        $this->stock->sell($line['variant'], $location, $line['item']['quantity'], 'shop_order', $shopOrder->id);
                    }
                    unset($item);
                }
                $shopOrder->changes()->create([
                    'from_status' => null,
                    'to_status' => $status,
                    'actor' => OrderActor::Shop,
                    'user_id' => $by->id,
                    'moved_at' => $at,
                    'device' => $device,
                ]);
                if ($walkIn) {
                    $this->money->moved($shopOrder, $status);
                }

                return $order;
            });
        } catch (InsufficientStock $e) {
            throw ValidationException::withMessages(['lines' => ["Kheengz has only {$e->available} of something in this sale. Add or count the stock, then send the sale again."]]);
        }

        if (! $walkIn) {
            $this->notices->recorded($order->load('shopOrders.shop'));
        }

        return $order;
    }

    /**
     * The sale's lines, each at the shop's own price for it (the listed price, with its quantity breaks, by default).
     *
     * @param  list<array{variant_id: string, quantity: string, unit_price?: int|null}>  $input
     * @return list<array{variant: ProductVariant, line_total: int, item: array<string, mixed>}>
     */
    private function lines(Shop $shop, array $input): array
    {
        $variants = ProductVariant::query()
            ->whereIn('id', array_map(fn (array $l) => strtolower($l['variant_id']), $input))
            ->whereHas('product', fn ($q) => $q->where('shop_id', $shop->id))
            ->with('product', 'unit', 'priceBreaks')
            ->get()
            ->keyBy('id');

        return array_map(function (array $line, int $i) use ($variants) {
            $variant = $variants->get(strtolower($line['variant_id']))
                ?? throw ValidationException::withMessages(["lines.{$i}.variant_id" => ['That product is not this shop\'s.']]);
            $quantity = (string) $line['quantity'];
            $listed = $variant->unitPriceFor($quantity);
            $price = isset($line['unit_price']) ? (int) $line['unit_price'] : $listed;

            return [
                'variant' => $variant,
                'line_total' => (int) round($price * Quantity::toMilli($quantity) / 1000),
                'item' => [
                    'product_id' => $variant->product_id,
                    'product_variant_id' => $variant->id,
                    'product_name' => $variant->product->name,
                    'variant_label' => $variant->label() === '' ? null : $variant->label(),
                    'unit_name' => $variant->unit->name,
                    'unit_plural' => $variant->unit->plural,
                    'quantity' => $quantity,
                    'unit_price' => $price,
                    'regular_unit_price' => $variant->price,
                    'line_total' => (int) round($price * Quantity::toMilli($quantity) / 1000),
                ],
            ];
        }, $input, array_keys($input));
    }

    /** When it happened: the phone's time, never later than now (a clock running ahead is clamped, never refused). */
    private function clamped(?string $sent): CarbonImmutable
    {
        $now = CarbonImmutable::now();

        return $sent ? CarbonImmutable::parse($sent)->utc()->min($now) : $now;
    }

    /** A recorded order's part (one per recorded order). */
    public static function part(Order $order): ShopOrder
    {
        return $order->shopOrders()->sole();
    }
}
