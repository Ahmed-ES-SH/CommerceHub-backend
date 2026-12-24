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
| `POST /api/stores` (customer group; throttle `store-registration`) | `{ name (≤ 20), slug, description (≤ 2000), theme? }`; all but `theme` required | `201 VendorStore` (`pending`) | `422 STORE_ALREADY_EXISTS`, `422` slug taken/invalid or `theme` | US-STORE-01 |
| `GET /api/store-slugs/{slug}` (customer group; throttle `store-slug-check`) | — | `{ slug, available, suggestion }` | `401`, `422` slug invalid, `429` | US-STORE-01 |
| `GET /api/vendor/store` | — | `VendorStore` | — | US-STORE-03 |
| `PATCH /api/vendor/store` | `{ name?, description?, theme?: { primary_color, font }, store_id? }` | `VendorStore`; works while pending or rejected. `slug` is not accepted | `422`, `403 STORE_NOT_WRITABLE`, `409 STORE_CHANGED` | US-STORE-01, US-PAGE-02 |
| `POST /api/vendor/store/resubmit` | `{ store_id? }` | `VendorStore` (`pending`) | `409 STORE_CHANGED`, `409 ILLEGAL_TRANSITION`, `429 RESUBMIT_LIMIT_REACHED` with `Retry-After` | US-STORE-03 |
| `POST /api/vendor/store/logo` | multipart `logo` (≤ 2 MB, jpeg/png/webp by content), `store_id?` | `VendorStore` | `422`, `409 STORE_CHANGED` | US-STORE-06 |
| `DELETE /api/vendor/store/logo` | `{ store_id? }` | `VendorStore` | `422`, `409 STORE_CHANGED` | US-STORE-06 |
| `GET /api/vendor/store/history` | — | `[{ from, to, actor_type, reason, at }]` | — | §2.2.1 |
| `DELETE /api/vendor/store` (P1) | `{ slug }` | `204`; the slug is free again | `403 STORE_NOT_WRITABLE`, `403 DEMO_RESTRICTED`, `422` `slug`, `409 STORE_HAS_HISTORY` | US-STORE-08, FR-048 |

`VendorStore` = `{ id, slug, name, description, status, rejection_reason, submitted_at,
reviewed_at, logo, initials, theme, can_sell, is_writable, status_reason, has_history,
product_count, resubmit_available_at }`; `logo` = `{ key, urls: { "128", "512" } }` or `null`.

| Field | Content |
|---|---|
| `status_reason` | Why the store is rejected (`rejection_reason`) or suspended (the reason of the latest suspension), otherwise `null` |
| `has_history` | Whether the store has any order (any status, expired too), payout or ledger entry. Such a store can't be deleted |
| `product_count` | All of the store's products, whatever their status |
| `resubmit_available_at` | Set only when the store is rejected and its resends are used up: the moment the next one works. Otherwise `null` |

**Opening a store.** A user who already owns a store gets `STORE_ALREADY_EXISTS` before anything
else is checked, so sending again after a lost answer never says their own address is taken.
`slug` is trimmed and lower-cased. Two users taking the same address at once: one gets `201`, the
other `422 VALIDATION_FAILED` on `slug`.

**Web address check.** `GET /api/store-slugs/{slug}` answers `{ data: { slug, available,
suggestion } }` for the address as `POST /stores` would store it (trimmed, lower-cased).
`suggestion` is `null` when it is free, otherwise the first free `{slug}-2`, `{slug}-3`, … of at
most 80 characters. A badly written address (the rules of `POST /stores`) answers `422` on `slug`.
It is a hint only: `POST /stores` decides.

**`theme`** (opening and changing). Optional; when sent, both keys are required. `primary_color` is
`#RRGGBB` in any case and is stored lower-case. `font` is one of `zilla-slab`, `young-serif`,
`big-shoulders`, `courier-prime`, `silkscreen`, `fredoka` (`COMMERCE_FONTS` replaces the list).
Other keys are ignored. A new theme replaces the stored one and keeps only its `bag`. A store
without a theme answers `{}`.

