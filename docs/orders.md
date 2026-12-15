# Orders

Workspace decisions D7, D33, D34, D40 and D41. How a buyer with no account orders, how one order splits per shop,
and how each shop moves its part to the buyer with its stock in step. Each part is paid on delivery (or when
collected) or online by Mobile Money or card; the money side (payments, the shop ledger, payouts, debt, refunds) is
in [payments.md](payments.md).

## The pieces

| Table | What it holds |
| --- | --- |
| `delivery_areas` | Kheengz's one list of places, a tree of any depth (D42): a country (no parent) down to villages, each with its `level` ("District", "Parish") and an optional map pin. At most `DeliveryArea::MAX_DEPTH` (8) deep; sorted by name. Kept by the Admin (`manage delivery areas`) |
| `delivery_area_requests` | A shop asking for a place the list lacks, in a place it names; the Admin adds it (new, or one that fits) or declines with a reason |
| `shop_delivery_areas` | A shop's terms on a place, covering everything under it: fee, usual time, pay on delivery there and up to what shop order total; or `delivers = false`, leaving a place out of a covered one. At most 300 per shop |
| `shops.allows_pickup` | Whether buyers may collect from the shop's location |
| `shops.accepts_mobile_money`, `shops.accepts_card` | Whether buyers may pay the shop online, and how (Mobile Money on by default, card off) |
| `riders` | A vendor's boda riders, saved once, picked when an order goes out (D7) |
| `buyers`, `buyer_addresses` | A phone that was confirmed, the name and email it last ordered with, its last five addresses |
| `orders` | One checkout: one number (`KZ122026001`, SerialCounter, never reused), the buyer and address as they were, totals, origin (D29) |
| `shop_orders` | One shop's part: its location, delivery or collection, payment method, status, fee, rider; `placed_at` (when the shop was told), `paid_at`, and a refund owed |
| `order_items` | A line as it was: name, variant, unit, quantity, unit price (after any price break), regular price |
| `shop_order_status_changes` | Every step: from, to, who (Buyer, Shop, Kheengz, Automatic), the user, the reason |

An order's own status is read from its parts (`Order::summary()`: Cancelled, Completed, Awaiting payment, In
progress, Closed), never stored. A part's reference is the number and its place: `KZ122026001-2`.

## A buyer proves their phone once (`App\Services\BuyerPhone`)

1. `POST public/phone-codes {phone}` sends a 6-digit code by SMS. Ugandan numbers only (the SMS gateway). At
   most five codes an hour per number, and the `otp-codes` limit per number per minute.
2. `POST public/phone-codes/{token}/confirm {code}` checks it under a lock (a double tap cannot use it twice).
   Five wrong tries burn it; a new one may be asked for after 60 seconds (`/resend`). The code lives in the
   cache only ([otp-and-short-lived-secrets.md](otp-and-short-lived-secrets.md)).
3. The answer carries a **buyer token**: the buyer id and phone, encrypted and signed with the app key, good
   for 90 days. The browser keeps it and sends it in `X-Buyer-Token`. A token stops working when it expires or
   the buyer's phone no longer matches. `GET public/buyer` returns the name, email and saved addresses.

**No code to buy (D47).** `POST public/orders` without a token takes `phone` (required) and places the order for that
number; the code is needed only for `GET public/orders` (every order of a phone) and to fill checkout from saved
details. The device keeps the order's `checkout_id` and sends it as `X-Order-Key`: it opens that order only
(`show`, `pay`, `cancel`, the sandbox). An order placed without a code never changes the buyer's saved name, email or
places (`Checkout::place(..., confirmed: false)`).

## Checkout (`App\Services\Checkout`)

The cart lives in the browser (D33): variant ids and quantities only. Everything else is worked out again on
the server every time.

- `POST public/checkout/quote {lines, delivery_area_id, shops}` writes nothing. It groups the lines by shop
  and, per shop:
  - prices each line with `ProductVariant::unitPriceFor` (the lowest price break the quantity reaches);
  - picks **one location** that can send the most lines, the default first. A shop order ships from one place;
  - offers delivery when the shop's terms cover the buyer's place and no item is collect only, and collection
    when `allows_pickup`. **The nearest place with terms wins**: the buyer's place and every place above it
    (`DeliveryArea::lineage()`, one recursive query) are matched against the shop's terms in one query
    (`ShopDeliveryArea::coveringFor`), and the deepest wins, so a village can cost more than its district or be
    left out. A place switched off, or inside one that is, cannot be chosen. With no choice made, delivery wins;
  - offers pay on delivery: always when collecting; on delivery where the area allows it, up to its limit; and
    only while the Admin has it on (`pay_on_delivery_enabled`);
  - offers **Mobile Money** where the shop takes it and MarzPay or OlyCash is on, and **card** where the shop
    takes cards and the Admin has card on (through MarzPay). Asked for nothing, pay on delivery wins where it can
    be, else the first way open online;
  - lists every **problem** in plain words: not on sale, sold out, only 2 left, whole pieces only, does not
    deliver to Gulu yet, pay on delivery only up to UGX 150,000.

  `can_place` is true only when no shop has a problem. `pay_online` says what is paid online now (`total`), the
  wallets on (`gateways`) and whether no money moves (`sandbox`).
