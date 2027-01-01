# Admin API (`/api/admin/...`)

Requires `is_platform_admin`. The demo admin can only read (FR-ID-3): a request other than `GET`,
`HEAD` or `OPTIONS` gets `403 DEMO_READ_ONLY` and changes nothing, before the record is looked up or
the input validated (`RestrictDemoAccount`, [README.md](README.md) §Demo logins). A guest gets `401`
and a non-admin `403 FORBIDDEN`, the demo customer and seller too. Reads cover all stores. For the
demo admin, details of real people are hidden, and `q` never matches them (data-model.md §Hidden
personal data).

An account becomes an admin with `php artisan admin:grant {email}`. It shows the account's id, name and
email and asks before saving; declining, or `--no-interaction`, saves nothing. It refuses an unknown
email, a demo account or seeded person (`is_demo`) and an unconfirmed email, because anyone can
register any address.

## Stores

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/admin/stores` | `?status=&q=&sort=&page=&per_page=` (below) | `AdminStore[]`, paginated, with `meta.counts` | `422` | US-STORE-02 AC1 |
| `GET /api/admin/stores/{id}` | — | `AdminStoreDetails` | `404` | §4.4, OQ-8 |
| `POST /api/admin/stores/{id}/approve` | `{ updated_at }` (as read) | `AdminStoreDetails` (`active`); only for a `pending` store | `404`, `422`, `409 ILLEGAL_TRANSITION`, `409 STORE_CHANGED` | US-STORE-02 |
| `POST /api/admin/stores/{id}/reject` | `{ reason (required, ≤ 1000), updated_at }` | `AdminStoreDetails` (`rejected`) | `404`, `422`, `409` (also `STORE_CHANGED`) | US-STORE-02 |
| `POST /api/admin/stores/{id}/suspend` | `{ reason }` (required string, ≤ 1000) | `AdminStoreDetails` (`suspended`) | `404`, `422`, `409 ILLEGAL_TRANSITION` | US-STORE-04 |
| `POST /api/admin/stores/{id}/reactivate` | — | `AdminStoreDetails` (`active`) | `404`, `409 ILLEGAL_TRANSITION` | US-STORE-04 |

Every endpoint above also answers `401 UNAUTHENTICATED` to a guest and `403 FORBIDDEN` to anyone who
is not a platform admin. The `POST`s answer `403 DEMO_READ_ONLY` to the demo admin, which can read
both `GET`s. An `{id}` that names no store is `404 NOT_FOUND`.

`AdminStoreDetails` includes `updated_at`; send it back unchanged with approve and reject. A decision
answers with the same shape as `GET /api/admin/stores/{id}`, so the page needs no second request.

### Suspending and reactivating

Only an `active` store can be suspended and only a `suspended` one reactivated; anything else is
`409 ILLEGAL_TRANSITION`: a waiting store is approved, never reactivated, and a suspended one is
reactivated, never approved. Suspending and reactivating take no `updated_at` and send no email.
Both refresh the store's public pages, the home page and the store directory.

A suspended store can't sell: its pages and checkout answer `404 STORE_UNAVAILABLE`, its products
leave search, featured and the directory, carts are kept, and its seller can't change anything except
fulfillment (`403 STORE_NOT_WRITABLE`).

**Unpaid orders.** After the suspension is saved, one queued job per order that waits for payment
closes its payment page, then ends the order (`expired`, `STORE_SUSPENDED`) and frees its stock. The
answer doesn't wait for it, and paid orders are left alone.

- A payment that reaches Stripe before the page is closed counts: the order is confirmed.
- Only a Stripe failure is tried again (5 tries, waits of 10, 30, 60 and 120 s). An order that was
  paid, cancelled or ended meanwhile is left as it is.
- A job finishes even if the store was reactivated in between, so no order keeps a closed page.
- If a job is lost, the page closes by itself after 31 minutes and the order ends as any unpaid order.

### Store list

An empty parameter counts as not sent.

| Parameter | Values | Default |
|---|---|---|
| `status` | `pending`, `active`, `rejected`, `suspended` | none: every status |
| `q` | text, at most 100 characters once trimmed | none: no search |
| `sort` | `name`, `name-desc`, `change`, `change-desc` | see **Order** |
| `page` | integer ≥ 1 | `1` |
| `per_page` | integer 1 to 50 | `20` |

Any other value answers `422 VALIDATION_FAILED` on that field.

**Order.** A `sort`, when sent, decides. `name` and `name-desc` are A to Z and Z to A in the
database's collation. `change` is by `last_change.at`, oldest first, and `change-desc` newest first;
a store without history comes last in both. Without `sort`, `status=pending` lists the oldest
`submitted_at` first (the review queue) and everything else is A to Z. Stores that tie are listed by
`id`, lowest first, so pages are stable.

**Search.** `q` matches any part of the store's name, its web address (`slug`) or its owner's name,
ignoring case. `%`, `_` and `\` are ordinary characters. For the demo admin an owner's name matches
only when the owner is `is_demo`; name and address match every store.

**Answer.** `{ data: AdminStore[], links, meta }`, the usual paginator (`meta.current_page`,
`meta.last_page`, `meta.per_page`, `meta.total`, …). A page past the last one has an empty `data`.
`meta.counts` is `{ all, pending, active, rejected, suspended }` (integers): how many stores of each
status match `q`, and `all` their sum. `status`, `page` and `per_page` don't change the counts. They
use the same search as the list, so a count can't reveal a hidden name.

### `AdminStore`

No email is ever in the list.

| Field | Type | Content |
|---|---|---|
| `id` | integer | |
| `slug` | string | The web address |
| `name` | string | |
| `description` | string \| null | |
| `logo` | `{ urls: { "128": string, "512": string } }` \| null | As on `StoreCard`; `null` without a logo, never a stand-in |
| `initials` | string | Up to two upper-case letters from the name |
| `theme` | object | As on `StoreCard`: `primary_color` and `font` once picked (sample stores hold more keys), `{}` otherwise |
| `status` | `pending` \| `active` \| `rejected` \| `suspended` | |
| `submitted_at` | string (ISO-8601) | When the store was last sent for review |
| `owner_name` | string | Hidden for the demo admin when the owner is a real person (`O••• K•••`) |
| `sent_again` | boolean | The history has a rejection before the latest submission |
| `last_change` | `{ from, to, at }` \| null | The newest history entry, `null` when there is none. `from` is a status or `null` (the store was opened), `to` a status, `at` ISO-8601 |

`from` and `to` together name the change: `null → pending` submitted, `rejected → pending`
resubmitted, `pending → active` approved, `pending → rejected` rejected, `active → suspended`
suspended, `suspended → active` reactivated.

### `AdminStoreDetails`

Every field of `AdminStore`, and:

| Field | Type | Content |
|---|---|---|
| `owner` | `{ id: integer, name: string, email: string, is_hidden: boolean }` | `is_hidden` is `true` when `name` and `email` are hidden from this viewer (`o•••@•••`) |
| `updated_at` | string (ISO-8601) | Send back with approve and reject |
| `rejection_reason` | string \| null | Set while the store is rejected or resubmitted, cleared when it is approved |
| `ever_approved` | boolean | The history ever moved the store to `active` |
| `counts` | `{ products, orders, subscribers }` (integers) | All of the store's products and all of its orders, whatever their status, and its active newsletter subscribers (`unsubscribed_at IS NULL`) |
| `history` | `{ id, from, to, reason, at, actor }[]` | Newest first. `id` integer; `from`, `to`, `at` as in `last_change`; `reason` string \| null |
| `history[].actor` | `{ kind: "vendor" \| "admin" \| "system", name: string \| null }` | `name` is `null` for `system` and when the account no longer exists. Real people's names are hidden from the demo admin |
| `balance` | `{ available_cents, pending_cents, paid_out_cents }` (integers) | `available_cents` may be negative (data-model.md §VendorLedgerEntry); `paid_out_cents` is the sum of the store's payouts |
| `window_photos` | `ProductImage[]` | The first photo of up to three `active` products that have one, newest product first; `[]` when there are none |

`ProductImage` = `{ id, key, urls: { "400", "800", "1600" }, width, height, alt_text, sort_order }`;
`alt_text` is a string or `null`.

## Vendor payouts

Payouts are records of money paid to a vendor outside the platform; nothing is sent through Stripe
(FR-010, research R21). A suspended store can be paid out. The vendor can read `reference` and `note`.
A payout can't be changed or deleted. For the demo admin, `reference`, `note` and the names of real
people are hidden (data-model.md §Hidden personal data).

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/admin/store-balances` | — | `AdminStoreBalance[]`, not paginated, with `meta.totals` | — | FR-010 |
| `POST /api/admin/stores/{id}/payouts` | `{ amount_cents, paid_out_cents_seen, reference?, note? }` (below) | `201 AdminPayout` (and its `payout_debit` entry) | `404`, `422`, `409 PAYOUTS_CHANGED`, `422 INSUFFICIENT_BALANCE`, `403 DEMO_READ_ONLY` | FR-010, US-STORE-07 |
| `GET /api/admin/payouts` | `?store=&page=&per_page=` (below) | `AdminPayout[]`, paginated, with `meta.filter_store` | `422` | FR-010 |

