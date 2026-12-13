# Vendor API (`/api/vendor/...`)

The store is always the authenticated user's store (`EnsureVendor`); no route takes a store id.
Any id of another store's resource returns `404 NOT_FOUND` (NFR-TEN-2, NFR-TEN-3). Mutations on a
suspended store return `403 STORE_NOT_WRITABLE`, except fulfillment updates (FR-ST-4).
For the demo vendor, details of real customers and subscribers are hidden (data-model.md §Hidden
personal data).
Store creation is the only vendor route available to a user without a store.

## Store

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `POST /api/stores` (customer group; throttle `store-registration`) | `{ name (≤ 20), slug, description (≤ 2000) }`, all required | `201 VendorStore` (`pending`) | `422 STORE_ALREADY_EXISTS`, `422` slug taken/invalid | US-STORE-01 |
| `GET /api/vendor/store` | — | `VendorStore` (status, latest reason, Stripe status, requirements) | — | US-STORE-03 |
| `PATCH /api/vendor/store` | `{ name?, description?, theme?: { primary_color, font } }` | `VendorStore`; works while pending or rejected. `slug` is not accepted | `422`, `403 STORE_NOT_WRITABLE` | US-STORE-01, US-PAGE-02 |
| `POST /api/vendor/store/resubmit` | — | `VendorStore` (`pending`) | `409 ILLEGAL_TRANSITION`, `429 RESUBMIT_LIMIT_REACHED` | US-STORE-03 |
| `POST /api/vendor/store/logo` | multipart `logo` (≤ 2 MB, jpeg/png/webp by content) | `VendorStore` | `422` | US-STORE-06 |
| `DELETE /api/vendor/store/logo` | — | `VendorStore` | — | US-STORE-06 |
| `GET /api/vendor/store/history` | — | `[{ from, to, actor_type, reason, at }]` | — | §2.2.1 |
| `DELETE /api/vendor/store` (P1) | — | `204`; the slug is free again | `409 STORE_HAS_HISTORY` (orders, payouts or ledger entries), `403 STORE_NOT_WRITABLE`, `403 DEMO_RESTRICTED` | US-STORE-08, FR-048 |

`VendorStore` = `{ id, slug, name, description, status, rejection_reason, submitted_at,
reviewed_at, logo, initials, theme, can_sell, is_writable }`; `logo` = `{ key, urls: { "128",
"512" } }` or `null`.

## Balance and payouts

Every payment goes to the platform's Stripe account; the store's share is kept in its ledger and
paid out by an admin (FR-010, data-model.md §VendorLedgerEntry).

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/vendor/balance` | — | `{ available_cents, pending_cents, next_available_at }` | — | FR-010, US-STORE-05 |
| `GET /api/vendor/ledger` | `?type=&page=` | `LedgerEntry[]` newest first | — | FR-010 |
| `GET /api/vendor/payouts` | `?page=` | `Payout[]` newest first | — | FR-010 |

`LedgerEntry` = `{ id, type, amount_cents, order: { number } | null, payout_id, available_at,
created_at }`. `Payout` = `{ id, amount_cents, reference, note, paid_at }`. The vendor sees `note`, so
the admin form calls it "Note for the store".

## Catalog

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/vendor/products` | `?status=&q=&page=` | `VendorProduct[]` | — | FR-CA-1 |
| `POST /api/vendor/products` | `{ name, slug?, description?, category_id, status (draft/active), variants: [{ sku, attributes, price_cents, compare_at_price_cents?, on_hand, position? }] (≥ 1) }` | `201 VendorProduct` (initial stock written as `adjustment` movements) | `422` duplicate signature/SKU, compare-at ≤ price, level-1/inactive category, more than 3 option names or 50 variants | US-CAT-01 |
| `GET /api/vendor/products/{id}` | — | `VendorProduct` with variants (incl. `on_hand`, `reserved`, `available`), images | `404` | FR-CA-1 |
| `PATCH /api/vendor/products/{id}` | `{ name?, slug?, description?, category_id?, status? }` | `VendorProduct` | `422` (incl. level-1/inactive category), `404` | FR-CA-1 |
| `DELETE /api/vendor/products/{id}` | — | `204` if never ordered; otherwise archives and returns `200 VendorProduct` | `404` | US-CAT-03 AC2 |
| `POST /api/vendor/products/{id}/variants` | variant fields | `201 Variant` | `422` (also a 51st active variant or a 4th option name) | US-CAT-01 |
| `PATCH /api/vendor/products/{id}/variants/{variantId}` | `{ sku?, attributes?, price_cents?, compare_at_price_cents?, position?, status? }` (no stock fields) | `Variant` | `422`, `404`, `422` archiving last active variant | US-CAT-01, US-CAT-03 |
| `POST /api/vendor/variants/{variantId}/stock-adjustments` | `{ delta (≠ 0), note }` | `Variant` | `422` would go below reserved/0 | US-CAT-03 AC1 |
| `POST /api/vendor/products/{id}/images` | multipart `image` (≤ 5 MB), `alt_text?` | `201 Image` | `422` type/size/spoofed, or a 9th image | US-CAT-02 |
| `PATCH /api/vendor/products/{id}/images/{imageId}` | `{ alt_text?, sort_order? }` | `Image` | `404` | US-CAT-02 |
| `DELETE /api/vendor/products/{id}/images/{imageId}` | — | `204` (files deleted after commit) | `404` | US-CAT-02 |
| `POST /api/vendor/products/{id}/featured-nomination` (P1) | — | `VendorProduct` (`nominated`) | `409 ILLEGAL_TRANSITION` | US-FEAT-01 |
| `GET /api/vendor/inventory/movements` | `?variant_id=&page=` | `Movement[]` | — | FR-IN-1 |