- `POST public/orders` (buyer token required) runs the quote again and refuses with its problems, then, in one
  transaction, writes the order, its parts, items and first status change, and **holds** every counted item
  through `StockLedger::hold` (locked row, never below zero). Two buyers cannot both get the last one: the
  second is told "Some items just sold out". The buyer's name, email and address are saved for next time.
- **Paying online:** every part paid online is paid in **one payment, one way** (all Mobile Money or all card),
  UGX 500 to 10,000,000. Mobile Money needs `gateway` (MarzPay or OlyCash) and prompts `pay_phone`, else the
  buyer's own number. Those parts are written as **Awaiting payment** (stock held, `placed_at` empty) and the
  prompt goes out after the order is written; a refused prompt comes back as `payment_error` with the order, to
  try again from the order page (`POST public/orders/{number}/pay`).
- **Placed once:** the browser sends a `checkout_id` (a ULID made when checkout opens). The same id again,
  from a second tap or a retry after a dropped connection, returns the first order (200, not 201). It is
  unique in the table and checked under a cache lock.
- Origin (D29): IP, device, platform, browser, the share link's `source` and the referrer are stored on the
  order from the request (`App\Support\VisitorOrigin`); country, region and city are filled later on the queue
  (`App\Jobs\LocateOrder`, `App\Support\IpPlace`).

## Moving an order on (`App\Services\OrderFulfilment`)

```
Paid online: Awaiting payment -> Placed (when the payment lands) | Cancelled (unpaid, or by the buyer)
Delivery:    Placed -> Confirmed -> (Packed) -> Out for delivery -> Delivered | Returned
Collection:  Placed -> Confirmed -> (Packed) -> Ready for collection -> Collected
Cancelled:   from Placed, Confirmed, Packed or Ready for collection
```

- Every move locks the part, checks the step is allowed (`ShopOrderStatus::next`), and writes a status change.
- **Stock follows the step** in the same transaction: held while open, **sold** (off the shelf and out of the
  hold) when Delivered or Collected, **released** when Cancelled or Returned. So does **the money**
  (`ShopOrderMoney`, [payments.md](payments.md)): commission owed when a pay on delivery part is handed over,
  commission back and a refund owed when a paid part is cancelled or returned.
- **Awaiting payment** is not the shop's yet: only its payment landing (`PaymentService`, as Automatic) places
  it, and the shop neither sees it (`ShopOrderPolicy::view`, the list) nor moves it.
- **Out for delivery** needs a rider: one of the vendor's saved riders, or a name and phone, which is saved as a
  new rider for next time. The rider's name and phone are copied onto the part.
- A shop or Kheengz cancelling must give a reason; the buyer is told it.
- **The buyer** may cancel a part only while it is Awaiting payment or Placed and not paid online
  (`POST public/orders/{number}/parts/{n}/cancel`). A paid part is cancelled by the shop or Kheengz.
- **Kheengz** (`manage orders`) may only cancel, as Kheengz, for a shop that cannot be reached. Everything
  else is the shop's (`ShopOrderPolicy::fulfil`: `run shops` and the shop is theirs).

## The clock (`orders:follow-up`, every five minutes)

- Both counts start when the shop was told (`placed_at`): at ordering for pay on delivery, when the money landed
  for a part paid online.
- A part still Placed after **2 hours** is reminded once: a bell notice to the shop's people
  (`OrderNeedsConfirming`) and an SMS to the shop's phone. `reminded_at` is claimed first, so overlapping
  runs never remind twice.
- After **24 hours** it is cancelled as Automatic, its stock released, the buyer told by SMS and the shop in
  the bell (with the refund owed, when it was paid online).
- A part still **Awaiting payment an hour** after the order (`payments.unpaid_cancel_after_minutes`) is
  cancelled and its stock released, unless a prompt is still out (the expiry sweep fails those first). Only the
  buyer is told: the shop never heard of it.

## Who hears what (`App\Services\OrderNotices`)

All queued (`SendSmsJob`, notifications), after the commit.

