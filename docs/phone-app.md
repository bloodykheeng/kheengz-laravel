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
| `shop_orders` | `ShopOrder::runBy` (the shops this person runs), never a part awaiting payment (D41) | `ShopOrderResource` with items, steps, shop, location, payment |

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

## Still to come (plan §4)

- Products, stock, riders, places and the shop's settings as kinds; records made on the phone (orders a shop takes
  itself, counter sales, products) with phone-made ids, `created_at` as the phone sent it, `edited_at` and `synced_at`.
- A token that stops matching (removed from the vendor's team) answers `role_not_on_app` on the next sync.
- Reverb telling the phone "your shop changed".