Every endpoint above also answers `401 UNAUTHENTICATED` to a guest, `403 FORBIDDEN` to anyone who is
not a platform admin and `429 TOO_MANY_REQUESTS`. The demo admin reads both `GET`s; the `POST`
answers `403 DEMO_READ_ONLY`.

One store's balance has no endpoint of its own: it is `balance` on `AdminStoreDetails`.

### Store balances

`GET /api/admin/store-balances` takes no parameters and answers
`{ data: AdminStoreBalance[], meta: { totals } }`, without `links`. It lists every store with at least
one ledger entry, whatever its status: highest `available_cents` first, then by name in the
database's collation, then by `id`, lowest first. Without such a store, `data` is `[]` and every
total `0`. The number of queries doesn't grow with the number of stores.

**`AdminStoreBalance`**

| Field | Type | Content |
|---|---|---|
| `store` | `AdminOrderStore` (§Order list) and `{ status }` | `status` as on `AdminStore` |
| `owner_name` | string | Hidden from the demo admin when the owner is a real person |
| `available_cents` | integer | The sum of the store's ledger entries whose `available_at` is now or past. May be negative |
| `pending_cents` | integer | The sum of the entries still on hold |
| `paid_out_cents` | integer | The sum of the store's payouts; `0` without one. Send it back as `paid_out_cents_seen` when recording a payout |
| `last_payout_at` | string \| null | The `paid_at` of the store's newest payout; `null` without one |

