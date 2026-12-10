# Orders

Workspace decisions D7, D33, D34 and D40. How a buyer with no account orders, how one order splits per shop,
and how each shop moves its part to the buyer with its stock in step. Payments online arrive with step 6;
until then every order is pay on delivery (or pay when collecting).

## The pieces

| Table | What it holds |
| --- | --- |
| `delivery_areas` | Kheengz's one list: regions (no parent) and the areas in them. Kept by the Admin (`manage delivery areas`), ordered with Up and Down |
| `shop_delivery_areas` | An area a shop delivers to: fee, usual time, pay on delivery allowed there and up to what shop order total |
| `shops.allows_pickup` | Whether buyers may collect from the shop's location |
| `riders` | A vendor's boda riders, saved once, picked when an order goes out (D7) |
| `buyers`, `buyer_addresses` | A phone that was confirmed, the name and email it last ordered with, its last five addresses |
| `orders` | One checkout: one number (`KZ122026001`, SerialCounter, never reused), the buyer and address as they were, totals, origin (D29) |
| `shop_orders` | One shop's part: its location, delivery or collection, payment method, status, fee, rider |
| `order_items` | A line as it was: name, variant, unit, quantity, unit price (after any price break), regular price |
| `shop_order_status_changes` | Every step: from, to, who (Buyer, Shop, Kheengz, Automatic), the user, the reason |

An order's own status is read from its parts (`Order::summary()`: Cancelled, Completed, In progress, Closed),
never stored. A part's reference is the number and its place: `KZ122026001-2`.

## A buyer proves their phone once (`App\Services\BuyerPhone`)

1. `POST public/phone-codes {phone}` sends a 6-digit code by SMS. Ugandan numbers only (the SMS gateway). At
   most five codes an hour per number, and the `otp-codes` limit per number per minute.
2. `POST public/phone-codes/{token}/confirm {code}` checks it under a lock (a double tap cannot use it twice).
   Five wrong tries burn it; a new one may be asked for after 60 seconds (`/resend`). The code lives in the
   cache only ([otp-and-short-lived-secrets.md](otp-and-short-lived-secrets.md)).
3. The answer carries a **buyer token**: the buyer id and phone, encrypted and signed with the app key, good
   for 90 days. The browser keeps it and sends it in `X-Buyer-Token`. A token stops working when it expires or
   the buyer's phone no longer matches. `GET public/buyer` returns the name, email and saved addresses.

## Checkout (`App\Services\Checkout`)

The cart lives in the browser (D33): variant ids and quantities only. Everything else is worked out again on
the server every time.

- `POST public/checkout/quote {lines, delivery_area_id, shops}` writes nothing. It groups the lines by shop
  and, per shop:
  - prices each line with `ProductVariant::unitPriceFor` (the lowest price break the quantity reaches);
  - picks **one location** that can send the most lines, the default first. A shop order ships from one place;
  - offers delivery when the shop serves the buyer's area and no item is collect only, and collection when
    `allows_pickup`. With no choice made, delivery wins;
  - offers pay on delivery: always when collecting; on delivery where the area allows it, up to its limit;
  - lists every **problem** in plain words: not on sale, sold out, only 2 left, whole pieces only, does not
    deliver to Gulu yet, pay on delivery only up to UGX 150,000.

  `can_place` is true only when no shop has a problem.
- `POST public/orders` (buyer token required) runs the quote again and refuses with its problems, then, in one
  transaction, writes the order, its parts, items and first status change, and **holds** every counted item
  through `StockLedger::hold` (locked row, never below zero). Two buyers cannot both get the last one: the
  second is told "Some items just sold out". The buyer's name, email and address are saved for next time.
- **Placed once:** the browser sends a `checkout_id` (a ULID made when checkout opens). The same id again,
  from a second tap or a retry after a dropped connection, returns the first order (200, not 201). It is
  unique in the table and checked under a cache lock.
- Origin (D29): IP, device, platform, browser, the share link's `source` and the referrer are stored on the
  order from the request (`App\Support\VisitorOrigin`); country, region and city are filled later on the queue
  (`App\Jobs\LocateOrder`, `App\Support\IpPlace`).

## Moving an order on (`App\Services\OrderFulfilment`)

