# The dashboard's home

Workspace decision D44. What the home page counts for a period and a shop, how, and the lists its cards open. Built
after Letshego's dashboards (`letshego-laravel/app/Support/ReportScope.php`, `DashboardController`), the newest
foundation, and the coding notes' "Reports and dashboards" (`ai-agents/build-laravel-nextjs-app-with-an-ai-agent.md`
§12). The web side: `kheengz-nextjs/docs/dashboard-patterns.md` §28.

## The scope (`App\Support\ReportScope`)

- **Period:** `from` / `to` as bare days (`2026-12-01`: the business's days, BUSINESS_TIMEZONE, turned into UTC
  bounds here) or as UTC instants (`2026-12-01T21:00:00Z`: a picker's first and last moments on the person's own
  clock, used exactly). Left out: this month so far. At most 366 days.
- **Shop:** `shop_id`, optional. Reach is the lists' own: Kheengz (`view orders`) counts every shop or the one asked
  for; a vendor's people (`run shops`) the shops they run, or one of them ("That shop is not one you run."); anyone
  else is refused (403).
- **Against before:** `previous()` is the same number of days just before (a picked window: the same length to the
  second).
- **Trend buckets:** days up to 31 days, weeks up to 183, months beyond. SQL groups by the business day
  (`daySql`, on MySQL and SQLite alike, since the suite runs on both); PHP rolls days into weeks or months.

## `GET dashboard/overview`

| Part | What it counts |
| --- | --- |
| `figures.orders`, `ordered_value`, `average_order` | Shop orders **placed** in the period (`placed_at`: the shop was told; an order paid online counts once its payment lands), their `total` (items and delivery), and the average |
| `figures.handed_over`, `handed_over_value` | Shop orders **delivered or collected** in the period (by the step's time in `shop_order_status_changes`), whenever ordered |
| `figures.stopped` | Shop orders **cancelled or returned** in the period, by the step's time |
| `figures.commission` | Kheengz's commission on the shops' ledgers in the period: `Commission` + `Commission owed` − `Commission returned` |
| `trend` | Orders placed and their value per bucket, every bucket listed (zeros included) |
| `statuses` | Where the period's orders are now, by status |
| `payment_methods` | The period's orders by how they are paid: count and value |
| `top_shops` | The five shops with the most value ordered; null when the figures cover one shop |
| `top_products` | The five products with the most value ordered (`order_items.line_total`) |
| `attention` | What needs someone **now**, whatever the period, in reach and the shop chosen: orders waiting to be confirmed; for `view payments` refunds to send (with the amount), failed payouts not retried, shops owing; for a vendor's people their shops owing; for `view vendors` vendors and shops waiting for review; for `manage catalogue` category requests; for `manage delivery areas` place requests. Each with the list that holds it |

Each figure comes with `previous`, the same figure for the days just before.

## Every figure opens the rows it counted

`ShopOrder::scopeMovedWithin($move, $from, $to)` is the one definition of "moved in the period" (`placed`,
`handed_over`, `stopped`). The dashboard counts with it, and the orders list filters with it:
`GET shop-orders?filter[moved]=placed&filter[from]=...&filter[to]=...&filter[shop_id]=...`, `from` and `to` in the
same two forms as the scope (`ReportScope::rangeOf`). So a card's arrow opens exactly the orders it counted.
`tests/Feature/DashboardTest.php` checks the two agree for each move.

## Tests

`tests/Feature/DashboardTest.php`: the figures, the days before, the trend, the top product and shop, each card's
list counting the same rows, the period checks, a vendor's reach, a stranger refused, and the attention list.