`meta.totals`, added up from the same rows:

| Field | Type | Content |
|---|---|---|
| `ready_to_pay_out_cents` | integer | The sum of the `available_cents` above zero only: one store's debt is never taken from another store's money |
| `payable_store_count` | integer | The number of stores with `available_cents` above zero |
| `pending_cents` | integer | The sum of `pending_cents` over all rows |
| `paid_out_cents` | integer | The sum of `paid_out_cents` over all rows |

### Payout list

`GET /api/admin/payouts`. An empty parameter counts as not sent.

| Parameter | Values | Default |
|---|---|---|
| `store` | a store's web address (`slug`), at most 100 characters; one that no store has matches no payout | none: every store |
| `page` | integer ≥ 1 | `1` |
| `per_page` | integer 1 to 50 | `20` |

Any other value answers `422 VALIDATION_FAILED` on that field.

**Order.** Newest first (`paid_at`, then `id`, highest first).

**Answer.** `{ data: AdminPayout[], links, meta }`, the usual paginator. A page past the last one has
an empty `data`. `meta.total` is the number of payouts that match.

| Field | Type | Content |
|---|---|---|
| `meta.filter_store` | `AdminOrderStore` \| null | The store that `store` names, also when it has no payouts; `null` without a filter and when no store has that address |

The number of queries doesn't grow with the number of payouts.

### `AdminPayout`

| Field | Type | Content |
|---|---|---|
| `id` | integer | |
| `amount_cents` | integer | Above zero |
| `reference` | string \| null | `null` when none was written, and when hidden |
| `note` | string \| null | The note for the store; `null` when none was written, and when hidden |
| `is_hidden` | boolean | `true` when `reference` and `note` are hidden from this viewer: always for the demo admin, whether or not something was written; otherwise `false` |
| `paid_at` | string | When the payout was recorded |
| `store` | `AdminOrderStore` (§Order list) | |
| `paid_by` | string \| null | The name of the admin who recorded it; `null` when the account no longer exists. A real person's name is hidden from the demo admin |

### Recording a payout

| Body field | Type | Rules |
|---|---|---|
| `amount_cents` | integer | Required, above 0 |
| `paid_out_cents_seen` | integer | Required, ≥ 0: the store's `paid_out_cents` that the admin saw |
| `reference` | string \| null | Optional, at most 100 characters once trimmed; an empty one is stored as `null` |
| `note` | string \| null | Optional, at most 2000 characters once trimmed; an empty one is stored as `null` |

An unknown `{id}` is `404 NOT_FOUND`; a value that breaks a rule above is `422 VALIDATION_FAILED` on
that field. Then, in one transaction that first locks the store's row, in this order:

1. `409 PAYOUTS_CHANGED`: the store's total paid out differs from `paid_out_cents_seen`.
2. `422 INSUFFICIENT_BALANCE`: `amount_cents` is above the store's available balance.
3. Otherwise the `vendor_payouts` row and its `payout_debit` are written, and the answer is
   `201` with the `AdminPayout`.

A payout can't be changed or deleted, so a retry after a lost answer, a second tab or a second admin
must not record it twice. Every saved payout changes the total paid out, so a request that carries the
old total is refused: sending the same request again is safe.

Both refusals save nothing and carry `details`, the store's numbers as they are now:

| Field | Type | Content |
|---|---|---|
| `details.available_cents` | integer | May be negative |
| `details.pending_cents` | integer | |
| `details.paid_out_cents` | integer | The sum of the store's payouts |
| `details.newest_payout` | `{ amount_cents: integer, reference: string \| null, paid_at: string }` \| null | `PAYOUTS_CHANGED` only: the store's newest payout (`paid_at`, then `id`); `null` when the store has none |