**The store a change is meant for.** `PATCH`, the logo upload and removal, and resubmit take an
optional `store_id` (integer; a form field on the upload): the `id` of the store the page shows, so
a page left open for a deleted store can't change the next one. An id that isn't the seller's own
store's answers `409 STORE_CHANGED` and changes nothing; a value that isn't an integer answers `422`
on `store_id`. It is checked after sign-in, ownership and suspension, and before the other fields.
It never selects a store and is not saved. Without it the change applies to the seller's store.

**Resending too often.** The answer carries `Retry-After`: whole seconds (at least 1) until the
next resend works, the same moment as `resubmit_available_at`. It is counted from the oldest of the
3 resends that fill the 24 hours.

**Deleting the store.** The body carries the store's web address, so a page left open for an older
store can't delete a newer one. It is trimmed and lower-cased as in `POST /stores`. The checks run
on the locked store row, in this order, and a refused delete changes nothing:

1. `403 STORE_NOT_WRITABLE`: the store is suspended.
2. `403 DEMO_RESTRICTED`: a demo account, or the demo store.
3. `422 VALIDATION_FAILED` on `slug`: missing, or not this store's address.
4. `409 STORE_HAS_HISTORY`: the store has an order (any status, expired too), payout or ledger entry.

A user without a store gets `403 FORBIDDEN`, as on every vendor route, and so does the second of two
deletes sent at once.

A deleted store takes with it its products (with their variants, images and stock movements),
shoppers' cart lines of those products, the landing page, coupons, newsletter subscribers, status
history and admin alerts. The seller's account stays and can open a store again, also at the same
address. After commit, a queued job deletes the store's two image folders (`stores/{id}` and
`products/{id}` on the images disk) and the storefront is revalidated.

## Balance and payouts

