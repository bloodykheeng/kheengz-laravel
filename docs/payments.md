# Payments, the shop ledger and payouts

Workspace decisions D12, D13, D14, D15, D22, D23, D28 and **D41** (read D41 first: it is the whole design in one
place). Kheengz collects every online payment in its own MarzPay and OlyCash accounts, keeps a signed ledger per
shop, pays each shop its balance, and hides a shop that owes too much for too long. The gateways' own APIs:
workspace `docs/marzpay.md` and `docs/olycash.md`.

## The pieces

| Table / class | What it holds or does |
| --- | --- |
| `payments` | One try at collecting money: an order's parts paid online (`purpose` Order) or what a shop owes (Debt). Our UUID `reference`, the gateway, method, phone, amount, the gateway's fee, status (Pending, Successful, Failed), the gateway's answers, and a refund when it was paid twice |
| `payouts` | Money sent to a shop: the destination copied as it was, amount, fee, status (Queued, Sent, Paid, Failed), tries |
| `shop_ledger_entries` | One signed line of a shop's money (`LedgerKind`). Only added, never changed. The balance is their sum |
| `shops.owing_since`, `debt_hidden_at`, `debt_warned_at` | Kept by `ShopDebt` |
| `shop_orders.paid_at`, `refund_due`, `refunded_at`, `refund_reference`, `refunded_by` | A part paid online, and what is owed back to its buyer |
| `config/payments.php` | Driver, limits, the hour to pay, fee rates and payout bands, the debt warning, OlyCash's account |
| `App\Payments\*` | The gateways behind three contracts: `PaymentGateway` (prompt, read a callback), `ChecksPaymentStatus` (ask when no callback came), `SendsPayouts`. `PaymentManager` picks one |
| `App\Services\PaymentService` | Starts a payment and is the **only** place its outcome is decided |
| `App\Services\ShopLedger`, `ShopOrderMoney`, `Fees` | Posting lines; what an order puts on the ledger; what each fee is |
| `App\Services\Payouts`, `App\Jobs\SendPayout` | Queuing, sending and settling payouts |
| `App\Services\ShopDebt` | Warning, hiding and showing a shop again |

## The driver

`PAYMENT_DRIVER=sandbox` (the default, and the tests): no money moves. The payment still records the wallet the
buyer chose, with `is_sandbox` set. The buyer's waiting screen shows **Approve** and **Decline**
(`POST public/orders/{number}/payments/{id}/sandbox`; for a shop paying what it owes,
`POST shops/{shop}/payments/{id}/sandbox`), an unanswered prompt approves itself after
`SANDBOX_AUTO_APPROVE_AFTER` seconds (`SimulateSandboxPayment`), and payouts are paid at once. A payment made live
never answers to the sandbox routes. `DemoShopSeeder` gives the demo shop a verified MTN number, so a sale paid
online on a laptop runs through to its payout. A payout that fails (three tries over about 2.5 hours) cannot be
played in the sandbox; the API test covers it.