## Categories

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/admin/categories` | — | tree incl. inactive | — | US-CAT-04 |
| `POST /api/admin/categories` | `{ name, name_ar, slug, parent_id?, sort_order? (default: last), is_active? }` | `201 Category` | `422` (third level, duplicate) | US-CAT-04 |
| `PATCH /api/admin/categories/{id}` | same | `Category` | `422`, `404` | US-CAT-04 |
| `DELETE /api/admin/categories/{id}` | — | `204` if unused; else `409` (deactivate instead) | `409` | US-CAT-04 |

`Category` = `{ id, parent_id, name, name_ar, slug, sort_order, is_active }`. The `GET` tree also has
`product_count`, `has_products` and, on main categories, `children`.

## Featured products (P1)

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/admin/featured` | — | `data.nominated` and `data.featured` (`AdminFeaturedProduct[]`), with `meta.nominated_total` (below) | — | US-FEAT-01 |
| `GET /api/admin/products` | `?q=&page=&per_page=` (below) | `AdminFeaturedProduct[]`, paginated | `422` | US-FEAT-01 |
| `POST /api/admin/products/{id}/featured` | `{ decision: approve \| reject \| feature \| unfeature }` | `AdminFeaturedProduct` | `404`, `409 ILLEGAL_TRANSITION`, `422`, `403 DEMO_READ_ONLY` | US-FEAT-01 |

Every endpoint above also answers `401 UNAUTHENTICATED` to a guest, `403 FORBIDDEN` to anyone who is
not a platform admin and `429 TOO_MANY_REQUESTS`. The demo admin reads both `GET`s; the `POST`
answers `403 DEMO_READ_ONLY`.

A product is **on sale** when it is `active` and its store is `active`: the rule of the public pages,
so a sandbox store's products are never on sale. Stock doesn't matter.

### Featured lists

`GET /api/admin/featured` takes no parameters and answers
`{ data: { nominated, featured }, meta: { nominated_total } }`, without `links`. The number of queries
doesn't grow with the number of products.

| Field | Type | Content |
|---|---|---|
| `data.nominated` | `AdminFeaturedProduct[]` | The 20 oldest requests (`nominated`) whose product is on sale, by `featured_nominated_at`, then `id`, lowest first; `[]` without one |
| `data.featured` | `AdminFeaturedProduct[]` | All `approved` products, those off sale too, by `featured_at`, then `id`, newest first; `[]` without one |
| `meta.nominated_total` | integer | All requests whose product is on sale, those past the 20 too |

A request whose product goes off sale leaves `data.nominated` and `meta.nominated_total`. It stays
`nominated` and comes back when the product is on sale again. A featured product that goes off sale
stays in `data.featured`, leaves the home page, and returns there with its old `featured_at`.

### Product search

`GET /api/admin/products` finds products on sale by name, whatever their `featured_status`. An empty
parameter counts as not sent.

| Parameter | Values | Default |
|---|---|---|
| `q` | text, 2 to 100 characters once trimmed | required |
| `page` | integer ≥ 1 | `1` |
| `per_page` | integer 1 to 50 | `20` |

Any other value, and a missing `q`, answers `422 VALIDATION_FAILED` on that field.