Every write that affects public pages dispatches `RevalidateStorefront` after commit.

## Orders

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/vendor/orders` | `?status=&payment_status=&fulfillment_status=&page=` | `VendorOrderSummary[]` (customer name, totals, three statuses) | — | US-ORD-01 AC1 |
| `GET /api/vendor/orders/{number}` | — | `OrderDetail` + customer name/email + `platform_fee_cents` | `404` other store | US-ORD-01 |
| `POST /api/vendor/orders/{number}/fulfillment` | `{ to: processing \| shipped \| delivered }` | `OrderDetail` | `409 ILLEGAL_TRANSITION` (not confirmed / not forward) | US-ORD-01 AC2 |
| `POST /api/vendor/orders/{number}/cancel` (P1) | — | `OrderDetail` | `409 ORDER_NOT_CANCELLABLE`, `403 STORE_NOT_WRITABLE` (suspended) | US-ORD-03 |

Fulfillment remains allowed when the store is suspended. Cancelling does not: the customer or an admin
can still do it (US-STORE-04 AC3).

## Coupons (P1)

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/vendor/coupons` | `?page=` | `Coupon[]` with `used_count` | — | US-CPN-01 |
| `POST /api/vendor/coupons` | `{ code, type, amount_cents? \| percent_bps?, min_subtotal_cents?, starts_at?, expires_at?, usage_limit?, is_active }` | `201 Coupon` (code upper-cased) | `422` duplicate code, invalid type/value/window. Times are UTC; the page sends the end of the last day in the vendor's time zone | US-CPN-01 |
| `PATCH /api/vendor/coupons/{id}` | same fields except `code`, `type` | `Coupon` | `422`, `404` | US-CPN-01 |
| `DELETE /api/vendor/coupons/{id}` | — | `204` if never used, else deactivates | `404` | US-CPN-01 |

## Landing page (P1 builder; draft read is P0)

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/vendor/page` | — | `{ draft_sections, published_sections, schema_version, published_at }` | — | US-PAGE-01 |
| `PUT /api/vendor/page/draft` | `{ sections: [{ id, type, props }] }` (≤ 20, validated per type, see data-model) | same | `422` per-section errors keyed `sections.N.props.field` | US-PAGE-01 AC2, AC4 |
| `POST /api/vendor/page/publish` | — | same (published = draft) | — | US-PAGE-01 AC3 |

## Newsletter subscribers (P1)

| Method & path | Response | IDs |
|---|---|---|
| `GET /api/vendor/newsletter-subscribers?page=` | active subscribers `{ email, subscribed_at, is_customer }` | US-NEWS-03 |
| `GET /api/vendor/newsletter-subscribers/export` | `text/csv`: `email,subscribed_at,unsubscribe_url` | US-NEWS-03 |

## Stats (P1)

| Method & path | Response | IDs |
|---|---|---|
| `GET /api/vendor/stats?from=&to=` | `{ revenue_cents (confirmed orders, so never cancelled ones), orders_by_status, best_sellers[≤10], low_stock[available ≤ 5] }` | US-STAT-01 |