Every payment goes to the platform's Stripe account; the store's share is kept in its ledger and
paid out by an admin (FR-010, data-model.md §VendorLedgerEntry).

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/vendor/balance` | — | `VendorBalance` (below) | — | FR-010, US-STORE-05 |
| `GET /api/vendor/ledger` | `?type=&sort=&page=&per_page=` (below) | `LedgerEntry[]`, paginated, with `meta.counts` | `422` | FR-010 |
| `GET /api/vendor/payouts` | `?page=&per_page=` | `Payout[]`, paginated, newest first | `422` | FR-010 |

Every endpoint above also answers `401 UNAUTHENTICATED` without a valid token, `403 FORBIDDEN` to a
user without a store and `429 TOO_MANY_REQUESTS`. A suspended store reads them like any other.

### Balance

**`VendorBalance`**. Every amount is in integer cents.

| Field | Type | Content |
|---|---|---|
| `available_cents` | integer | The sum of the ledger entries whose `available_at` is now or past. May be negative |
| `pending_cents` | integer | What is on hold: the sum of the entries whose `available_at` is still ahead |
| `next_available_at` | string \| null | The earliest `available_at` still ahead; `null` without one. It can name a day that brings nothing (a sale refunded during its hold), which `release_days` leaves out |
| `totals` | object (below) | How the balance adds up |
| `release_days` | `{ date: string, amount_cents: integer }[]` | The next three UTC days, at most, on which money on hold is released, earliest first. `date` is `YYYY-MM-DD`; `amount_cents` is the sum of that day's entries. A day that adds up to zero is left out and doesn't count among the three. `[]` when no day is left |
| `later_cents` | integer | What is on hold after the days in `release_days`. Their `amount_cents` plus `later_cents` equal `pending_cents` |
| `owed_refunds` | `{ id: integer, order_number: string, amount_cents: integer, created_at: string }[]` | The refunds behind a debt (below); `[]` unless `available_cents` is below zero |

`totals`:

| Field | Type | Content |
|---|---|---|
| `customers_paid_cents` | integer | The sum of `grand_total_cents` of the counted orders: the store's orders that have a `sale_credit` and no `refund_debit` |
| `orders_count` | integer | The number of counted orders |
| `platform_fee_cents` | integer | The sum of `platform_fee_cents` of the counted orders |
| `paid_out_cents` | integer | The sum of the store's payouts |
| `payouts_count` | integer | The number of the store's payouts |
| `balance_cents` | integer | `available_cents + pending_cents`. May be negative |

The counted orders come from the ledger, not from the order statuses: an order that was never
credited (wrong amount) doesn't count. It is always true that
`customers_paid_cents − platform_fee_cents − paid_out_cents = balance_cents`.

`available_cents`, `pending_cents`, `next_available_at`, `totals`, `release_days` and `later_cents`
are read in one statement with one clock, so they always add up. `owed_refunds` is read separately.

**`owed_refunds`.** The newest refunds (`created_at`, then `id`, highest first) that were taken from
the available balance (`taken_from: "available"`, §History), as many as needed until together
they cover the debt. Older ones were already paid off by later sales. Refunds taken from pending never
appear. `id` is the ledger entry's, `order_number` its order's, `amount_cents` is negative, as in the
ledger, and `created_at` is when the refund was taken back.

### History

`GET /api/vendor/ledger`. An empty parameter counts as not sent.

| Parameter | Values | Default |
|---|---|---|
| `type` | `sale_credit`, `refund_debit`, `payout_debit` | none: every type |
| `sort` | `oldest`, `highest`, `lowest` | none: newest first |
| `page` | integer ≥ 1 | `1` |
| `per_page` | integer 1 to 100 | `20` |

Any other value answers `422 VALIDATION_FAILED` on that field.

**Order.** Without `sort`, newest first (`created_at`, then `id`, highest first). `oldest` is the
reverse (lowest first). `highest` and `lowest` are by the signed `amount_cents`, and entries with the
same amount are listed newest first (`created_at`, then `id`), so pages are stable.

**Answer.** `{ data: LedgerEntry[], links, meta }`, the usual paginator. A page past the last one has
an empty `data`. `meta.total` is the number of entries that match `type`.

| Field | Type | Content |
|---|---|---|
| `meta.counts` | `{ sale_credit, refund_debit, payout_debit }` (integers) | The entries of each type in the store's whole ledger. `type`, `sort`, `page` and `per_page` don't change them. All zero means the store has no history |

The number of queries doesn't grow with the number of entries.

**`LedgerEntry`**

| Field | Type | Content |
|---|---|---|
| `id` | integer | |
| `type` | `sale_credit` \| `refund_debit` \| `payout_debit` | |
| `amount_cents` | integer | Signed: positive for `sale_credit`, negative for the other two |
| `order` | `{ number: string }` \| null | The order of a `sale_credit` or `refund_debit`; `null` for `payout_debit` |
| `payout_id` | integer \| null | The payout of a `payout_debit`; `null` otherwise |
| `available_at` | string | When the amount counts as available; it may be past |
| `created_at` | string | When the entry was written |
| `order_total_cents` | integer \| null | `sale_credit`: the order's `grand_total_cents`; `null` otherwise |
| `platform_fee_cents` | integer \| null | `sale_credit`: the order's `platform_fee_cents`, so `amount_cents` is `order_total_cents − platform_fee_cents`; `null` otherwise |
| `reference` | string \| null | `payout_debit`: the payout's `reference`; `null` when it has none and on other types |
| `note` | string \| null | `payout_debit`: the payout's `note`; `null` when it has none and on other types |
| `on_hold` | boolean | `available_at` is still ahead |
| `taken_from` | `pending` \| `available` \| null | `refund_debit` only, `null` on other types: where the refund was taken from |

**`taken_from`.** `pending` when the refund's `available_at` equals the `available_at` of the order's
`sale_credit`, `available` when it is later. It never changes, also not after the hold ends. Known
limit: a cancel in the same second the hold ends says `pending`; the amounts are still right.

### Payouts

`Payout` = `{ id: integer, amount_cents: integer, reference: string | null, note: string | null,
paid_at: string }`. `amount_cents` is positive. Payouts are ordered by `paid_at`, then `id`, highest
first. `page` (default `1`) and `per_page` (1 to 100, default `20`) page them. The vendor sees
`reference` and `note`, so the admin form calls the latter "Note for the store". The demo vendor reads
both too, here and in the history.

## Catalog

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/vendor/products` | `?status=&stock=&q=&sort=&page=&per_page=` (below) | `VendorProductSummary[]`, paginated, with `meta.counts` | `422` | FR-CA-1 |
| `POST /api/vendor/products` | `{ name, slug?, description?, category_id, status (draft/active), variants: [{ sku, attributes, price_cents, compare_at_price_cents?, on_hand, position? }] (≥ 1), store_id? }` | `201 VendorProduct` (initial stock written as `adjustment` movements) | `422` duplicate signature/SKU, compare-at ≤ price, level-1/inactive category, more than 3 option names or 50 variants; `409 STORE_CHANGED` | US-CAT-01 |
| `GET /api/vendor/products/{id}` | — | `VendorProduct` | `404` | FR-CA-1 |
| `PATCH /api/vendor/products/{id}` | `{ name?, slug?, description?, category_id?, status? (draft/active/archived), store_id? }` | `VendorProduct` | `422` (incl. level-1/inactive category, activating without an active variant), `404`, `409 STORE_CHANGED` | FR-CA-1 |
| `DELETE /api/vendor/products/{id}` | `{ store_id? }` | `204` | `404`, `409 PRODUCT_IN_ORDERS`, `409 STORE_CHANGED` | US-CAT-03 AC2 |
| `POST /api/vendor/products/{id}/variants` | `{ sku, attributes, price_cents, compare_at_price_cents?, on_hand?, position?, store_id? }` | `201 Variant` | `422` (also a 51st active variant or a 4th option name), `404`, `409 STORE_CHANGED` | US-CAT-01 |
| `PATCH /api/vendor/products/{id}/variants/{variantId}` | `{ sku?, attributes?, price_cents?, compare_at_price_cents?, position?, status?, store_id? }` (no stock fields) | `Variant` | `422` (incl. archiving the last active variant of an active product), `404`, `409 STORE_CHANGED` | US-CAT-01, US-CAT-03 |
| `POST /api/vendor/variants/{variantId}/stock-adjustments` | `{ delta (≠ 0), note, store_id? }` | `Variant` | `422` would go below reserved/0, `404`, `409 STORE_CHANGED` | US-CAT-03 AC1 |
| `POST /api/vendor/products/{id}/stock-adjustments` | `{ changes: [{ variant_id, delta, on_hand_seen }], note?, store_id? }` (below) | `StockRow[]` | `422`, `404`, `409 STOCK_CHANGED`, `409 STORE_CHANGED` | US-CAT-03 AC1 |
| `POST /api/vendor/products/{id}/option-renames` | `{ renames: [{ from, to }], store_id? }` (below) | `VendorProduct` | `422`, `404`, `409 PRODUCT_BUSY`, `409 STORE_CHANGED` | US-CAT-01 |
| `POST /api/vendor/products/{id}/images` | multipart `image` (≤ 4 MB, jpeg/png/webp by content), `alt_text?`, `store_id?` | `201 Image` | `422` type/size/spoofed, or a 9th image; `404`, `409 STORE_CHANGED` | US-CAT-02 |
| `PATCH /api/vendor/products/{id}/images/{imageId}` | `{ alt_text?, sort_order?, store_id? }` | `Image` | `422`, `404`, `409 STORE_CHANGED` | US-CAT-02 |
| `DELETE /api/vendor/products/{id}/images/{imageId}` | `{ store_id? }` | `204` (files deleted after commit) | `404`, `409 STORE_CHANGED` | US-CAT-02 |
| `POST /api/vendor/products/{id}/featured-nomination` (P1) | — | `VendorProduct` (`nominated`) | `409 ILLEGAL_TRANSITION` | US-FEAT-01 |
| `GET /api/vendor/inventory/movements` | `?variant_id=&product_id=&on_hand_changed=&page=&per_page=` (below) | `Movement[]`, paginated, newest first | `422` | FR-IN-1 |