**Match and order.** As in `GET /api/search`: `q` matches any part of the product's name, ignoring
case, and `%`, `_` and `\` are ordinary characters. The closest names come first (trigram
similarity), then `id`, lowest first. The name and `q` are normalized first, and a `q` with fewer than
2 characters left finds nothing ([public.md](public.md) §Catalog and storefront).

**Answer.** `{ data: AdminFeaturedProduct[], links, meta }`, the usual paginator. A page past the last
one has an empty `data`. `meta.total` is the number of products that match.

### Deciding

`POST /api/admin/products/{id}/featured` takes `decision` (required) and answers
`{ data: AdminFeaturedProduct }`, the product as it is now.

| `decision` | From `featured_status` | To | Needs a product on sale |
|---|---|---|---|
| `approve` | `nominated` | `approved` | Yes |
| `reject` | `nominated` | `rejected` | No |
| `feature` | `none`, `nominated`, `rejected` | `approved` | Yes |
| `unfeature` | `approved` | `none` | No |

Any other status, and `approve` or `feature` on a product that isn't on sale, answers
`409 ILLEGAL_TRANSITION` and changes nothing. So featuring a featured product again is `409`: it can't
jump to the top. The check runs on the locked product row, so a product archived after the admin read
it is refused. An unknown `{id}` is `404 NOT_FOUND`; a missing or other `decision` is
`422 VALIDATION_FAILED` on `decision`.

**Saved.** The admin as reviewer. `approve` and `feature` set `featured_at`; `reject` and `unfeature`
clear it. `featured_nominated_at` stays until the seller's next request
([vendor.md](vendor.md) §Requesting featuring).

**Refresh.** `approve`, `feature` and `unfeature` refresh the home page after the save. `reject`
changes no public page and refreshes nothing.

### `AdminFeaturedProduct`

| Field | Type | Content |
|---|---|---|
| `id` | integer | |
| `name` | string | |
| `description` | string \| null | |
| `status` | `draft` \| `active` \| `archived` | The product's |
| `featured_status` | `none` \| `nominated` \| `approved` \| `rejected` | |
| `featured_nominated_at` | string \| null | When the seller last requested featuring; `null` if never |
| `featured_at` | string \| null | When the product was approved or featured; `null` unless `approved` |
| `price_from_cents` | integer \| null | The lowest price of the active options; `null` without one |
| `has_price_range` | boolean | The active options have more than one price |
| `available` | integer | Units on sale: `on_hand − reserved` added up over the active options, `0` without one |
| `category` | `{ id: integer, slug: string, name: string, name_ar: string }` | As `category` on the public product page |
| `image` | `{ urls: { "400", "800", "1600" }, width, height, alt_text }` \| null | The first photo, as on `ProductCard`; `null` without one |
| `store` | `AdminOrderStore` (§Order list) and `{ status }` | `status` as on `AdminStore` |

```json
{
  "id": 41,
  "name": "Stoneware pour-over set",
  "description": "A dripper and carafe, glazed by hand.",
  "status": "active",
  "featured_status": "nominated",
  "featured_nominated_at": "2026-12-28T09:14:03+00:00",
  "featured_at": null,
  "price_from_cents": 4200,
  "has_price_range": true,
  "available": 17,
  "category": { "id": 7, "slug": "kitchen", "name": "Kitchen", "name_ar": "المطبخ" },
  "image": {
    "urls": {
      "400": "https://api.example.com/storage/products/3/0f8b6c2e-5d1a-4b7e-9c3f-2a1d4e5f6071_400.webp",
      "800": "https://api.example.com/storage/products/3/0f8b6c2e-5d1a-4b7e-9c3f-2a1d4e5f6071_800.webp",
      "1600": "https://api.example.com/storage/products/3/0f8b6c2e-5d1a-4b7e-9c3f-2a1d4e5f6071_1600.webp"
    },
    "width": 1600,
    "height": 1200,
    "alt_text": "A cream dripper on a glass carafe"
  },
  "store": {
    "id": 3,
    "slug": "copper-kettle",
    "name": "Copper Kettle",
    "theme": { "primary_color": "#a1522a", "font": "zilla-slab" },
    "logo": null,
    "initials": "CK",
    "status": "active"
  }
}
```

## Orders

Every store's orders. The order shapes (**The order**, **One order in full**, `OrderItem`,
`OrderAddress`, `OrderHistoryEntry`) are in [customer.md](customer.md) §Order shapes. For the demo
admin, details of real people are hidden (data-model.md §Hidden personal data). No answer carries a
Stripe id.

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/admin/orders` | `?store=&status=&payment_status=&fulfillment_status=&q=&sort=&page=&per_page=` (below) | `AdminOrderSummary[]`, paginated, with `meta.all_count`, `meta.filter_stores`, `meta.oldest_failed_refund` and `meta.open_refund_failed_count` | `422` | US-ORD-02 |
| `GET /api/admin/orders/{number}` | — | `AdminOrder` | `404` | US-ORD-02 AC1 |
| `POST /api/admin/orders/{number}/cancel` (P1) | — | `AdminOrder` | `404`, `409 ORDER_NOT_CANCELLABLE` ([customer.md](customer.md) §Cancelling a paid order) | US-ORD-03 |

Every endpoint above also answers `401 UNAUTHENTICATED` to a guest, `403 FORBIDDEN` to anyone who is
not a platform admin and `429 TOO_MANY_REQUESTS`. The demo admin reads both `GET`s; the `POST`
answers `403 DEMO_READ_ONLY`. A suspended store's orders can be read and cancelled like any other.

### Order list

An empty parameter counts as not sent.

| Parameter | Values | Default |
|---|---|---|
| `store` | a store's web address (`slug`), at most 100 characters; one that no store has matches no order | none: every store |
| `status` | `pending_payment`, `confirmed`, `expired`, `cancelled` | none: every value |
| `payment_status` | `unpaid`, `paid`, `failed`, `refund_pending`, `refunded`, `refund_failed` | none: every value |
| `fulfillment_status` | `unfulfilled`, `processing`, `shipped`, `delivered` | none: every value |
| `q` | text, at most 100 characters once trimmed | none: no search |
| `sort` | `oldest`, `highest`, `lowest` | none: newest first |
| `page` | integer ≥ 1 | `1` |
| `per_page` | integer 1 to 50 | `20` |

Any other value answers `422 VALIDATION_FAILED` on that field. The filters and `q` all apply together.

**Order.** As in the seller's list ([vendor.md](vendor.md) §Order list): without `sort`, newest first
(`created_at`, then `id`, highest first); `oldest` the reverse; `highest` and `lowest` by
`grand_total_cents`, then newest first.

