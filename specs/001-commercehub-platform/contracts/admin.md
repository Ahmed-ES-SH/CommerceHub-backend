# Admin API (`/api/admin/...`)

Requires `is_platform_admin`. `BlockDemoMutations` covers the whole group (FR-ID-3): a request other
than `GET`, `HEAD` or `OPTIONS` by an account with a `demo_role` gets `403 DEMO_READ_ONLY` and changes
nothing. It runs after the login and admin checks, so a guest still gets `401` and a non-admin
`403 FORBIDDEN`, and before the record is looked up or the input validated. Reads cover all stores. For
the demo admin, details of real people are hidden, and `q` never matches them (data-model.md §Hidden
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

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/admin/stores/{id}/balance` | — | `{ available_cents, pending_cents, next_available_at }` | `404` | FR-010 |
| `POST /api/admin/stores/{id}/payouts` | `{ amount_cents (> 0), reference? (≤ 100), note? (≤ 2000) }` | `201 Payout` (and its `payout_debit` entry) | `422 INSUFFICIENT_BALANCE`, `422`, `404`, `403 DEMO_READ_ONLY` | FR-010 |
| `GET /api/admin/payouts` | `?store_id=&page=` | `AdminPayout[]` newest first (`Payout` + `store: { id, name }`, `paid_by: { id, name }`) | — | FR-010 |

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
| `GET /api/admin/featured?status=nominated` | — | products with store, ordered by `featured_nominated_at` | — | US-FEAT-01 |
| `POST /api/admin/products/{id}/featured` | `{ decision: approve \| reject \| feature \| unfeature }` | product | `409 ILLEGAL_TRANSITION` | US-FEAT-01 |

## Orders

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/admin/orders` | `?store_id=&status=&payment_status=&fulfillment_status=&late_paid=1&page=` | `AdminOrderSummary[]` | — | US-ORD-02 |
| `GET /api/admin/orders/{number}` | — | `OrderDetail` + store, customer, Stripe ids, history with linked `payment_event` (`id, stripe_event_id, type, outcome`) | `404` | US-ORD-02 AC1 |
| `POST /api/admin/orders/{number}/cancel` (P1) | — | `OrderDetail` | `409 ORDER_NOT_CANCELLABLE` | US-ORD-03 |

## Alerts

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/admin/alerts` | `?state=open\|resolved&type=&page=` (open newest first) | `Alert[]` | — | US-ALERT-01 |
| `GET /api/admin/alerts/count` | — | `{ open: n }` (nav badge) | — | US-ALERT-01 AC4 |
| `POST /api/admin/alerts/{id}/resolve` | `{ note? }` (≤ 1000) | `Alert` | `409` already resolved, `403 DEMO_READ_ONLY` | US-ALERT-01 AC4, AC5 |

`Alert` = `{ id, type, message, order: { number } | null, store: { id, name } | null,
payment_event_id, context, created_at, resolved_at, resolved_by, resolution_note }`.

## Users and stats

| Method & path | Response | IDs |
|---|---|---|
| `GET /api/admin/users?q=&page=` | `{ id, name, email, is_platform_admin, is_demo, store }[]` | §4.4 |
| `GET /api/admin/stats?from=&to=` (P1) | `{ sales_volume_cents (paid orders with shipping and tax), orders_count, commission_gross_cents (label "gross"), top_stores[≤10] }`; cancelled orders never count, whatever their refund status. Without `from` and `to`: all time | US-STAT-02 |
