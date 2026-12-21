# Admin API (`/api/admin/...`)

Requires `is_platform_admin`. `BlockDemoMutations` returns `403 DEMO_READ_ONLY` for any non-safe
method by a demo user (FR-ID-3). Reads cover all stores. For the demo admin, details of real people are
hidden, and `q` never matches them (data-model.md §Hidden personal data).

## Stores

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/admin/stores` | `?status=&q=&page=` (default `status=pending`, ordered by `submitted_at` asc) | `AdminStore[]` | — | US-STORE-02 AC1 |
| `GET /api/admin/stores/{id}` | — | `AdminStore` + owner, history[], counts (products, orders, subscribers) | `404` | §4.4, OQ-8 |
| `POST /api/admin/stores/{id}/approve` | `{ updated_at }` (as read) | `AdminStore` (`active`) | `409 ILLEGAL_TRANSITION`, `409 STORE_CHANGED` | US-STORE-02 |
| `POST /api/admin/stores/{id}/reject` | `{ reason (required, ≤ 1000), updated_at }` | `AdminStore` (`rejected`) | `422`, `409` (also `STORE_CHANGED`) | US-STORE-02 |
| `POST /api/admin/stores/{id}/suspend` | `{ reason }` (required, ≤ 1000) | `AdminStore` (`suspended`); queues expiry of pending orders; no email | `422`, `409` | US-STORE-04 |
| `POST /api/admin/stores/{id}/reactivate` | — | `AdminStore` (`active`) | `409` | US-STORE-04 |

`AdminStore` includes `updated_at`; send it back unchanged with approve and reject.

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