Every write that affects public pages dispatches `RevalidateStorefront` after commit.

**The store a change is meant for.** Every product, variant, photo and stock write above takes an
optional `store_id` (integer; a form field on the upload): the `id` of the store the page shows, so
a page left open for a deleted store can't change the next one. An id that isn't the seller's own
store's answers `409 STORE_CHANGED` and changes nothing; a value that isn't an integer answers `422`
on `store_id`. It is checked after sign-in, ownership and suspension, and before the product is
looked up and the other fields are checked. It never selects a store and is not saved. Without it the
change applies to the seller's store.

### Shapes

`VendorProduct` = `{ id, category_id, name, slug, description, status, featured_status, archived_at,
variants, images, created_at, updated_at }`. `variants` is every `Variant`, archived ones too, by
`position`; `images` is every `Image`, by `sort_order`.

`Variant` = `{ id, sku, attributes, options_signature, price_cents, compare_at_price_cents, on_hand,
reserved, available, status, position }`; `available` = `on_hand − reserved`.

`Image` = `{ id, key, urls: { "400", "800", "1600" }, width, height, alt_text, sort_order }`. `id` is
the `{imageId}` of the photo routes.

`StockRow` = `{ variant_id, variant_label, sku, on_hand, reserved, available }`. `variant_label` is as
on cart and order lines (`"Red / M"`, `""` for a product without options).