```
Delivery:   Placed -> Confirmed -> (Packed) -> Out for delivery -> Delivered | Returned
Collection: Placed -> Confirmed -> (Packed) -> Ready for collection -> Collected
Cancelled:  from Placed, Confirmed, Packed or Ready for collection
```

- Every move locks the part, checks the step is allowed (`ShopOrderStatus::next`), and writes a status change.
- **Stock follows the step** in the same transaction: held while open, **sold** (off the shelf and out of the
  hold) when Delivered or Collected, **released** when Cancelled or Returned.
- **Out for delivery** needs a rider: one of the vendor's saved riders, or a name and phone, which is saved as a
  new rider for next time. The rider's name and phone are copied onto the part.
- A shop or Kheengz cancelling must give a reason; the buyer is told it.
- **The buyer** may cancel a part only while it is Placed (`POST public/orders/{number}/parts/{n}/cancel`).
- **Kheengz** (`manage orders`) may only cancel, as Kheengz, for a shop that cannot be reached. Everything
  else is the shop's (`ShopOrderPolicy::fulfil`: `run shops` and the shop is theirs).

## The clock (`orders:follow-up`, every five minutes)

- A part still Placed after **2 hours** is reminded once: a bell notice to the shop's people
  (`OrderNeedsConfirming`) and an SMS to the shop's phone. `reminded_at` is claimed first, so overlapping
  runs never remind twice.
- After **24 hours** it is cancelled as Automatic, its stock released, the buyer told by SMS and the shop in
  the bell.

## Who hears what (`App\Services\OrderNotices`)

All queued (`SendSmsJob`, notifications), after the commit.

| When | Buyer (SMS) | Shop |
| --- | --- | --- |
| Placed | Order number, total, track link | Bell `OrderPlaced` to its people, SMS to the shop's phone |
| Confirmed | Confirmed, and the usual delivery time (or that we will tell them when it leaves, or is ready to collect) | |
| Out for delivery | The rider's name and phone, what to pay | |
| Ready for collection | Where, what to pay | |
| Cancelled by the shop or Kheengz | Who cancelled (the shop, or "we" for Kheengz) and why | Bell `OrderCancelled` when Kheengz did it |
| Cancelled by the buyer | | Bell `OrderCancelled` |
| Not confirmed in 2 h / 24 h | (24 h) cancelled, sorry | Bell + SMS reminder (2 h); bell (24 h) |

## Following an order

- `GET public/orders` and `GET public/orders/{number}` with the buyer token: the buyer's own orders, whole.
- `POST public/orders/track {phone, number}` with no token: the order without the street, directions or note,
  and the phone masked to its last three digits (`07** *** 456`). Limited per phone typed (`buyer-writes`), so guessing numbers runs into the limit.

## The dashboard

| Endpoint | Who |
| --- | --- |
| `GET shop-orders` (filters `shop_id`, `status`, `open`, `fulfilment`, `search`, `created_from`, `created_to`; `waiting` = Placed count) | Kheengz (`view orders`) all; a vendor's people their shops' |
| `GET shop-orders/{id}`, `POST shop-orders/{id}/status {status, reason, rider_id \| rider_name + rider_phone}` | As above; moving is the shop's |
| `GET/POST vendors/{vendor}/riders`, `PUT/DELETE riders/{id}` | The vendor's people. A rider who carried an order is switched off, not deleted |
| `GET/PUT shops/{shop}/delivery {allows_pickup, areas[]}` | The shop's people (saved whole). At least one area, or collection |
| `GET delivery-areas`; `POST/PUT/DELETE delivery-areas`, `POST delivery-areas/{id}/move` | Read by anyone signed in; kept by `manage delivery areas`. One in use is switched off, not deleted |

The storefront's shop payload carries `delivery` (`allows_pickup`, the active areas with fee and usual time), so
a buyer sees before the cart where a shop delivers.

## Seeding

`DeliveryAreaSeeder` (in `DatabaseSeeder`): Kampala's suburbs, Wakiso, Mukono and the big towns. It adds what is
missing and never renames or removes, so it may run on a live system. `DemoShopSeeder` gives the demo shop
delivery to all of them (Kampala same day, pay on delivery up to UGX 500,000; towns by bus, payment first)
and one rider.

## Tests

`tests/Feature/Orders/`: BuyerPhoneTest, CheckoutTest, OrderFulfilmentTest, DeliverySetupTest.