`PAYMENT_DRIVER=live`: real prompts and payouts. Needs, in `.env`: `MARZPAY_API_KEY`, `MARZPAY_API_SECRET`,
`MARZPAY_WEBHOOK_SECRET` (signing switched on in MarzPay's dashboard), `OLYCASH_ID`, `OLYCASH_PASSWORD`,
`OLYCASH_PIN` (OlyCash payouts), `PAYMENT_CALLBACK_URL` (this API's public address) and the server's IP
whitelisted in MarzPay for payouts. The Admin switches each wallet and card on or off in Platform settings.

## Paying for an order

1. Checkout ([orders.md](orders.md)) writes the parts paid online as **Awaiting payment**, then
   `PaymentService::startForOrder` makes one payment for all of them and asks the gateway:
   - **MarzPay**: `POST /collect-money` with our UUID, `+256...`, `callback_url` = `/api/v1/webhooks/marzpay`.
     Card comes back with MarzPay's card page (`redirect_url`), which the buyer is sent to.
   - **OlyCash**: `POST /purchases/pay` (`fee_paid_by: payee`, so the buyer pays the price), with
     `/api/v1/webhooks/olycash/{payment}/{token}` as the result URL.
   A refusal fails the payment with the gateway's words, and the buyer may try again.
2. A new prompt for the same order **replaces** one still out (`REPLACED`), so the screen waits for one only.
3. The result arrives by callback, by a status check (`payments:expire-stale` asks the gateway before giving up
   after `PAYMENT_PENDING_TIMEOUT_MINUTES`), or from the sandbox. Each goes through `PaymentService::apply`,
   which re-reads the payment under `lockForUpdate`: one that is no longer Pending is left as it is, so a retried
   callback changes nothing.
4. **Successful**: the parts move Awaiting payment -> Placed (`OrderFulfilment`, as Automatic) and get `paid_at`
   and `placed_at`; each posts its money (below); the buyer gets a receipt by SMS and each shop hears of its
   order (`OrderNotices::paid`); then each shop is paid out.
5. **Paid with nothing left to pay** (paid twice, or the parts were cancelled while the prompt was out): the money
   is marked `is_duplicate`, nothing is applied, and the Admin is told in the bell and by SMS to send it back and
   record it (`POST payments/{id}/refund`).
6. A success reported after Kheengz failed the payment itself (`TIMED_OUT`, `REPLACED`) still lands: the money
   did move.
7. Unpaid an hour after the order, the parts are cancelled ([orders.md](orders.md), the clock).

## The webhooks

| Route | Trust |
| --- | --- |
| `POST webhooks/marzpay` | `X-MarzPay-Signature: t=<ts>,v1=<hex>`, HMAC-SHA256 of `"<ts>.<raw body>"` with `MARZPAY_WEBHOOK_SECRET`, compared with `hash_equals`, at most 5 minutes old. Anything else is 401. Our UUID in `transaction.reference` finds the payment or the payout. `charge` becomes the gateway fee |
| `POST webhooks/olycash/{payment}/{token}` | Unsigned, so the URL carries the payment's own 48-character token (404 when wrong) and the body's `purchase_id` must match ours (409 when not). `initiated` changes nothing |

Both answer 200 once the callback is genuine, so the gateway stops retrying.

## The shop ledger

One signed sum per shop: above zero Kheengz holds it for the shop, below zero the shop owes. What a shop owes
therefore comes out of its next online sale by itself.

| When | Lines |
| --- | --- |
| A part paid online lands | Sale + its total; Gateway fee - its share of the payment's fee (by part totals); Commission - (rate x items + the fixed fee); Service fee - |
| A part paid on delivery is Delivered or Collected | Commission owed -; Service fee - |
| A part is Cancelled or Returned | Commission returned + whatever commission and service fee it had posted; if it was paid online, Refund - its total and `refund_due` set |
| A payout is queued | Payout fee -; Payout - |
| A payout fails for good | Payout returned + amount and fee |
| A shop pays what it owes | Debt paid + |
| Kheengz puts a mistake right | Adjustment +/- with a note (`POST shops/{shop}/ledger/adjustments`, `manage payments`) |

**Fees** (`Fees`): commission on items only, never delivery, at the shop's `commission_bps` or the platform's,
plus `fixed_fee_per_order`; `service_fee_per_order`; the gateway's own `charge` when it gives one, else the
published rate (MarzPay Mobile Money 3%, card 5%, OlyCash 3%); payout fees by MarzPay's published Mobile Money
bands (1,000 / 1,500 / 2,800 / 5,000). MarzPay publishes bank transfers as 5,000 to 16,500 without the band
edges, so the bank bands in `config/payments.php` are ours until MarzPay's table is in hand.

## Payouts (`Payouts`, `SendPayout`)

- After a sale lands, the shop's **whole balance** goes out at once when its payout destination is **Verified**
  and the balance, less the payout fee, reaches the minimum (UGX 500 to Mobile Money, 2,500 to a bank). One
  payout per shop is in flight at a time. `blocker()` says in words what stops one.
- The fee and the payout are posted as it is **queued**, under a lock on the shop, so a balance never goes out
  twice.
- `SendPayout` **claims** the payout (Queued -> Sent, tries + 1) under a lock before calling the wallet, so it is
  sent at most once per try. Mobile Money goes from `PAYOUT_GATEWAY` (MarzPay `send-money` or OlyCash
  `money/pay`); banks always from MarzPay (`bank-transfer`), one at a time (`WithoutOverlapping`): MarzPay allows
  one pending bank transfer.
- OlyCash and the sandbox answer at once (Paid). MarzPay answers Sent, and its callback says Paid or failed.
- A refused or unreachable try waits and goes again (5, 30, 120 minutes). After the third, the payout is
  **Failed**, its money is posted back, and the vendor (bell) and the Admin (bell and SMS) are told. It goes
  out again with the next sale, or now when the Admin retries it (`POST payouts/{id}/retry`), which queues a new
  payout of the balance.
- A paid payout is told to the shop's people and by SMS to the shop's phone.

## What a shop owes (`ShopDebt`)

Looked at after every ledger line (once the transaction commits) and daily at 06:00 (`shops:check-debts`):

- `owing_since` is set when the balance goes below zero and cleared at zero or above.
- **Hidden** (`debt_hidden_at`) when it owes more than its amount limit, or has owed longer than its day limit
  (the shop's own `debt_limit_amount` / `debt_limit_days`, else the platform's 50,000 and 14 days). A hidden
  shop is not selling (`Shop::scopeSelling`, `isSelling`): its pages 404, its products leave every list and
  checkout refuses it. It stays hidden until it owes nothing.
- **Warned** once before that: past 80% of the amount limit or three days before the day limit.
- Each of the three (warned, hidden, back) is told in the bell, by SMS to the shop's phone, and audited.
- The vendor pays from the Money page: `POST shops/{shop}/pay-debt {gateway, phone}` prompts for what it owes
  (Mobile Money; Kheengz carries the fee). Under UGX 500, the least a gateway collects, the prompt is for 500 and
  the rest stays on the shop's balance. `GET shops/{shop}/money` gives the amount as `debt_to_pay`, and `can.own` /
  `can.manage` for which buttons to show.

## Refunds

A part **paid online** that the shop or Kheengz cancels, or that comes back, owes its buyer the whole part. The
buyer is told by SMS; the Admin by bell and SMS. The Admin sends it from the wallet the buyer paid into, then
records it on Refunds (`POST shop-orders/{id}/refund {refund_reference, refunded_at}`). Money that landed twice
for one order (`is_duplicate`) is refunded the same way from Payments (`POST payments/{id}/refund`). The gateway and payout fees stay
with the shop: they were really spent. The buyer cannot cancel a paid part on the site; they call the shop.

## Endpoints

| Endpoint | Who |
| --- | --- |
| `POST public/orders/{number}/pay {gateway, pay_phone}` | The buyer (token): pay what is still awaiting payment. The order offers only the wallets switched on (`pay_gateways`) |
| `POST public/orders/{number}/payments/{id}/sandbox {outcome}` | The buyer, sandbox only |
| `GET shops/{shop}/money`, `/ledger` (filters `search` on the note or the order's number, `kind`, `start_date`, `end_date`), `/payouts` (`search` on the reference or account, `status`) | The vendor's Owners, Kheengz (`view payments`). Never a vendor's Staff (D26) |
| `PUT shops/{shop}/payment-methods {accepts_mobile_money, accepts_card}`, `POST shops/{shop}/pay-debt` | The vendor's Owners |
| `GET money/overview`, `money/shops` (`search`, `owing`; paged like every list, `ShopBalanceResource`), `payments` (filters `status`, `gateway`, `purpose`, `method`, `refund_due`, `search`, dates), `payouts` (`search` on the reference, account or shop), `refunds` (`pending`, `search` on the order's number, buyer's name or phone, the refund's reference, the shop) | `view payments` (Admin, Staff) |
| `POST payments/{id}/refund`, `payouts/{id}/retry`, `shop-orders/{id}/refund`, `shops/{shop}/ledger/adjustments`, `shops/{shop}/payouts` | `manage payments` (Admin) |

Every `search` is a model scope built with `App\Support\Like` (`Payment`, `Payout`, `ShopOrder::scopeSearch`): what
was typed is text, never a pattern, and a phone typed the local way (`0772 123456`) finds the stored `256772123456`.
The orders list (`GET shop-orders`) shares `ShopOrder::scopeSearch` with refunds.

## Scheduled

| Command | When |
| --- | --- |
| `payments:expire-stale` | Every 5 minutes: asks the gateway, then fails prompts older than the timeout |
| `orders:follow-up` | Every 5 minutes: also cancels parts unpaid after the hour |
| `shops:check-debts` | Daily 06:00 business time |

## Tests

`tests/Feature/Money/`: OnlinePaymentTest (held back until paid, placed and paid out when it lands, applied once,
pay again and the late approval, unpaid after the hour, mixing ways, paid parts and refunds) and ShopMoneyTest
(commission owed, warning, hiding and paying debt, the day limit, a sale paying what is owed, payout tries and the
Admin's retry, MarzPay's signature, OlyCash's token, who sees what). External calls are faked with `Http::fake`.
