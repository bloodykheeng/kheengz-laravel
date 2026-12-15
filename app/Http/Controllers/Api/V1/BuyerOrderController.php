<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Fulfilment;
use App\Enums\Gateway;
use App\Enums\OrderActor;
use App\Enums\PaymentMethod;
use App\Enums\ShopOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Buyer;
use App\Models\BuyerAddress;
use App\Models\DeliveryArea;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ShopDeliveryArea;
use App\Payments\Data\CallbackResult;
use App\Rules\PhoneNumber;
use App\Services\BuyerPhone;
use App\Services\Checkout;
use App\Services\OrderFulfilment;
use App\Services\PaymentService;
use App\Support\BuyerRateLimits;
use App\Support\Like;
use App\Support\Phone;
use App\Support\TreeLineage;
use App\Support\VisitorOrigin;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Buying with no account (D33, D40; docs/orders.md): the delivery areas, a code to prove the phone once, the price
 * of a cart, placing it, and following orders. A buyer who confirmed their phone sends the token they got in the
 * X-Buyer-Token header; tracking by phone and order number needs no token and shows less. Parts paid online are
 * paid here too (D41): a prompt at checkout, again from the order page until the hour is up.
 */
#[Group('Buying', 'Checkout and orders for buyers with no account.', weight: 9)]
class BuyerOrderController extends Controller
{
    public function __construct(
        private readonly BuyerPhone $phones,
        private readonly Checkout $checkout,
        private readonly OrderFulfilment $fulfilment,
        private readonly PaymentService $payments,
    ) {}

    /**
     * Find your place (D42): `search` through every place a buyer can choose, by name, each with where it is
     * ("Ntinda, Nakawa division, Kampala"). With no search, the places shops have set terms on, to start from.
     * Paged, 20 at a time.
     */
    public function deliveryAreas(Request $request): JsonResponse
    {
        $search = trim((string) ($request->validate(['search' => ['nullable', 'string', 'max:80']])['search'] ?? ''));

        $query = DeliveryArea::query()->usable();
        if ($search !== '') {
            Like::orderByMatch(Like::contains($query, 'delivery_areas.name', $search), 'delivery_areas.name', $search);
        } else {
            $query->whereIn('delivery_areas.id', ShopDeliveryArea::query()->where('delivers', true)->select('delivery_area_id'));
        }
        $places = $query->orderBy('name')->orderBy('id')->paginate(20)->appends($request->query());
        TreeLineage::apply($places->getCollection(), DeliveryArea::class, DeliveryArea::MAX_DEPTH);

        return response()->json([
            'data' => $places->getCollection()->map(fn (DeliveryArea $p) => ['id' => $p->id, 'name' => $p->name, 'level' => $p->level, 'label' => $p->label()])->values(),
            'meta' => ['current_page' => $places->currentPage(), 'last_page' => $places->lastPage(), 'total' => $places->total(), 'per_page' => $places->perPage()],
        ]);
    }

    public function startCode(Request $request): JsonResponse
    {
        $phone = $request->validate(['phone' => ['required', 'string', 'max:20']])['phone'];

        return response()->json(['message' => 'Code sent.', 'data' => $this->phones->start($phone)], 201);
    }

    public function resendCode(string $token): JsonResponse
    {
        return response()->json(['message' => 'New code sent.', 'data' => $this->phones->resend($token)]);
    }

    public function confirmCode(Request $request, string $token): JsonResponse
    {
        $code = $request->validate(['code' => ['required', 'string', 'digits:6']])['code'];
        $confirmed = $this->phones->confirm($token, $code);

        return response()->json(['message' => 'Phone confirmed.', 'data' => [
            'buyer_token' => $confirmed['buyer_token'],
            'buyer' => $this->buyerData($confirmed['buyer']),
        ]]);
    }