### Product list

An empty parameter counts as not sent.

| Parameter | Values | Default |
|---|---|---|
| `status` | `draft`, `active`, `archived` | none: every status |
| `stock` | `low`, `sold_out` | none: any stock |
| `q` | text, at most 255 characters | none: no search |
| `sort` | `name`, `name-desc`, `price`, `price-desc`, `stock`, `stock-desc`, `status`, `status-desc` | none: newest first |
| `page` | integer ≥ 1 | `1` |
| `per_page` | integer 1 to 100 | `20` |

Any other value answers `422 VALIDATION_FAILED` on that field.

**Low stock and sold out.** Only an `active` product can be either, and only its `active` variants
count, each by its `available`. `LOW_STOCK_MAX` is `config('commerce.low_stock_max')`, 5.

- `low_stock`: at least one variant has `available` from 1 to `LOW_STOCK_MAX`, whatever the others have.
- `sold_out`: every variant has `available` 0.

A product is never both: variants with 0 and 3 make it low, with 0 and 20 neither. `stock=low` lists
the products with `low_stock: true` and `stock=sold_out` those with `sold_out: true`. `status` and
`stock` both apply, so `status=draft&stock=low` is empty.

**Order.** `name` is in the database's collation. `price` is by `price_from_cents`; a product without
a price comes last in both directions. `stock` is by the product's `available`, fewest first. `status`
is `active`, `draft`, `archived`. Each `-desc` value reverses its order. Without `sort`, and between
products that tie, the newest comes first (`created_at`, then `id`), so pages are stable.

