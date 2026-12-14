# Storefront

What buyers see, and how a vendor shapes their shop's look and homepage (workspace decisions D19, D32, D38;
plan: `docs/plan-shop-identity-and-marketing.md`, `docs/plan-data-model.md` §10 step 4).
How the web app draws it: `kheengz-nextjs/docs/storefront.md`.

## On sale: one rule, in one place

`Product::scopeOnSale` decides what a buyer can ever see. A product shows only when all of these hold:

- it is **Active**;
- it is not taken down by Kheengz (`blocked_at` is empty);
- its shop is **Active**;
- its shop's vendor is **Approved**;
- its shop is not **hidden for what it owes** (`debt_hidden_at`, D14, D28; [payments.md](payments.md)).

`Product::scopeOnSale` reads the shop through `Shop::scopeSelling`, so the rule lives once. `Shop::scopeSelling` and
`Shop::isSelling` are the shop-level twins. Every public endpoint and the vendor's preview build from
`App\Services\Storefront`, so what a vendor previews is exactly what buyers get.

## A shop's look

| Field | What | Default |
| --- | --- | --- |
| `brand_primary` | main colour: prices, links, buttons (white text on it) | the shop type's palette |
| `brand_accent` | accent: badges, highlights | the shop type's palette |
| `font_pair` | `FontPair`: Modern, Classic, Friendly, Bold | Modern |
| `corner_style` | `CornerStyle`: Rounded, Soft, Square | Rounded |
| `logo_path` | WebP, up to 512 px, at least 200 px | none (the shop's initials) |
| `banner_path` | WebP, up to 1920 px wide | none (the main colour) |
| `tagline` | up to 120 characters | none |

`Shop::look()` resolves these into what the storefront draws; an empty field falls back to
`ShopType::defaultPalette()` and the defaults above.

The palettes:

| Shop type | Main | Accent |
| --- | --- | --- |
| Household & home, General | #0E5E45 | #D9A21B |
| Electronics & phones | #2348D8 | #F7C531 |
| Fashion & beauty | #B0175E | #0F5C63 |
| Hardware & building | #334155 | #EA580C |
| Groceries & fresh produce | #2E7D32 | #E53935 |

**Colours buyers can read.** The main colour is text on white and the background of white button text, so
`App\Support\Contrast` refuses one below WCAG's 4.5 to 1 against white. The message gives the ratio and asks
for a darker shade. The accent is never text on white, so it is not checked; the storefront picks black or
white text on it, whichever reads better. All the default palettes' main colours are 5.1 to 1 or more.

Logos, banners and block pictures go through `ProductImage`, like product photos: they are re-encoded to WebP
and every byte of metadata (a phone's GPS position) is dropped.

## The homepage: blocks of fixed kinds

A shop's homepage is a list of `ShopHomeSection` blocks, in the vendor's order (`HasSortOrder` within the shop,
Up and Down), at most 12. The kinds are a fixed list in code (`HomeSectionKind`), so a vendor arranges and
fills blocks but never adds code or scripts.

| Kind | Fields | Rule |
| --- | --- | --- |
| Hero | title, body, picture (or the banner) | one per page |
| Shop sections | title | lists the shop's active sections |
| Products | title, source: Newest, one Section, or Chosen products (up to 12) | a Section source needs the section; Chosen needs the products |
| Promo banner | title, body, picture, a section to link to, an end time | needs a title; disappears when it ends |
| Our story | title, body, picture | needs the text |
| Visit us | title | the shop's locations and opening hours; one per page |
| WhatsApp | none | a floating button to the shop's phone; one per page |
| Questions | title, up to 12 questions and answers | needs at least one |

A new shop starts with Hero, "Shop by section", "New in" (Newest) and "Visit us" (`ShopHomepage::ensureDefaults`,
called when the shop is made). A block can be turned off without being removed. A block keeps its kind; to change
the kind, the vendor removes the block and adds another. On the storefront a block with nothing to show is left
out: a Products row with no product on sale, a promo that has ended, Questions with none.

Only a Chosen row keeps its list of products. Changing the source drops the picks, so no stale list waits behind
another source. A chosen product must be in the same shop; deleting a draft product takes it out of any row.

## Endpoints

Signed in, by whoever runs the shop while its catalogue may change (`ShopPolicy::manageCatalogue`: any status
but Rejected or Closed, so a shop under review can be dressed); read by whoever may see the shop:

| Method | Path | |
| --- | --- | --- |
| GET | `shops/{shop}/look` | look, what was chosen, the type's defaults, the blocks |
| PUT | `shops/{shop}/look` | multipart (POST with `_method=PUT`) when a logo or banner comes with it; `remove_logo`, `remove_banner` |
| GET | `shops/{shop}/storefront` | the vendor's preview: the shop's page as buyers will see it, open or not |
| GET, POST | `shops/{shop}/home-sections` | list, add |
| PUT, DELETE | `shops/{shop}/home-sections/{id}` | only what changes: a field left out keeps its value (turning a block off sends only `is_active`); image as with the look |
| POST | `shops/{shop}/home-sections/{id}/move` | `direction`: up or down |

Every change is audited (`shop_look_updated`, `shop_home_section_*`).

Public, no account, `throttle:180,1` per address (the Next server caches these pages, so most reads never reach
the API):

| Path | Returns |
| --- | --- |
| `public/home` | top categories with counts, the 12 newest products, up to 12 shops selling |
| `public/categories` | top categories with counts |
| `public/categories/{slug}/products` | the category (path, parent, children), its filters, a page of products |
| `public/search?q=` | products whose name, shop or category matches; at least 2 letters |
| `public/shops/{slug}` | an open shop's page: look, sections with counts, locations, resolved blocks |
| `public/shops/{slug}/products` | its products; `section=<slug>`, `q=` |
| `public/shops/{slug}/products/{slug}` | a product page |

Lists take `sort` (`newest`, `price_asc`, `price_desc`, `name`) and `page`, 24 to a page. A shop that is not
selling, a product not on sale and an unknown slug are all a plain 404, so nothing tells a visitor that a draft or
a suspended shop exists.

### Filters

A category page offers its List attributes (its own and its ancestors', D32) as filters:
`filter[<attribute id>]=<option id>,<option id>`. A product matches a choice through its details, or through one of
its option values tied to that choice ("Red" as a variant counts as Colour: Red). Several choices of one attribute
widen; different attributes narrow. Each choice shows how many products it would give within the other chosen
filters, and a choice with none is left out. Anything in the address that is not one of the category's filters is
ignored.

### Search

What a buyer types is text, never a pattern: `App\Support\Like` escapes `%` and `_` and writes the escape
character into the query, since MySQL and SQLite disagree on a default. "100%" finds "100% Cotton Towel".

## What a buyer is told about stock

A product card says only whether any of it is in stock. A product page tells each variant's state, never the
count unless it is low:

| State | When | `left` |
| --- | --- | --- |
| In stock | not counted (made to order), or above its low-stock line | none |
| Few left | at or under its low-stock line | how many |
| Sold out | nothing free over the shop's locations | 0 |

"Free" is on hand minus held, summed over the shop's locations (docs/stock.md).

## Fresh after a change

The web app caches storefront pages until it is told they changed (kheengz-nextjs `docs/storefront.md`, "Fresh
after a change"). Every model buyers see uses `App\Models\Concerns\RefreshesStorefront` and says which shop it
belongs to (`storefrontShopId()`; a variant through its product, a stock level through its location). Saving or
deleting one queues `App\Jobs\RefreshStorefront`, which posts the tags to the web app:

| What changed | Tags sent |
| --- | --- |
| Anything of one shop: the shop, its look, blocks, sections, locations, products, variants, prices, photos, stock | `market`, `shop:<slug>` (and the old slug after a rename, the last one of a deleted shop) |
| Something every shop's pages show: a category, attribute, option, unit, or a vendor (its status hides its shops) | `storefront` |

- **After commit** (`afterCommit()`): the web app never reads back the data from before the change.
- **Once per shop while one waits** (`ShouldBeUniqueUntilProcessing`): a product saved with its variants, prices,
  options and photos is one call, not twenty.
- **Three tries** (10 s, then 60 s apart); if all fail, the page catches up on its timed refresh (15 minutes).
- **Nothing is sent without a web app** (`STOREFRONT_REVALIDATE_URL` empty, as in the tests).

`.env`: `STOREFRONT_REVALIDATE_URL` (the web app's `/api/revalidate`) and `STOREFRONT_REVALIDATE_SECRET` (the web
app's `REVALIDATE_SECRET`, 32 characters or more). A new model tied to a shop, product or vendor fails
`RefreshStorefrontTest` until it uses the trait or is named there with the reason buyers never see it.

## A demo shop

`php artisan db:seed --class=DemoShopSeeder` (local machines only; it refuses on production) opens Home Nest Demo at
`/shop/demo`: eight products with photos, colours, price breaks for 12 or more, and stock (one low, one sold out). It
goes through the same services as the dashboard. Its owner signs in as `demo-vendor@kheengz.com` with the seeded
password. Run again, it changes nothing.

## Tests

`tests/Feature/Storefront/ShopLookTest.php`, `StorefrontTest.php` and `RefreshStorefrontTest.php`; the defaults on a
new shop in `tests/Feature/Vendors/ShopTest.php`.