    /** Who the token is, with their saved addresses, to fill checkout in. */
    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->buyerData($this->buyer($request))]);
    }

    public function quote(Request $request): JsonResponse
    {
        $validated = $request->validate($this->cartRules());

        return response()->json(['data' => $this->checkout->quote($validated['lines'], $validated['delivery_area_id'] ?? null, $validated['shops'] ?? [])]);
    }

    /**
     * Place an order (D47): with no account and no code, a name and a phone are enough; a buyer who confirmed their
     * phone (D40) sends their token instead and the phone is theirs. The device keeps its `checkout_id`: sent back as
     * X-Order-Key it follows, pays and cancels this order, and no other.
     */
    public function place(Request $request): JsonResponse
    {
        $buyer = $this->phones->buyerFrom($request->header(BuyerRateLimits::BUYER_TOKEN_HEADER));
        $confirmed = $buyer !== null;
        if ($buyer === null) {
            $phone = $request->validate(
                ['phone' => ['required', 'string', 'max:20', new PhoneNumber]],
                ['phone.required' => 'Enter your phone number: the rider calls it and the order number comes by SMS.'],
            )['phone'];
            $international = Phone::international((string) $phone) ?? (string) $phone;
            $buyer = Buyer::query()->firstOrCreate(['phone' => $international], ['name' => trim((string) $request->input('name')) ?: 'Buyer']);
        }
        $validated = $request->validate([
            ...$this->cartRules(),
            'checkout_id' => ['required', 'ulid'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['nullable', 'email', 'max:255'],
            'street' => ['nullable', 'string', 'max:160'],
            'directions' => ['nullable', 'string', 'max:300'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'note' => ['nullable', 'string', 'max:500'],
            'source' => ['nullable', 'string', 'max:40'],
            'referrer' => ['nullable', 'string', 'max:255'],
            // Paying online: the wallet, and the Mobile Money number to prompt (the buyer's own when left out).
            'gateway' => ['nullable', Rule::enum(Gateway::class)],
            'pay_phone' => ['nullable', 'string', 'max:20'],
        ]);

        ['order' => $order, 'created' => $created] = $this->checkout->place($buyer, $validated, VisitorOrigin::from($request), $confirmed);

        // The order stands whatever the gateway says; a refused prompt is shown on the order page to try again.
        $paymentError = null;
        if ($created && $order->shopOrders()->where('status', ShopOrderStatus::AwaitingPayment)->exists()) {
            $paymentError = $this->startPayment($order, $validated['gateway'] ?? null, $validated['pay_phone'] ?? null);
        }

        return response()->json([
            'message' => $created ? "Order {$order->number} placed." : "Order {$order->number} was already placed.",
            'data' => new OrderResource($this->loadForBuyer($order)),
            'payment_error' => $paymentError,
        ], $created ? 201 : 200);
    }

    /** Pay what is still awaiting payment: a first try that was refused, a declined prompt, or another number. */
    public function pay(Request $request, string $number): JsonResponse
    {
        $order = $this->orderFor($request, $number);
        $validated = $request->validate([
            'gateway' => ['nullable', Rule::enum(Gateway::class)],
            'pay_phone' => ['nullable', 'string', 'max:20'],
        ]);

        $error = $this->startPayment($order, $validated['gateway'] ?? null, $validated['pay_phone'] ?? null);
        if ($error !== null) {
            throw ValidationException::withMessages(['payment' => [$error]]);
        }

        return response()->json(['message' => 'Check your phone to approve the payment.', 'data' => new OrderResource($this->loadForBuyer($order->refresh()))]);
    }

    /**
     * The sandbox phone (PAYMENT_DRIVER=sandbox): approve or decline a prompt from the waiting screen. No money moves,
     * and a payment made live never answers here.
     */
    public function sandbox(Request $request, string $number, Payment $payment): JsonResponse
    {
        $order = $this->orderFor($request, $number);
        abort_unless($payment->is_sandbox && $payment->order_id === $order->id, 404);
        $outcome = $request->validate(['outcome' => ['required', Rule::in(['approve', 'decline'])]])['outcome'];

        $this->payments->apply($payment, new CallbackResult(
            outcome: $outcome === 'approve' ? CallbackResult::SUCCESSFUL : CallbackResult::FAILED,
            providerCode: $outcome === 'approve' ? 'SANDBOX-OK' : 'SANDBOX-DECLINED',
            failureReason: $outcome === 'approve' ? null : 'The payment was declined on the phone.',
            payload: ['outcome' => $outcome, 'sandbox' => true],
        ));

        return response()->json(['data' => new OrderResource($this->loadForBuyer($order->refresh()))]);
    }

    /** Prompt for the order's unpaid parts. The reason it could not, or null when the prompt went out. */
    private function startPayment(Order $order, ?string $gateway, ?string $phone): ?string
    {
        $part = $order->shopOrders()->where('status', ShopOrderStatus::AwaitingPayment)->first();
        if ($part === null) {
            return 'Nothing on this order is waiting to be paid.';
        }
        $method = $part->payment_method;

        try {
            $this->payments->startForOrder(
                $order,
                Gateway::tryFrom((string) $gateway) ?? Gateway::MarzPay,
                $method,
                $method === PaymentMethod::Card ? null : (filled($phone) ? Phone::international((string) $phone) : $order->buyer_phone),
            );
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->first() ?? 'The payment could not start.';
        }

        return null;
    }

    /** The token's orders, newest first. */
    public function mine(Request $request): JsonResponse
    {
        $buyer = $this->buyer($request);
        $orders = Order::query()->where('buyer_id', $buyer->id)->with($this->buyerRelations())
            ->orderByDesc('created_at')->orderBy('id', 'desc')->paginate(5);

        return OrderResource::collection($orders)->response();
    }

    public function show(Request $request, string $number): OrderResource
    {
        $order = $this->orderFor($request, $number);

        return new OrderResource($this->loadForBuyer($order));
    }

    /** Anyone with the phone and the number may follow an order; the address stays out. */
    public function track(Request $request): OrderResource
    {
        $validated = $request->validate(['phone' => ['required', 'string', 'max:20'], 'number' => ['required', 'string', 'max:20']]);
        $phone = Phone::international($validated['phone']);
        $order = $phone === null ? null : Order::query()->where('number', mb_strtoupper(trim($validated['number'])))->where('buyer_phone', $phone)->first();
        if ($order === null) {
            throw ValidationException::withMessages(['number' => ['No order has that number and phone. Check both and try again.']]);
        }

        return (new OrderResource($this->loadForBuyer($order)))->brief();
    }

    /** The buyer cancels one shop's part while the shop has not confirmed it. */
    public function cancel(Request $request, string $number, int $sequence): OrderResource
    {
        $order = $this->orderFor($request, $number);
        $part = $order->shopOrders()->where('sequence', $sequence)->firstOrFail();
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:300']])['reason'] ?? null;

        // OrderFulfilment says why when it cannot: confirmed by the shop, or already paid.
        $this->fulfilment->move($part, ShopOrderStatus::Cancelled, OrderActor::Buyer, reason: $reason);

        return new OrderResource($this->loadForBuyer($order->refresh()));
    }

    /** @return array<string, mixed> */
    private function cartRules(): array
    {
        return [
            'lines' => ['required', 'array', 'min:1', 'max:'.Checkout::MAX_LINES],
            'lines.*.variant_id' => ['required', 'string', 'distinct', 'max:26'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'delivery_area_id' => ['nullable', 'string', 'max:26'],
            'shops' => ['sometimes', 'array', 'max:'.Checkout::MAX_LINES],
            'shops.*.fulfilment' => ['nullable', Rule::enum(Fulfilment::class)],
            'shops.*.payment_method' => ['nullable', Rule::enum(PaymentMethod::class)->only(PaymentMethod::marketplace())],
        ];
    }

    /**
     * One of the buyer's orders: by their token (D40, every order of their phone), or by the key the device kept when
     * it placed this one without a code (D47). Neither: 401, as the website and the app ask for a code then.
     */
    private function orderFor(Request $request, string $number): Order
    {
        $buyer = $this->phones->buyerFrom($request->header(BuyerRateLimits::BUYER_TOKEN_HEADER));
        $key = trim((string) $request->header(BuyerRateLimits::ORDER_KEY_HEADER));
        abort_if($buyer === null && $key === '', 401, 'Confirm your phone number to go on.');

        // The token's own order, else the one this key opens (a device may hold a token for another phone).
        return Order::query()->where('number', $number)
            ->where(fn (Builder $q) => $q
                ->when($buyer !== null, fn (Builder $w) => $w->orWhere('buyer_id', $buyer?->id))
                ->when($key !== '', fn (Builder $w) => $w->orWhere('checkout_id', $key)))
            ->firstOrFail();
    }

    private function buyer(Request $request): Buyer
    {
        $buyer = $this->phones->buyerFrom($request->header(BuyerRateLimits::BUYER_TOKEN_HEADER));
        abort_if($buyer === null, 401, 'Confirm your phone number to go on.');

        return $buyer;
    }

    /** @return array<string, mixed> */
    private function buyerData(Buyer $buyer): array
    {
        return [
            'phone' => Phone::local($buyer->phone),
            'name' => $buyer->name,
            'email' => $buyer->email,
            'addresses' => $this->addresses($buyer)
                ->map(fn (BuyerAddress $a) => [
                    'id' => $a->id,
                    'delivery_area_id' => $a->delivery_area_id,
                    'area' => $a->area->label(),
                    'street' => $a->street,
                    'directions' => $a->directions,
                ])->values(),
        ];
    }

    /**
     * The buyer's last five addresses, their places named as buyers read them.
     *
     * @return Collection<int, BuyerAddress>
     */
    private function addresses(Buyer $buyer): Collection
    {
        $addresses = $buyer->addresses()->with('area')->orderByDesc('last_used_at')->orderBy('id', 'desc')->limit(5)->get();
        TreeLineage::apply($addresses->map(fn (BuyerAddress $a) => $a->area), DeliveryArea::class, DeliveryArea::MAX_DEPTH);

        return $addresses;
    }

    /** @return array<int|string, mixed> */
    private function buyerRelations(): array
    {
        return ['latestPayment', 'shopOrders.shop', 'shopOrders.location', 'shopOrders.changes', 'shopOrders.items.product.photos' => fn (Builder $q) => $q->limit(1)];
    }

    private function loadForBuyer(Order $order): Order
    {
        return $order->load($this->buyerRelations());
    }
}