**Search.** `q` matches any part of the product's name or of the SKU of any of its variants, archived
ones too, ignoring case. `%`, `_` and `\` are ordinary characters.

**Answer.** `{ data: VendorProductSummary[], links, meta }`, the usual paginator. `meta.counts` is
`{ all, active, draft, archived, low_stock, sold_out }` (integers): how many of the store's products
that match `q` fall under each. `status`, `stock`, `sort`, `page` and `per_page` don't change them.
`all` is the sum of the three statuses; `low_stock` and `sold_out` products are also counted in
`active`. The list runs a fixed number of queries, whatever the number of products and variants.

`VendorProductSummary` has no `variants` or `images` (`GET /api/vendor/products/{id}` has them):

| Field | Type | Content |
|---|---|---|
| `id`, `category_id`, `name`, `slug`, `description`, `status`, `featured_status`, `archived_at`, `created_at`, `updated_at` | | As on `VendorProduct` |
| `price_from_cents`, `price_to_cents` | integer \| null | Lowest and highest price of the active variants; `null` without one |
| `compare_at_from_cents` | integer \| null | `compare_at_price_cents` of the cheapest active variant (on equal prices, the first by `position`, then `id`) |
| `on_hand`, `reserved`, `available` | integer | Totals over the active variants, `0` without one |
| `variants_count` | integer | Number of active variants |
| `low_stock`, `sold_out` | boolean | As above |
| `image` | `Image` \| null | The first photo (lowest `sort_order`, then `id`) |
| `stock_rows` | `StockRow[]` | One for each active variant, by `position`, then `id` |

### Deleting and archiving a product

**Delete** is for a product no order holds: its variants, photos, stock movements and shoppers' cart
lines go with it, and the image files are deleted after commit. A product with a variant in any order,
whatever the order's status (expired too), answers `409 PRODUCT_IN_ORDERS` and changes nothing. That
includes an order placed while the delete runs.

**Archive** is `PATCH` with `status: "archived"`. It sets `archived_at`; sending it again keeps the
first one. The variants keep their status, stock, SKU and options. `status: "active"` puts the
product on sale again when it has an active variant, otherwise `422` on `status`; `status: "draft"`
needs none. Both clear `archived_at`. A product that the earlier `DELETE` archived has only archived
variants: reactivate one with the variant `PATCH` first.

### Changing a product's stock

`POST /api/vendor/products/{id}/stock-adjustments` changes several variants of one product, all of
them or none.

| Field | Rules |
|---|---|
| `changes` | required, 1 to 50 entries (the limit of active variants) |
| `changes.*.variant_id` | required integer: a variant of this product, active or archived, named once |
| `changes.*.delta` | required integer from −1000000 to 1000000, not 0: send only the rows that change |
| `changes.*.on_hand_seen` | required integer ≥ 0: the `on_hand` the seller was looking at |
| `note` | optional, at most 255 characters; kept on every movement of this change |

- `422 VALIDATION_FAILED`: a field breaks its rule; a repeated `variant_id` is reported on
  `changes.N.variant_id`.
- `404 NOT_FOUND`: the product isn't the store's, or a `variant_id` isn't one of this product's.
- `409 STOCK_CHANGED`: in any row `on_hand` differs from `on_hand_seen`, or `on_hand + delta` is below
  `reserved`. The rows are compared while locked. A change of `reserved` alone doesn't refuse, unless
  the result would fall below it.

The success answer is `200 { data: StockRow[] }`: the changed variants, by `variant_id`, after one
`adjustment` movement each. Sending the same body again answers `409 STOCK_CHANGED`, because
`on_hand` has moved, so a retry doesn't count twice.

`STOCK_CHANGED` carries the current numbers of every requested variant, by `variant_id`:

```json
{
  "code": "STOCK_CHANGED",
  "message": "The stock changed since you looked.",
  "errors": null,
  "details": {
    "variants": [{ "variant_id": 12, "on_hand": 9, "reserved": 2, "available": 7 }]
  }
}
```

### Renaming a product's option names

An option name is a key of `attributes`. `POST /api/vendor/products/{id}/option-renames` renames
names on every variant of the product, archived ones too, in one transaction: all of them or none.
Values don't change and `options_signature` is built again. One variant `PATCH` at a time can't do
this for a product with 3 option names: each is refused for the old names the other variants carry.

| Field | Rules |
|---|---|
| `renames` | required list of 1 to 3 entries |
| `renames.*.from` | required: an option name of at least one variant of this product, active or archived |
| `renames.*.to` | required: 1 to 50 characters without `:` or `|` |

Names are compared without surrounding spaces and ignoring case, as everywhere else. No `from` may
be listed twice, and no `to`. A `to` may not be a name the product already has, unless this request
renames that one away: swapping two names (`A` to `B` and `B` to `A`) and changing only the case
(`color` to `Color`) both work.

- `422 VALIDATION_FAILED`, on `renames`, `renames.N.from` or `renames.N.to`: a rule above is broken,
  or `to` would make a variant's `options_signature` longer than 255 characters.
- `404 NOT_FOUND`: the product isn't the store's.
- `409 PRODUCT_BUSY`: another change holds one of the product's variants, such as a checkout, a cart
  change or a stock change. Nothing changed, and sending it again in a moment works. The server has
  already tried 3 times, 100 ms apart. It never waits for a variant, so a rename can't make a
  checkout fail.

The success answer is `200 VendorProduct`.

### Stock movements

| Parameter | Values |
|---|---|
| `variant_id` | integer ≥ 1 |
| `product_id` | integer ≥ 1: the movements of all this product's variants, archived ones too |
| `on_hand_changed` | `1` keeps only movements that change `on_hand` (`commit`, a sale; `restock`; `adjustment`) and leaves out `reserve` and `release`; `0`, the default, keeps all |
| `page` | integer ≥ 1, default `1` |
| `per_page` | integer 1 to 100, default `20` |

The filters combine. An id that is unknown or another store's matches nothing: `200` with an empty
list.

`Movement` = `{ id, variant_id, order_id, type, on_hand_delta, reserved_delta, on_hand_after,
reserved_after, actor_type, actor_id, note, created_at }`; `order_id`, `actor_id` and `note` may be
`null`.

## Orders

The store's own orders. Another store's order number answers `404 NOT_FOUND`. The order shapes (**The
order**, **One order in full**, `OrderItem`, `OrderAddress`, `OrderHistoryEntry`) are in
[customer.md](customer.md) §Order shapes. For the demo vendor, details of real customers are hidden
(data-model.md §Hidden personal data). The customer's email is never sent to a seller.

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/vendor/orders` | `?status=&payment_status=&fulfillment_status=&q=&sort=&page=&per_page=` (below) | `VendorOrderSummary[]`, paginated, with `meta.counts`, `meta.confirmed_by_delivery` and `meta.next_to_prepare` | `422` | US-ORD-01 AC1 |
| `GET /api/vendor/orders/{number}` | — | `VendorOrder` | `404` | US-ORD-01 |
| `POST /api/vendor/orders/{number}/fulfillment` | `{ to: processing \| shipped \| delivered }` | `VendorOrder` | `404`, `409 ILLEGAL_TRANSITION`, `422` `to` | US-ORD-01 AC2 |
| `POST /api/vendor/orders/{number}/cancel` (P1) | — | `VendorOrder` | `404`, `409 ORDER_NOT_CANCELLABLE`, `403 STORE_NOT_WRITABLE` | US-ORD-03 |

