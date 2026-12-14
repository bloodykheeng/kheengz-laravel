<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Fulfilment;
use App\Enums\OrderChannel;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Resources\ShopOrderResource;
use App\Models\Shop;
use App\Rules\PhoneNumber;
use App\Services\RecordedOrders;
use App\Support\Phone;
use App\Traits\LoggableTrait;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Sales a shop records itself on the phone app, maybe offline (D49; docs/phone-app.md): a walk-in, or an order by
 * phone call or WhatsApp. The phone makes the sale's id and sends when it happened; a repeat answers with the saved
 * order.
 */
#[Group('Orders', 'Shop orders and moving them on.', weight: 10)]
final class RecordedOrderController extends Controller
{
    use LoggableTrait;

    public function store(Request $request, Shop $shop, RecordedOrders $orders): JsonResponse
    {
        if ($request->filled('phone')) {
            $request->merge(['phone' => Phone::international((string) $request->input('phone')) ?? $request->input('phone')]);
        }
        $walkIn = $request->input('channel') === OrderChannel::WalkIn->value;
        $validated = $request->validate([
            'id' => ['required', 'string', 'ulid'],
            'channel' => ['required', Rule::in(OrderChannel::recordedValues())],
            'recorded_at' => ['nullable', 'date'],
            'name' => [$walkIn ? 'nullable' : 'required', 'string', 'min:2', 'max:120'],
            'phone' => [$walkIn ? 'nullable' : 'required', 'string', new PhoneNumber],
            'email' => ['nullable', 'email', 'max:255'],
            'fulfilment' => [$walkIn ? 'nullable' : 'required', Rule::enum(Fulfilment::class)],
            // A walk-in is paid there and then; an order may also be paid on delivery or collection.
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)->only($walkIn ? [PaymentMethod::Cash, PaymentMethod::ShopMobileMoney] : PaymentMethod::recorded())],
            'delivery_fee' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'street' => ['nullable', 'string', 'max:160'],
            'directions' => ['nullable', 'string', 'max:300'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.variant_id' => ['required', 'string', 'size:26'],
            'lines.*.quantity' => ['required', 'string', 'regex:/^\d{1,7}(\.\d{1,3})?$/', 'not_in:0,0.0,0.00,0.000'],
            'lines.*.unit_price' => ['nullable', 'integer', 'min:1', 'max:100000000'],
        ], [
            'name.required' => 'Enter the buyer\'s name.',
            'phone.required' => 'Enter the buyer\'s phone: the rider calls it.',
            'lines.required' => 'Add what was sold.',
        ]);

        $device = $request->user()->currentAccessToken()?->getAttribute('name');
        ['order' => $order, 'created' => $created] = $orders->record($shop, $request->user(), $validated, $device);
        $part = RecordedOrders::part($order);

        if ($created) {
            $this->logActivity('order_recorded', "{$order->channel->value} sale {$order->number} recorded for {$shop->name}.", [
                'channel' => $order->channel->value, 'total' => $order->total, 'device' => $device,
            ], $part);
        }

        return response()->json([
            'message' => $created ? "Recorded: {$part->reference()}." : "Already saved: {$part->reference()}.",
            'data' => (new ShopOrderResource($part->load(['order.latestPayment', 'refundedBy', 'shop', 'location', 'items', 'changes.user'])))->resolve(),
        ], $created ? 201 : 200);
    }
}