**Search.** `q` matches any part of the order number, of the customer's name or of the store's name,
ignoring case. `%`, `_` and `\` are ordinary characters. For the demo admin a hidden customer's name
never matches.

**Answer.** `{ data: AdminOrderSummary[], links, meta }`, the usual paginator. A page past the last
one has an empty `data`. `meta.total` is the number of orders that match. The four fields below are
about **all orders**: the filters, `q`, `sort`, `page` and `per_page` don't change them.

| Field | Type | Content |
|---|---|---|
| `meta.all_count` | integer | All orders of the platform |
| `meta.filter_stores` | `{ slug: string, name: string }[]` | Every store that was ever approved (its history ever moved it to `active`), whatever its status now, for the store filter. A to Z by name in the database's collation, then by `id` |
| `meta.oldest_failed_refund` | object \| null | The oldest (`created_at`, then `id`) open `refund_failed` alert; `null` without one |
| `meta.open_refund_failed_count` | integer | The number of open `refund_failed` alerts |

`meta.oldest_failed_refund`:

| Field | Type | Content |
|---|---|---|
| `order_number` | string | |
| `payment_status` | string | The order's: `refund_failed`, or `refund_pending` when the request to Stripe keeps failing. It can be `refunded` if a later request worked while the alert stayed open |
| `customer_name` | string | |
| `amount_cents` | integer \| null | The order's `paid_amount_cents`: what has to go back |
| `alerted_at` | string | The alert's `created_at` |
| `store` | `AdminOrderStore` | |
| `first_item` | `{ product_name: string, image }` | The first line (lowest line id); `image` as on `OrderItem` |

The number of queries doesn't grow with the number of orders.

**`AdminOrderStore`**

| Field | Type | Content |
|---|---|---|
| `id` | integer | |
| `slug`, `name` | string | |
| `theme`, `logo`, `initials` | | As on `AdminStore` |

**`AdminOrderSummary`**: the fields of **The order**, and

| Field | Type | Content |
|---|---|---|
| `paid_at` | string \| null | As in **One order in full** |
| `store` | `AdminOrderStore` | |
| `customer_name` | string | |
| `grand_total_cents` | integer | |
| `item_count` | integer | Units ordered: the sum of the lines' `quantity` |
| `first_item` | `{ product_name: string, image }` | As in `meta.oldest_failed_refund` |

### Order details

**`AdminOrder`**: the fields of **The order** and of **One order in full** (with
`AdminOrderHistoryEntry[]` as `history`), and

| Field | Type | Content |
|---|---|---|
| `store` | `AdminOrderStore` and `{ status, owner_name: string }` | `status` as on `AdminStore`; `owner_name` is hidden from the demo admin when the owner is a real person |
| `customer` | `{ id: integer, name: string, email: string, is_hidden: boolean }` | As `AdminStoreDetails.owner`: `is_hidden` is `true` when `name` and `email` are hidden from this viewer |
| `expired_at`, `cancelled_at` | string \| null | When the order expired or was cancelled |
| `platform_fee_cents`, `fee_base_cents`, `vendor_share_cents`, `available_at`, `reversed_share_cents`, `reversed_at`, `restocked_at` | | As on `VendorOrder` ([vendor.md](vendor.md) §Order details) |
| `paid_amount_cents` | integer \| null | What the shopper paid, read from the payment event that recorded the payment; it differs from `grand_total_cents` when the amount was wrong. `null` when nothing was ever paid |
| `refund_failure_reason` | string \| null | Why the refund failed, `null` unless `payment_status` is `refund_failed`. Stripe's `failure_reason` (`declined`, `expired_or_canceled_card`, `lost_or_stolen_card`, `insufficient_funds`, `charge_for_pending_refund_disputed`, `merchant_request`, `unknown`), or `failed` or `canceled` when Stripe gave none. Treat any other text as unknown |
| `alerts` | `Alert[]` (below) | Every alert of this order, open and resolved, oldest first (`created_at`, then `id`); `[]` without one |

A request to Stripe that keeps failing shows as an open `refund_failed` alert while `payment_status`
is still `refund_pending`: there is no reason and no payment event yet.

**`AdminOrderHistoryEntry`**: the fields of `OrderHistoryEntry`, and

| Field | Type | Content |
|---|---|---|
| `actor_name` | string \| null | The name of the account that made a `customer`, `vendor` or `admin` change. `null` for `system` and `stripe`, and when the account no longer exists. Real people's names are hidden from the demo admin |
| `payment_event` | `{ type: string, amount_cents: integer \| null, occurred_at: string }` \| null | The Stripe event behind the change, `null` when none was. `type` is Stripe's (`checkout.session.completed`, `refund.failed`, …); `amount_cents` is the checkout session's `amount_total` or the refund's `amount`, `null` if the event has none; `occurred_at` is when Stripe created the event |

## Alerts

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/admin/alerts` | `?state=&type=&store=&page=&per_page=` (below) | `AdminAlertRow[]`, paginated, with `meta.counts`, `meta.type_counts`, `meta.filter_stores` and `meta.most_urgent` | `422` | US-ALERT-01 |
| `GET /api/admin/alerts/count` | — | `{ data: { open: integer } }` (nav badge) | — | US-ALERT-01 AC4 |
| `POST /api/admin/alerts/{id}/resolve` | `{ note? }` (≤ 1000) | `Alert` | `404`, `409 ILLEGAL_TRANSITION`, `422` `note`, `403 DEMO_READ_ONLY` | US-ALERT-01 AC4, AC5 |

