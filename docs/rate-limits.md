# Rate limits

How hard each caller may use the API. Code: `App\Support\BuyerRateLimits` (registered in
`AppServiceProvider`), copied from GiftNest's guest limits and renamed for buyers.

## Why per person, not per IP

Most buyers are on MTN or Airtel, which put many handsets behind one public address (carrier-grade
NAT); a market's or an office's Wi-Fi puts everyone behind one. A limit per IP treats them all as one
person, and a flash sale is exactly when it would trip, for everybody at once. So each limit is per
**person** where the request says who it is, and per IP only as a high ceiling against one machine
flooding the API.

"Who" is, in order: a phone number typed (`phone`, `payment_phone`), else an email typed, else the
order's `{reference}` in the route, else a code's `{token}`, else the IP.

## The limiters

| Name | For | Per person / reference | IP ceiling (per minute) |
| --- | --- | --- | --- |
| `shop-reads` | shop pages, products, search | none | 6,000 |
| `order-follow` | one order or payment being watched (the screen polls while a prompt waits) | 120 a minute per reference | 6,000 |
| `buyer-writes` | placing an order, paying, retrying, confirming a code | 10 a minute per person | 600 |
| `otp-codes` | sending a code by SMS (tracking an order, saving details): each costs an SMS | 3 a minute per number | 120 |

Signed-in routes: `throttle:240,1` per account; sign-in and reset: `throttle:20,1`; resending an email
code: `throttle:3,1`.

"Per person" is, in this order: the phone typed (`phone`, `payment_phone`), an email typed, the buyer token
(`X-Buyer-Token`, hashed; [orders.md](orders.md)), the order's reference or number, a code's token; the IP only
when the request names nobody. The buying routes (`routes/api.php`, "Buying") name their limiter per route:
delivery areas and quotes `shop-reads`; sending a code `otp-codes`; confirming it, placing, tracking by phone
and cancelling `buyer-writes`; reading the buyer and their orders `order-follow`. The storefront pages
themselves are served from the Next cache and still use `throttle:180,1`. Refusals are one plain sentence, never a
stack of headers: "The shop is very busy right now..." for the IP ceiling, "That was a lot of tries..."
for one person.
