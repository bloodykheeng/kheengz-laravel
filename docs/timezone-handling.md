# Timezone handling

Adopted from Alpha (`alpha-fund-laravel/docs/timezone-handling.md`), which took it from NICE. Read that
document for the full reasoning; these are the rules as they apply in Kheengz (copied from GiftNest).

1. **Store in UTC.** `config('app.timezone')` is `UTC` and stays `UTC`.
2. **The wire is UTC.** The API returns datetimes as ISO 8601 with a `Z`; the frontend sends
   `date.toISOString()`. Never send an offset such as `+03:00`: Eloquent keeps the wall-clock time and drops
   the offset, three hours wrong.
3. **One business timezone defines "a day"**: `config('app.business_timezone')` (`BUSINESS_TIMEZONE`, default
   `Africa/Kampala`), read only through `App\Support\BusinessDate`. Charts, statements and date filters use it.
4. **The viewer's timezone is for display only.**
5. **The MySQL session is pinned to UTC** (`'timezone' => env('DB_TIMEZONE', '+00:00')` on `mysql` and
   `mariadb` in `config/database.php`). `APP_TIMEZONE=UTC` alone is not enough: `TIMESTAMP` columns (every
   `timestamps()`) are converted through the session's zone, which otherwise is the database server's, so a
   server in Kampala would store and read three hours off. Check: `select @@session.time_zone` gives `+00:00`
   (coding-notes `ai-agents/dates-and-timezones-with-an-ai-agent.md`, trap 7).

## In code

- **No `date` columns.** Every date is `dateTime`. Money moments (an order's `placed_at`, a payout's `paid_at`, when
  those modules land) use the `App\Casts\Moment` cast: an instant is stored exactly, a bare
  `Y-m-d` becomes the first moment of that business day.
- **Filters** use `BusinessDate::rangeStartUtc()` / `rangeEndUtc()`: a bare day is the whole business day, an
  instant from a date-and-time picker is exact. Never `whereDate()`, which compares the UTC date.
- **Day buckets** (the 30-day charts) group by the business timezone: `BusinessDate::timezone()`, never a
  zone written in code.
- **Tests** pin the clock as a UTC instant: `Carbon::setTestNow(Carbon::parse('…', 'Africa/Kampala')->utc())`.

## The business zone, told to the web and the phone app (17 Dec 2026)

`BUSINESS_TIMEZONE` (config `app.business_timezone`) is the one copy. `auth/login`, `auth/email/verify`,
`auth/profile` and `auth/check-app-status` all carry `business_timezone`. The website sets its business clock from
the profile before the dashboard renders (`kheengz-nextjs/lib/format.ts` `setBusinessTimezone`, called in
`contexts/AuthContext.tsx`); the phone app keeps it in secure storage for offline starts and works out Home's today,
week, month and year on it (`kheengz-mobile/src/lib/period.ts`, `src/ctx.tsx`). Neither writes a zone or an offset in
its own code; a missing or unknown zone falls back to the device's own clock, never a fixed `+3`. Why: MRDRS's note of
16 Dec 2026 (coding-notes `project-inbox/kheengz/done/`): both apps had `"Africa/Kampala"` written in, the phone a
fixed UTC+3 fallback, and a shop in Kigali (UTC+2) would have needed a new app build. Held by `AuthTest` ("tells the
web and the phone app the business zone"). The day shops run on different zones, the zone moves onto the vendor or
shop and these answers send that one (D55); the apps need no change.

## Day bounds

A business day is `[startOfDayUtc, endOfDayUtc]`, the end being its last whole second (`23:59:59` Kampala, bound to
MySQL as `20:59:59` UTC). That is exact because **every date and time column keeps whole seconds** (no
`DATETIME(6)`; the `Moment` cast and Eloquent's timestamps write `Y-m-d H:i:s`), so `<= 23:59:59` and
`< next day 00:00:00` select the same rows, and a write never passes a fraction that MySQL would round into the next
day. The website's period picker sends its last moment the same inclusive way (`endOf("day")`). Held by
`tests/Feature/BusinessDayBoundsTest.php`: a migration declaring fractional precision fails on both databases, a
fractional column fails on MySQL (`information_schema`), and a moment written at 23:59:59.6 must stay in its day. If
a column ever needs fractions, change the day bounds to half-open (`>= start` and `< the next day's start`) in the
same change, everywhere `endOfDayUtc`, `rangeEndUtc` and `ReportScope::range()` are used, and the website's picker
with them.