Every endpoint above also answers `401 UNAUTHENTICATED` to a guest, `403 FORBIDDEN` to anyone who is
not a platform admin and `429 TOO_MANY_REQUESTS`. The demo admin reads both `GET`s; the `POST`
answers `403 DEMO_READ_ONLY`.

**`Alert`**, on the order page and as the answer of resolving. No alert answer has a message, context
or event: a message can hold a Stripe id.

| Field | Type | Content |
|---|---|---|
| `id` | integer | |
| `type` | `refund_failed` \| `auto_refund_amount_mismatch` \| `auto_refund_order_not_payable` \| `webhook_processing_failed` | |
| `order` | `{ number: string }` \| null | |
| `store` | `{ id: integer, name: string }` \| null | |
| `created_at` | string | |
| `resolved_at` | string \| null | `null` while the alert is open |
| `resolved_by` | string \| null | The admin's name; `null` while open and when the account no longer exists. Hidden from the demo admin when the admin is a real person |
| `resolution_note` | string \| null | Always `null` for the demo admin |

**Resolving.** `note` is optional text of at most 1000 characters once trimmed; an empty one is stored
as `null`. It sets `resolved_at`, `resolved_by` and `resolution_note` and changes no order. An alert
is resolved once: any later request, the same admin's too, answers `409 ILLEGAL_TRANSITION` and keeps
the first one's data. Resolving a `refund_failed` alert also says the shopper has been dealt with:
the platform sends Stripe no further refund request for that order (data-model.md §AdminAlert). An
unknown `{id}` is `404 NOT_FOUND`; the demo admin gets `403 DEMO_READ_ONLY`.

### Alert list

`GET /api/admin/alerts`. An empty parameter counts as not sent.

| Parameter | Values | Default |
|---|---|---|
| `state` | `open`, `resolved` | `open` |
| `type` | `refund_failed`, `auto_refund_amount_mismatch`, `auto_refund_order_not_payable`, `webhook_processing_failed` | none: every type |
| `store` | a store's web address (`slug`), at most 100 characters; one that no store has matches no alert | none: every store |
| `page` | integer ≥ 1 | `1` |
| `per_page` | integer 1 to 50 | `20` |

Any other value answers `422 VALIDATION_FAILED` on that field.

**Order.** `open`: the alerts that need action first, then the others; in both groups newest first
(`created_at`, then `id`, highest first). `resolved`: newest `resolved_at` first, then `id`, highest
first.

**Needs action** (data-model.md §AdminAlert): a `refund_failed`; a `webhook_processing_failed`; an
automatic refund (`auto_refund_amount_mismatch` or `auto_refund_order_not_payable`) whose
`payment_status` is neither `refunded` nor `refund_pending`, or whose `is_refund_stopped` is `true`.

**Answer.** `{ data: AdminAlertRow[], links, meta }`, the usual paginator. A page past the last one
has an empty `data`. `meta.total` is the number of alerts that match.

**The most urgent one.** With `state=open` and neither `type` nor `store`, the alert in
`meta.most_urgent` is left out of `data` and of `meta.total`, on every page. The counts still include
it, and with a `type` or a `store` it is listed like any other alert that matches.

| Field | Type | Content |
|---|---|---|
| `meta.counts` | `{ open, resolved }` (integers) | All alerts. No parameter changes them |
| `meta.type_counts` | `{ refund_failed, auto_refund_amount_mismatch, auto_refund_order_not_payable, webhook_processing_failed }` (integers) | The alerts of the chosen `state` by type, all four always. `type` and `store` don't change them |
| `meta.filter_stores` | `{ slug: string, name: string }[]` | The stores with an alert in the chosen `state`, for the store filter. A to Z by name in the database's collation, then by `id` |
| `meta.most_urgent` | `AdminAlertRow` \| null | The oldest (`created_at`, then `id`) open `refund_failed` alert, whatever the parameters; `null` without one. It is the alert of `meta.oldest_failed_refund` (§Order list) |

The number of queries doesn't grow with the number of alerts.

### `AdminAlertRow`

The fields of `Alert`, except that `store` is an `AdminOrderStore` (§Order list) or `null`, and:

| Field | Type | Content |
|---|---|---|
| `customer_name` | string \| null | Hidden from the demo admin when the customer is a real person |
| `amount_cents` | integer \| null | The order's `paid_amount_cents` (§Order details) |
| `order_total_cents` | integer \| null | The order's `grand_total_cents` |
| `late_by_minutes` | integer \| null | Minutes from when the order expired (`expired_at`) until its payment was recorded (`paid_at`), rounded, at least 1; `null` unless the payment came after the order had expired |
| `payment_status` | string \| null | The order's: `unpaid`, `paid`, `failed`, `refund_pending`, `refunded` or `refund_failed` |
| `is_refund_stopped` | boolean | `payment_status` is `refund_pending` and the order has a resolved `refund_failed` alert: the platform sends no further refund request (data-model.md §AdminAlert). A request that Stripe took before can still be under way |
| `is_note_hidden` | boolean | A `resolution_note` exists and this viewer may not read it |