| When | Buyer (SMS) | Shop |
| --- | --- | --- |
| Placed (pay on delivery parts) | Order number, what to pay on delivery, track link | Bell `OrderPlaced` to its people, SMS to the shop's phone |
| Paid online (`OrderNotices::paid`) | The payment received, track link | As Placed, marked "Paid online" |
| Confirmed | Confirmed, and the usual delivery time (or that we will tell them when it leaves, or is ready to collect) | |
| Out for delivery | The rider's name and phone, what to pay | |
| Ready for collection | Where, what to pay | |
| Cancelled by the shop or Kheengz | Who cancelled (the shop, or "we" for Kheengz), why, and the refund owed when it was paid | Bell `OrderCancelled` when Kheengz did it |
| Returned after paying online | That it came back and the refund owed | |
| Not paid within the hour | Cancelled, not paid | Nothing (never told) |
| Cancelled by the buyer | | Bell `OrderCancelled` |
| Not confirmed in 2 h / 24 h | (24 h) cancelled, sorry | Bell + SMS reminder (2 h); bell (24 h) |

## Following an order

- `GET public/orders` and `GET public/orders/{number}` with the buyer token: the buyer's own orders, whole.
- `POST public/orders/track {phone, number}` with no token: the order without the street, directions or note,
  and the phone masked to its last three digits (`07** *** 456`). Limited per phone typed (`buyer-writes`), so guessing numbers runs into the limit.

## The dashboard

| Endpoint | Who |
| --- | --- |
| `GET shop-orders` (filters `shop_id`, `status`, `open`, `fulfilment`, `search`, `created_from`, `created_to`, and a dashboard card's window `moved` = `placed` / `handed_over` / `stopped` with `from` and `to`: [dashboard.md](dashboard.md); `waiting` = Placed count; `statuses` = how many of the same orders stand at each status, for `shop_id` when given and ignoring the other filters, for the phone's status tabs) | Kheengz (`view orders`) all; a vendor's people their shops' |
| `GET shop-orders/{id}`, `POST shop-orders/{id}/status {status, reason, rider_id \| rider_name + rider_phone}` | As above; moving is the shop's |
| `GET/POST vendors/{vendor}/riders`, `PUT/DELETE riders/{id}` | The vendor's people. A rider who carried an order is switched off, not deleted |
| `GET/PUT shops/{shop}/delivery {allows_pickup}` | The summary (places, how many delivered, the limit) and collection on or off. Off needs a place delivered to |
| `GET shops/{shop}/delivery-areas` (paged, `filter[search]`); `POST` one place's terms; `PUT .../{terms}`; `DELETE {ids[]}` | The shop's people. Buyers must still get something: a place delivered to, or collection |
| `GET delivery-areas` (`filter[parent_id]` a level, none for the countries; `filter[search]` every level, best match first; `filter[active]`), `GET delivery-areas/{id}` (with `child_level`) | Anyone signed in. Paged, each with its `label`, `ancestors` and `depth`; never read whole |
| `POST/PUT/DELETE delivery-areas` | `manage delivery areas`. A place never moves to another parent; one in use is switched off (with everything in it), not deleted |
| `POST shops/{shop}/delivery-area-requests {name, parent_id, note}`; `GET delivery-area-requests`; `POST .../{id}/add`, `.../{id}/decline` | A shop's people ask and see theirs; the Admin sees all and answers. Both sides are told in the bell |
| `GET public/delivery-areas?search=&page=` | Buyers at checkout: with nothing typed, the places shops deliver to; typed, any usable place, best match first, 20 a page |

The storefront's shop payload carries `delivery.allows_pickup` only: a shop's terms can be hundreds of places, so
the buyer learns the fee for their own place at checkout.

## Seeding

`UgandaPlacesSeeder` (in `DatabaseSeeder`) reads `database/data/uganda-places.csv.gz`: Uganda's register of
71,217 villages (region, district, county, sub-county, parish, village; from the national register used by SDS
and NICE), about 84,500 places. Names had their spaces collapsed, regions put in title case, duplicates within
a parent merged without case, and three "… ward ward" typos fixed. It inserts a level at a time in batches,
adds only what is missing (matched without case) and never renames or removes, so it may run on a live system;
about 12 seconds. Other countries are added by the Admin, or by a seeder of their own register.
`DemoShopSeeder` gives the demo shop terms on Uganda (UGX 20,000, by bus, payment first) and on the Kampala (same
day), Wakiso and Mukono (next day) districts with pay on delivery, and one rider.

## Tests

`tests/Feature/Orders/`: BuyerPhoneTest, CheckoutTest, OrderFulfilmentTest, DeliverySetupTest,
CleanupE2eOrdersTest. Paying online: `tests/Feature/Money/` ([payments.md](payments.md)).
