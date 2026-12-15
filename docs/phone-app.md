# The phone app for shops

`kheengz-mobile` (Expo) runs a vendor's whole business, offline first (workspace D45,
`docs/plan-mobile-app.md`). This file says what the API does for it; the app's own code is in its repository.

## Who may sign in to it

`POST v1/auth/login` takes an optional `app`. The phone app sends `app: "shops"`; the website sends nothing and is
unchanged.

- With `app: "shops"`, an account that belongs to no vendor (Kheengz's own Admin and Staff, a buyer) is refused
  **before a token is made**: `403`, `code: "role_not_on_app"`, and a message pointing to the website's sign-in. No
  token means nothing can download to the phone. A vendor's owner or staff member signs in as usual.
- The checks run in this order: credentials, account active, the app's audience, email confirmed. So an applicant
  who has not confirmed the email (always a vendor) is asked for the code as on the web.
- Any other value of `app` is a validation error.

Why: Letshego's and MRDRS's field apps downloaded a site's data for any account and refused it afterwards, with no
way back (coding notes `project-inbox/`, 14 Dec 2026).

Test: `tests/Feature/Api/AuthTest.php` ("lets only vendors' people into the shop app").

## The download (`SyncController`, `App\Support\SyncKinds`; copied from Letshego)

One registry drives one engine. Each kind is the person's own reach through the scope its list uses, in the shape its
screen reads, behind its list's check:

| Kind | Reach | Shape |
| --- | --- | --- |
| `shop_orders` | `ShopOrder::runBy` (the shops this person runs), never a part awaiting payment (D41); open ones and the last 90 days | `ShopOrderResource` with items, steps, shop, location, payment |
| `products` | the products of the shops this person runs (D49: to record a sale offline) | `SaleProductResource`: name, first photo, variants with unit, price, quantity breaks and free stock; every stock movement marks its product changed (`StockLedger::apply`), so the next sync resends it with its true free count, and Kheengz checks the stock again when a sale arrives |

Products, stock, riders and places join as the app reaches them (workspace `docs/plan-mobile-app.md` §4).

- `GET sync/changes?since=<server_time>`: the kinds this person may download and which changed since the cursor.
  Without `since` (a first download) it also sends `counts`. The server's time is taken before reading; the cursor is
  inclusive (whole seconds), harmless because the phone saves by id.
- `GET sync/{kind}?since=&after=&limit=`: up to 2,000 rows ordered by `(updated_at, id)`; `next` is the keyset cursor
  (`updated_at|id`, never `OFFSET`), null on the last page. Rows sharing one second split across pages without loss
  (tested). Index: `shop_orders (shop_id, updated_at, id)`.
- `GET sync/{kind}/ids`: every id still in reach; the phone forgets the rest and asks for missing ones with
  `GET sync/{kind}?ids[]=` (at most 500).
- An unknown kind is a 422; a kind not this person's is a 403.

## Moving an order from the phone (`POST shop-orders/{id}/status`)

The same endpoint as the website, with two optional fields for a step taken on the phone, maybe offline:

- `id`: the step's ULID, made on the phone when the button was pressed. **A step sent again is the same step**: the
  API answers 200 "Already saved: ... is Confirmed." with the order, and never moves it twice (checked before the
  move; two copies racing: the loser is answered with the winner's). An id that belongs to another order's step is
  a 409.
- `moved_at`: when it happened, UTC. Kept as the step's `moved_at`, **clamped, never refused**: not after now (a
  clock running ahead) and not before the order's last step. `created_at` is when it reached Kheengz; `device` is
  the app token's name ("Kheengz app on ...").
- A step the order no longer allows (the buyer cancelled, the 24 hours ran out, someone else moved it) is refused as
  on the web (422), in words a shop can act on: "The buyer marked it Cancelled (Bought elsewhere) before this reached
  Kheengz, so it cannot become Confirmed." The phone shows it on the order, with the order as Kheengz has it.
- The dashboard's figures, the orders list's `moved` window and the buyer's tracking page read `moved_at`, so a step
  counts when it happened, not when the phone found a network.

Tests: `tests/Feature/Orders/OrderFulfilmentTest.php` ("download its shops' orders", "same second across pages",
"a move made offline once").

## Sales the shop records itself (`POST shops/{shop}/recorded-orders`, D49)

A walk-in, or an order taken by phone call or WhatsApp, recorded on the phone, maybe offline
(`App\Services\RecordedOrders`). Written as an order like any other (one shop order), with `orders.channel` saying how
it came and `recorded_by`, `recorded_at` (the phone's time, clamped to now) and `recorded_device`; `created_at` is when
it reached Kheengz. Who: the shop's people (`can:fulfil,shop`).

- **The id is the phone's** (`id`, kept as `checkout_id`): the same sale sent again answers 200 "Already saved" with
  the order; another shop's id is a 409.
- **Walk-in:** paid `Cash` or `Mobile Money to the shop` (never on delivery); handed over at once (status Collected),
  the stock held and sold in one go; name and phone optional ("Walk-in buyer"); no commission, no service fee.
- **Phone call / WhatsApp:** name and phone required; `fulfilment` Delivery (with `delivery_fee`, `street`,
  `directions`) or Collect; paid on delivery, or already in cash or Mobile Money to the shop (`paid_at` set); starts
  Confirmed with the stock held, then moves on like any order; the buyer gets an SMS with the number and the tracking
  link. When handed over, the commission is owed (`Commission owed`), never the service fee.
- **Lines:** `variant_id` (the shop's own), `quantity`, and `unit_price` when the shop sold at its own price (the
  listed price, with its quantity breaks, otherwise).
- **Short of stock** on arrival (sold online meanwhile): 422 on `lines`, "Kheengz has only N of something in this
  sale. Count your stock (Stock), then send the sale again."; D37 (never below zero) stands.
- The money rule lives in `ShopOrderMoney::moved`: paid into the shop's hands (`PaymentMethod::isCollectedByShop`),
  the commission is owed when `OrderChannel::chargesCommission`, the service fee only for the marketplace.
- `PaymentMethod::marketplace()` is all a buyer may choose at checkout; `Cash` and `Mobile Money to the shop` are for
  recorded sales only.

Tests: `tests/Feature/Orders/RecordedOrdersTest.php`.

## Stock changes and photos from the phone

- **Stock** (`POST products/{product}/stock`, the same endpoint as the website): optional `id` (the change's ULID made on
  the phone) and `recorded_at`. A repeat answers 200 "Already saved." with the stock card, never moving stock twice; an id
  from another product is a 409. The movement keeps `recorded_at` (clamped to now) and `device`; `created_at` is when it
  reached Kheengz. A move keeps the phone's id on its "Moved out" half. A count sets the shelf figure when it arrives.
- **Photos** (`POST products/{product}/photos`): the phone sends one photo at a time with `id`; the photo keeps that id,
  and the same photo sent again answers 200 "Already saved." (never a second copy). Re-encoded to WebP as always.
- **What the phone gets for each product** (`SaleProductResource`): every photo (`id`, `url`, `thumb_url`; files fetched
  when shown), the shop's `locations`, and per kind `on_hand`, `low_stock_at` and `levels` (each place's on hand and
  held), besides price, breaks and free stock.

Tests: `tests/Feature/Orders/RecordedOrdersTest.php` ("a stock change made on the phone once"),
`tests/Feature/Catalogue/ProductPhotoTest.php` ("a photo sent from the phone once").

## Products made and changed on the phone (D51)

- **New** (`POST shops/{shop}/products`, the website's endpoint): optional `id`, the product's ULID made on the phone
  (`ProductCatalogue::save(..., $newId)`). A repeat answers 200 "Already saved." with the product; an id of another
  shop's product is a 409. **Changes** (`PUT products/{product}`) are sent whole; kinds made on the phone carry no id
  and are matched by their option values, so an edit made offline before the product arrived lands on the same kinds.
  Put on sale, hide, delete a draft, remove a photo and the photo order use the website's endpoints, sent in order.
- **The form's lists** (`GET app/catalogue`, `PhoneCatalogueController`, for people who run a shop, else 403): the
  active categories with their path ("Household › Kitchen › Basins") and their own details (`id`, `is_required`; the
  phone adds the parents' as `Category::effectiveAttributes` does), every detail with its choices, the active units,
  and the person's shops with their active sections and places. Small (hundreds of rows) and sent whole, since the
  phone cannot ask for a tree level offline; the phone downloads it again every 6 hours and when the form opens.
- **What the phone gets for each product** also carries what the form edits: `category` (`id`, `name`),
  `description`, `collect_only`, `blocked_reason`, `published_at`, `section_ids`, `attributes`, `options`, and per kind
  `option_values`, `sku`, `barcode`, `unit_id`, `compare_at_price`, `weight_grams`, `is_active`.

Tests: `tests/Feature/Catalogue/PhoneProductsTest.php`.

## What the phone keeps

Open orders and the last 90 days of the rest (`SyncKinds::KEEP_DAYS`); `sync/shop_orders/ids` lists the same window,
so the phone forgets older ones, which open from Kheengz when asked.

## Still to come (plan §4)

- Products, stock, riders, places and the shop's settings as kinds; records made on the phone (orders a shop takes
  itself, counter sales, products) with phone-made ids, `created_at` as the phone sent it, `edited_at` and `synced_at`.
- A token that stops matching (removed from the vendor's team) answers `role_not_on_app` on the next sync.
- Reverb telling the phone "your shop changed".