Without an order (a `webhook_processing_failed` alert may have none), `order`, `store` and every field
of the order are `null`, and `is_refund_stopped` is `false`. There is no email and no Stripe id.

## Users and stats

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/admin/users` | `?q=&role=&sort=&page=&per_page=` (below) | `AdminUser[]`, paginated, with `meta.counts` and `meta.hides_people` | `422` | §4.4 |
| `GET /api/admin/stats` (P1) | — | `PlatformStats` (below) | — | US-STAT-02 |

Every endpoint above also answers `401 UNAUTHENTICATED` to a guest, `403 FORBIDDEN` to anyone who is
not a platform admin and `429 TOO_MANY_REQUESTS`. The demo admin reads both.

### User list

`GET /api/admin/users`. An empty parameter counts as not sent.

| Parameter | Values | Default |
|---|---|---|
| `q` | text, at most 100 characters once trimmed | none: no search |
| `role` | `shopper`, `owner`, `admin` | none: everyone |
| `sort` | `name`, `name-desc`, `joined`, `joined-desc` | none: newest first |
| `page` | integer ≥ 1 | `1` |
| `per_page` | integer 1 to 50 | `20` |

Any other value answers `422 VALIDATION_FAILED` on that field.

**Roles.** `shopper` has no store and isn't an admin, `owner` has a store, whatever its status, and
`admin` is a platform admin. An admin can own a store, so the roles overlap.

**Order.** `name` and `name-desc` are A to Z and Z to A in the database's collation; users with the
same name are listed by `id`, lowest first. `joined-desc`, and the list without `sort`, are newest
first (`joined_at`, then `id`, highest first); `joined` is the reverse (lowest first).

**Search.** `q` matches any part of the name or the email, ignoring case. `%`, `_` and `\` are
ordinary characters.

**Answer.** `{ data: AdminUser[], links, meta }`, the usual paginator. A page past the last one has an
empty `data`. `meta.total` is the number of users that match.

| Field | Type | Content |
|---|---|---|
| `meta.counts` | `{ all, shopper, owner, admin }` (integers) | The users that match `q`, in all and by role. `role`, `sort`, `page` and `per_page` don't change them |
| `meta.hides_people` | boolean | Whether real people are hidden from this viewer: `true` for the demo admin. It depends only on who is looking |

**Hidden people** (data-model.md §Hidden personal data). For the demo admin:

- `q` never matches a hidden person, and with a `q` the counts leave hidden people out too, or a count
  would give a match away. Without a `q` they count everyone.
- `name` and `name-desc` put hidden people last, in both directions, by `id`, lowest first, so the
  order gives no name away.

The number of queries doesn't grow with the number of users.

### `AdminUser`

| Field | Type | Content |
|---|---|---|
| `id` | integer | |
| `name` | string | Hidden from the demo admin when the user is a real person (`O••• K•••`) |
| `email` | string | Hidden in the same way (`o•••@•••`) |
| `joined_at` | string (ISO-8601) | When the account was created |
| `is_platform_admin` | boolean | |
| `is_demo` | boolean | A demo account or a seeded person |
| `orders_count` | integer | Every order the person placed, whatever its status |
| `store` | `AdminOrderStore` (§Order list) \| null | The person's store; `null` without one |

### Platform stats

`GET /api/admin/stats` takes no parameters. Every number is about all time. It answers
`{ data: PlatformStats }`.

| Field | Type | Content |
|---|---|---|
| `sales_volume_cents` | integer | The sum of `grand_total_cents` of the counted orders (below), so with shipping and tax |
| `commission_cents` | integer | The sum of `platform_fee_cents` of the counted orders. Gross: before Stripe's fees |
| `paid_out_cents` | integer | The sum of all payouts |
| `payout_count` | integer | The number of all payouts |
| `store_balance_cents` | integer | The sum of all stores' ledger entries: available and pending together. May be negative |
| `orders_total` | integer | Every order, whatever its status |
| `active_stores` | integer | The stores whose status is `active` |
| `top_stores` | `{ store: AdminOrderStore, status, sales_volume_cents: integer, commission_cents: integer }[]` | At most 5 stores with a counted order, highest `sales_volume_cents` first, then by the store's `id`, lowest first; `[]` without one. `status` as on `AdminStore` |

**Counted orders.** The orders that have a `sale_credit` and no `refund_debit` in the ledger, as in
the seller's balance ([vendor.md](vendor.md) §Balance). These are the `confirmed` orders: a cancelled
order never counts, whatever its refund status.

`sales_volume_cents`, `commission_cents`, `paid_out_cents` and `store_balance_cents` are read in one
statement, so `commission_cents + paid_out_cents + store_balance_cents = sales_volume_cents` always.
The number of queries doesn't grow with the number of orders or stores.