Every endpoint above also answers `401 UNAUTHENTICATED` without a valid token, `403 FORBIDDEN` to a
user without a store and `429 TOO_MANY_REQUESTS`. A seller whose store can't sell reads orders like
any other.

### Order list

An empty parameter counts as not sent.

| Parameter | Values | Default |
|---|---|---|
| `status` | `pending_payment`, `confirmed`, `expired`, `cancelled` | none: every value |
| `payment_status` | `unpaid`, `paid`, `failed`, `refund_pending`, `refunded`, `refund_failed` | none: every value |
| `fulfillment_status` | `unfulfilled`, `processing`, `shipped`, `delivered` | none: every value |
| `q` | text, at most 100 characters once trimmed | none: no search |
| `sort` | `oldest`, `highest`, `lowest` | none: newest first |
| `page` | integer ≥ 1 | `1` |
| `per_page` | integer 1 to 50 | `10` |

Any other value answers `422 VALIDATION_FAILED` on that field. The filters and `q` all apply together.

**Order.** Without `sort`, newest first (`created_at`, then `id`, highest first). `oldest` is the
reverse (lowest first). `highest` and `lowest` are by `grand_total_cents`, and orders with the same
total are listed newest first (`created_at`, then `id`), so pages are stable.

**Search.** `q` matches any part of the order number or of the customer's name, ignoring case. `%`,
`_` and `\` are ordinary characters. For the demo vendor a hidden customer's name never matches.

**Answer.** `{ data: VendorOrderSummary[], links, meta }`, the usual paginator. A page past the last
one has an empty `data`. `meta.total` is the number of orders that match. The three fields below are
about **all of the store's orders**: the filters, `q`, `sort`, `page` and `per_page` don't change them.

| Field | Type | Content |
|---|---|---|
| `meta.counts` | `{ all, pending_payment, confirmed, expired, cancelled }` (integers) | Orders by `status`, and `all` their sum. `all: 0` means the store has never had an order |
| `meta.confirmed_by_delivery` | `{ unfulfilled, processing, shipped, delivered }` (integers) | The `confirmed` orders by `fulfillment_status` |
| `meta.next_to_prepare` | `VendorOrderSummary` \| null | The oldest (`created_at`, then `id`) order that is `confirmed`, `paid` and `unfulfilled`; `null` without one |

The number of queries doesn't grow with the number of orders.

**`VendorOrderSummary`**: the fields of **The order**, and

| Field | Type | Content |
|---|---|---|
| `customer_name` | string | |
| `ship_city` | string | `shipping_address.city`, never hidden |
| `grand_total_cents` | integer | |
| `item_count` | integer | Units ordered: the sum of the lines' `quantity` |
| `first_item` | `{ product_name: string, image }` | The first line (lowest line id); `image` as on `OrderItem` |

### Order details

**`VendorOrder`**: the fields of **The order** and of **One order in full**, and

| Field | Type | Content |
|---|---|---|
| `customer_name` | string | |
| `platform_fee_cents` | integer | The platform's fee, fixed at checkout. The platform keeps it only for an order that stays `confirmed` |
| `fee_base_cents` | integer | What the fee was taken from: `subtotal_cents − discount_cents` |
| `vendor_share_cents` | integer | `grand_total_cents − platform_fee_cents`: what the order earns or would earn the store. Sent for every order, so the three statuses say whether it is earned |
| `available_at` | string \| null | The `available_at` of the order's `sale_credit` ledger entry, which may be past; `null` when nothing was credited |
| `reversed_share_cents` | integer \| null | What was taken back, as a positive number: the order's `refund_debit` ledger entry; `null` without one. A cancelled order whose payment was refused (`AMOUNT_MISMATCH`) was never credited, so it has none |
| `reversed_at` | string \| null | When it was taken back (the entry's `created_at`) |
| `restocked_at` | string \| null | When the items went back into stock (the order's first `restock` stock movement) |
| `newer_number`, `older_number` | string \| null | The store's order placed just after and just before this one (`created_at`, then `id`), whatever their status; `null` at either end |

`OrderHistoryEntry` is sent as it is: a seller learns the kind of actor, never a person's name. A
`customer` entry is the customer in `customer_name`.

### Moving delivery on

`to` is required: `processing`, `shipped` or `delivered`. Anything else is `422 VALIDATION_FAILED` on
`to`. The order must be `confirmed` and `to` the next step after its `fulfillment_status`
(`unfulfilled` → `processing` → `shipped` → `delivered`). Sending the step the order is already at
answers `200` and changes nothing. An order that isn't `confirmed`, a skipped step and a step back
answer `409 ILLEGAL_TRANSITION`. Reaching `shipped` and `delivered` sets `shipped_at` and
`delivered_at`; no email is sent yet.

A suspended store still moves delivery on (FR-ST-4). The demo seller can.

### Cancelling

The rules, the repeat and every error are in [customer.md](customer.md) §Cancelling a paid order. A
suspended store can't cancel (`403 STORE_NOT_WRITABLE`): the customer or an admin still can
(US-STORE-04 AC3). The demo seller can.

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
