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
| `POST /api/stores` (customer group; throttle `store-registration`) | `{ name (≤ 20), slug, description (≤ 2000), theme? }`; all but `theme` required | `201 VendorStore` (`pending`) | `403 DEMO_RESTRICTED` or `DEMO_READ_ONLY` (demo logins), `422 STORE_ALREADY_EXISTS`, `422` slug taken/invalid or `theme` | US-STORE-01 |
| `GET /api/store-slugs/{slug}` (customer group; throttle `store-slug-check`) | — | `{ slug, available, suggestion }` | `401`, `422` slug invalid, `429` | US-STORE-01 |
| `GET /api/vendor/store` | — | `VendorStore` | — | US-STORE-03 |
| `PATCH /api/vendor/store` | `{ name?, description?, theme?: { primary_color, font }, store_id? }` | `VendorStore`; works while pending or rejected. `slug` is not accepted | `422`, `403 STORE_NOT_WRITABLE`, `409 STORE_CHANGED` | US-STORE-01, US-PAGE-02 |
| `POST /api/vendor/store/resubmit` | `{ store_id? }` | `VendorStore` (`pending`) | `409 STORE_CHANGED`, `409 ILLEGAL_TRANSITION`, `429 RESUBMIT_LIMIT_REACHED` with `Retry-After` | US-STORE-03 |
| `POST /api/vendor/store/logo` | multipart `logo` (≤ 2 MB, jpeg/png/webp by content), `store_id?` | `VendorStore` | `403 DEMO_RESTRICTED`, `422`, `409 STORE_CHANGED` | US-STORE-06 |
| `DELETE /api/vendor/store/logo` | `{ store_id? }` | `VendorStore` | `403 DEMO_RESTRICTED`, `422`, `409 STORE_CHANGED` | US-STORE-06 |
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
| `POST /api/vendor/products/{id}/images` | multipart `image` (≤ 4 MB, jpeg/png/webp by content), `alt_text?`, `store_id?` | `201 Image` | `403 DEMO_RESTRICTED`; `422` type/size/spoofed, or a 9th image; `404`, `409 STORE_CHANGED` | US-CAT-02 |
| `PATCH /api/vendor/products/{id}/images/{imageId}` | `{ alt_text?, sort_order?, store_id? }` | `Image` | `422`, `404`, `409 STORE_CHANGED` | US-CAT-02 |
| `DELETE /api/vendor/products/{id}/images/{imageId}` | `{ store_id? }` | `204` (files deleted after commit) | `403 DEMO_RESTRICTED`, `404`, `409 STORE_CHANGED` | US-CAT-02 |
| `POST /api/vendor/products/{id}/featured-nomination` (P1) | `{ store_id? }` (below) | `VendorProduct` (`nominated`) | `404`, `422`, `409 ILLEGAL_TRANSITION`, `409 STORE_CHANGED`, `403 STORE_NOT_WRITABLE`, `403 DEMO_RESTRICTED` | US-FEAT-01 |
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
ones too, ignoring case. `%`, `_` and `\` are ordinary characters. For the name, not the SKU, both
sides are normalized first (data-model.md §Product); a `q` with nothing left then matches no name.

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

### Requesting featuring

`POST /api/vendor/products/{id}/featured-nomination` asks an admin to show the product on the home
page ([admin.md](admin.md) §Featured products). It takes the optional `store_id` above and nothing
else. It moves `featured_status` from `none` or `rejected` to `nominated`, only for an `active`
product in an `active` store (a sandbox store's never), saves the request's date, clears the featured
date and the reviewer, and answers the `VendorProduct`. A request refreshes no public page.

A refused request changes nothing:

| Answer | When |
|---|---|
| `403 STORE_NOT_WRITABLE` | The store is suspended |
| `409 STORE_CHANGED` | `store_id` isn't the seller's own store's |
| `422 VALIDATION_FAILED` | `store_id` isn't an integer |
| `404 NOT_FOUND` | No such product, or another store's |
| `409 ILLEGAL_TRANSITION` | The store is `pending` or `rejected`, the product is `draft` or `archived`, or `featured_status` is already `nominated` or `approved` |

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

The store's own coupons. A coupon id that is unknown or another store's answers `404 NOT_FOUND`.
Money is integer cents, a percentage is in basis points (`1000` is 10%) and times are ISO-8601 UTC.
How a coupon works for the shopper is in [customer.md](customer.md) §Coupons at checkout.

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/vendor/coupons` | `?status=&q=&sort=&page=&per_page=` (below) | `Coupon[]`, paginated, with `meta.counts`, `meta.total_all`, `meta.now`, `meta.newest_active`, `meta.last_use` and `meta.preview` | `422` | US-CPN-01 |
| `POST /api/vendor/coupons` | `{ code, type, amount_cents?, percent_bps?, min_subtotal_cents?, starts_at?, expires_at?, usage_limit?, is_active, store_id? }` | `201 Coupon` | `422`, `403 STORE_NOT_WRITABLE`, `409 STORE_CHANGED`, `409 COUPON_CODE_TAKEN` | US-CPN-01 |
| `GET /api/vendor/coupons/{id}` | — | `Coupon` with `last_used_at` | `404` | US-CPN-01 |
| `PATCH /api/vendor/coupons/{id}` | `{ amount_cents?, percent_bps?, min_subtotal_cents?, starts_at?, expires_at?, usage_limit?, is_active?, store_id? }` | `Coupon` | `422`, `404`, `403 STORE_NOT_WRITABLE`, `409 STORE_CHANGED`, `422 COUPON_LIMIT_TOO_LOW` | US-CPN-01 |
| `DELETE /api/vendor/coupons/{id}` | `{ store_id? }` | `204`, or `200 Coupon` when it was turned off instead | `404`, `403 STORE_NOT_WRITABLE`, `409 STORE_CHANGED` | US-CPN-01 |
| `GET /api/vendor/coupons/example` | `?type=&amount_cents=&percent_bps=&min_subtotal_cents=&coupon_id=` (below) | `CouponExample` | `422`, `404` | US-CPN-01 |

Every endpoint above also answers `401 UNAUTHENTICATED` without a valid token, `403 FORBIDDEN` to a
user without a store and `429 TOO_MANY_REQUESTS`.

**Store status.** A pending or rejected store does everything here. A suspended store reads the list,
one coupon and the example, and every change answers `403 STORE_NOT_WRITABLE`. The demo seller changes
the demo store's coupons.

**The store a change is meant for.** `POST`, `PATCH` and `DELETE` take an optional `store_id`, the `id`
of the store the page shows. It works as on the product writes (§Catalog): an id that isn't the
seller's own store's answers `409 STORE_CHANGED` and changes nothing, a value that isn't an integer
answers `422` on `store_id`, and it is checked after sign-in, ownership and suspension, before the
coupon is looked up and the other fields are checked.

### The coupon

**`Coupon`**. Every field is always sent.

| Field | Type | Content |
|---|---|---|
| `id` | integer | |
| `code` | string | 3 to 40 of `A`–`Z`, `0`–`9`, `-` and `_`; unique in the store |
| `type` | `fixed` \| `percentage` | |
| `amount_cents` | integer \| null | The amount off of a `fixed` coupon; `null` for `percentage` |
| `percent_bps` | integer \| null | The percentage off of a `percentage` coupon; `null` for `fixed` |
| `min_subtotal_cents` | integer \| null | The subtotal before the discount that a cart needs; `null` without a minimum |
| `starts_at`, `expires_at` | string \| null | The first and the last second the coupon works; `null` without that end |
| `usage_limit` | integer \| null | How many orders may hold the coupon; `null` without a limit |
| `used_count` | integer | The orders that hold it: waiting for payment, confirmed and cancelled. An expired order gave its use back |
| `is_active` | boolean | The seller's switch |
| `status` | `active` \| `scheduled` \| `limit_reached` \| `expired` \| `off` | Where the coupon stands now (below); never stored |

**`status`** is the first line that fits. The server's time is cut to whole seconds, and both ends of
the date window count: at `starts_at` and at `expires_at` the coupon still works.

| `status` | When |
|---|---|
| `off` | `is_active` is `false` |
| `expired` | now is after `expires_at` |
| `limit_reached` | `used_count` has reached `usage_limit` |
| `scheduled` | now is before `starts_at` |
| `active` | everything else |

```json
{
  "id": 6,
  "code": "KILN10",
  "type": "percentage",
  "amount_cents": null,
  "percent_bps": 1000,
  "min_subtotal_cents": 5000,
  "starts_at": "2026-11-20T00:00:00+00:00",
  "expires_at": "2026-12-31T23:59:59+00:00",
  "usage_limit": 50,
  "used_count": 4,
  "is_active": true,
  "status": "active"
}
```

### Coupon list

An empty parameter counts as not sent.

| Parameter | Values | Default |
|---|---|---|
| `status` | `active`, `scheduled`, `limit_reached`, `expired`, `off` | none: every status |
| `q` | text, at most 100 characters once trimmed | none: no search |
| `sort` | `used`, `used-desc`, `ends`, `ends-desc` | none: newest first |
| `page` | integer ≥ 1 | `1` |
| `per_page` | integer 1 to 100 | `10` |

Any other value answers `422 VALIDATION_FAILED` on that field. `status` and `q` apply together.

**Order.** `used` is by `used_count`, fewest first. `ends` is by `expires_at`, earliest first. Each
`-desc` value reverses its order, and a coupon without an end date comes last in both directions.
Without `sort`, and between coupons that tie, the newest comes first (`created_at`, then `id`), so
pages are stable.

**Search.** `q` matches any part of the code, ignoring case. `%`, `_` and `\` are ordinary characters.

**Answer.** `{ data: Coupon[], links, meta }`, the usual paginator. A page past the last one has an
empty `data`. `meta.total` is the number of coupons that match. The fields below are about **all of the
store's coupons**: `status`, `q`, `sort`, `page` and `per_page` don't change them.

| Field | Type | Content |
|---|---|---|
| `meta.counts` | `{ active, scheduled, limit_reached, expired, off }` (integers) | The coupons by `status` |
| `meta.total_all` | integer | All of the store's coupons; `0` means it has none |
| `meta.now` | string | The moment the statuses are worked out for |
| `meta.newest_active` | `Coupon` \| null | The newest (`created_at`, then `id`) coupon whose `status` is `active` |
| `meta.last_use` | `CouponLastUse` \| null | The newest order with any coupon of the store (below); `null` before the first one |
| `meta.preview` | `CouponPreview` \| null | What shoppers see at checkout (below); `null` only when the store has no coupons |

The number of queries doesn't grow with the number of coupons or orders.

**`CouponLastUse`**: the newest (`created_at`, then `id`) order with a coupon that didn't expire.

| Field | Type | Content |
|---|---|---|
| `coupon` | `Coupon` | The order's coupon, as it is now |
| `order_number` | string | |
| `placed_at` | string | The order's `created_at` |
| `customer_name` | string | For the demo vendor, a real customer's name is hidden, as on orders (data-model.md §Hidden personal data) |
| `discount_cents` | integer | The order's discount |
| `items` | `OrderItem[]` | As in [customer.md](customer.md) §Order shapes |

**`CouponPreview`**: one coupon at checkout. With a `last_use`, it shows that order's coupon and totals.
Before the first use it shows `newest_active`, or the newest coupon when none is active, on a cart made
from the store's products (§The example cart).

| Field | Type | Content |
|---|---|---|
| `coupon` | `Coupon` | |
| `kind` | `order` \| `example` \| `no_products` \| `below_minimum` | |
| `totals` | `{ subtotal_cents, discount_cents, shipping_cents, tax_cents, grand_total_cents }` | Only for `order` (the order's own totals) and `example` (the example cart with the coupon) |
| `min_subtotal_cents` | integer | Only for `below_minimum` |

```json
{
  "data": [
    { "id": 6, "code": "KILN10", "type": "percentage", "amount_cents": null, "percent_bps": 1000,
      "min_subtotal_cents": 5000, "starts_at": "2026-11-20T00:00:00+00:00",
      "expires_at": "2026-12-31T23:59:59+00:00", "usage_limit": 50, "used_count": 4,
      "is_active": true, "status": "active" }
  ],
  "links": { "first": "...", "last": "...", "prev": null, "next": null },
  "meta": {
    "current_page": 1, "last_page": 1, "per_page": 10, "total": 1,
    "counts": { "active": 2, "scheduled": 1, "limit_reached": 1, "expired": 1, "off": 1 },
    "total_all": 6,
    "now": "2026-12-27T14:30:00+00:00",
    "newest_active": { "id": 6, "code": "KILN10", "type": "percentage", "amount_cents": null,
      "percent_bps": 1000, "min_subtotal_cents": 5000, "starts_at": "2026-11-20T00:00:00+00:00",
      "expires_at": "2026-12-31T23:59:59+00:00", "usage_limit": 50, "used_count": 4,
      "is_active": true, "status": "active" },
    "last_use": {
      "coupon": { "id": 6, "code": "KILN10", "type": "percentage", "amount_cents": null,
        "percent_bps": 1000, "min_subtotal_cents": 5000, "starts_at": "2026-11-20T00:00:00+00:00",
        "expires_at": "2026-12-31T23:59:59+00:00", "usage_limit": 50, "used_count": 4,
        "is_active": true, "status": "active" },
      "order_number": "CH-000120",
      "placed_at": "2026-12-26T16:05:00+00:00",
      "customer_name": "Mona Hassan",
      "discount_cents": 3220,
      "items": [
        { "product_id": 41, "variant_id": 90, "product_name": "Dinner plates, set of 4",
          "variant_label": "", "sku": "PLATE-4", "unit_price_cents": 7200, "quantity": 4,
          "line_total_cents": 28800, "product_slug": "dinner-plates-set-of-4", "image": null },
        { "product_id": 44, "variant_id": 97, "product_name": "Ramen bowl", "variant_label": "",
          "sku": "RAMEN-1", "unit_price_cents": 3400, "quantity": 1, "line_total_cents": 3400,
          "product_slug": "ramen-bowl", "image": null }
      ]
    },
    "preview": {
      "coupon": { "id": 6, "code": "KILN10", "type": "percentage", "amount_cents": null,
        "percent_bps": 1000, "min_subtotal_cents": 5000, "starts_at": "2026-11-20T00:00:00+00:00",
        "expires_at": "2026-12-31T23:59:59+00:00", "usage_limit": 50, "used_count": 4,
        "is_active": true, "status": "active" },
      "kind": "order",
      "totals": { "subtotal_cents": 32200, "discount_cents": 3220, "shipping_cents": 1500,
        "tax_cents": 4057, "grand_total_cents": 34537 }
    }
  }
}
```

### One coupon

`GET /api/vendor/coupons/{id}` answers `{ data: Coupon }` with one field more:

| Field | Type | Content |
|---|---|---|
| `last_used_at` | string \| null | When the newest order with this coupon that didn't expire was placed; `null` without one |

```json
{
  "data": {
    "id": 6, "code": "KILN10", "type": "percentage", "amount_cents": null, "percent_bps": 1000,
    "min_subtotal_cents": 5000, "starts_at": "2026-11-20T00:00:00+00:00",
    "expires_at": "2026-12-31T23:59:59+00:00", "usage_limit": 50, "used_count": 4,
    "is_active": true, "status": "active", "last_used_at": "2026-12-26T16:05:00+00:00"
  }
}
```

### Adding a coupon

| Field | Rules |
|---|---|
| `code` | required. Outer spaces are removed and letters become capitals; then it must be 3 to 40 of `A`–`Z`, `0`–`9`, `-` and `_` |
| `type` | required: `fixed` or `percentage` |
| `amount_cents` | required for `fixed`: integer from 1 to 10000000000. For `percentage`, left out or `null` |
| `percent_bps` | required for `percentage`: integer from 1 to 10000. For `fixed`, left out or `null` |
| `min_subtotal_cents` | optional or `null`: integer from 0 to 10000000000 |
| `starts_at`, `expires_at` | optional or `null`: an ISO-8601 time with `Z` or an offset, years 2000 to 9999. Saved in UTC, without the fraction of a second. With both, `expires_at` must be after `starts_at`, otherwise `422` on `expires_at`. A time in the past is allowed |
| `usage_limit` | optional or `null`: integer from 1 to 1000000 |
| `is_active` | required boolean |

The page sends the start of the first day and the end of the last day in the seller's time zone
(`23:59:59.999`, saved as `23:59:59`), so the whole end day counts.

A code the store already has, whatever that coupon's status, answers `409 COUPON_CODE_TAKEN`. Two
requests with one code at once give one `201` and one `409`, so sending again after a lost answer
never makes a second coupon. Another store may use the same code, and a deleted coupon's code is free
again.

```json
{
  "code": "kiln10",
  "type": "percentage",
  "percent_bps": 1000,
  "min_subtotal_cents": 5000,
  "starts_at": "2026-11-20T00:00:00.000Z",
  "expires_at": "2026-12-31T23:59:59.999Z",
  "usage_limit": 50,
  "is_active": true,
  "store_id": 3
}
```

The success answer is `201 { data: Coupon }`, with `used_count` 0.

### Changing a coupon

`PATCH` changes only the fields that are sent. The rules are those of adding.

- `null` clears `min_subtotal_cents`, `starts_at`, `expires_at` and `usage_limit`. The value field of
  the coupon's type and `is_active` can't be `null`: `422`.
- `code` and `type` are not accepted: sent, they are ignored. The other type's value field may be sent
  only as `null`, which changes nothing; a number answers `422` on it.
- The dates are checked together with the saved ones: `expires_at` must be after `starts_at`, otherwise
  `422` on `expires_at`, also when only `starts_at` was sent.
- A `usage_limit` below the coupon's uses answers `422 COUPON_LIMIT_TOO_LOW`, and `details.used_count`
  holds the number. The two are compared while the coupon is locked. A limit equal to the uses is
  allowed.

A refused request changes nothing. A change applies to new checkouts: orders keep the code and the
discount they were placed with.

```json
{ "usage_limit": 3, "store_id": 3 }
```

```json
{
  "code": "COUPON_LIMIT_TOO_LOW",
  "message": "This coupon was already used 4 times.",
  "errors": null,
  "details": { "used_count": 4 }
}
```

The success answer is `200 { data: Coupon }`, such as for `{ "is_active": false }`:

```json
{
  "data": {
    "id": 6, "code": "KILN10", "type": "percentage", "amount_cents": null, "percent_bps": 1000,
    "min_subtotal_cents": 5000, "starts_at": "2026-11-20T00:00:00+00:00",
    "expires_at": "2026-12-31T23:59:59+00:00", "usage_limit": 50, "used_count": 4,
    "is_active": false, "status": "off"
  }
}
```

### Deleting a coupon

A coupon that no order ever pointed to is deleted: `204`, and its code is free again. A coupon that any
order points to, an expired one included, is kept and turned off instead: `200 { data: Coupon }` with
`is_active: false`. So a coupon with `used_count` 0 can also be turned off instead of deleted. Asking
again answers `200` the same way.

```json
{ "store_id": 3 }
```

```json
{
  "data": {
    "id": 4, "code": "NEWYEAR15", "type": "percentage", "amount_cents": null, "percent_bps": 1500,
    "min_subtotal_cents": 6000, "starts_at": "2027-01-01T00:00:00+00:00",
    "expires_at": "2027-01-10T23:59:59+00:00", "usage_limit": 100, "used_count": 0,
    "is_active": false, "status": "off"
  }
}
```

### The example cart

`GET /api/vendor/coupons/example` shows one cart without and with a discount, so the form can follow
what the seller types. It saves nothing. It is a `GET` because a suspended store may look at it.

| Parameter | Rules |
|---|---|
| `type` | required: `fixed` or `percentage` |
| `amount_cents` | required for `fixed`: integer from 1 to 10000000000. Not sent for `percentage` |
| `percent_bps` | required for `percentage`: integer from 1 to 10000. Not sent for `fixed` |
| `min_subtotal_cents` | optional: integer from 0 to 10000000000 |
| `coupon_id` | optional integer: the saved coupon the form shows, so its last order is used |

An empty parameter counts as not sent. A broken rule answers `422 VALIDATION_FAILED` on that
parameter, and a `coupon_id` that is unknown or another store's answers `404 NOT_FOUND`. The rules in
the query are used, not the saved ones; the dates, the limit and the switch play no part.

**Which cart.** The items and prices of the coupon's newest order that didn't expire. Without
`coupon_id` or such an order: the store's newest (`created_at`, then `id`) `active` product, its first
active variant (`position`, then `id`) at today's price, in the smallest quantity from 1 to 10 that
reaches `min_subtotal_cents`. Stock doesn't matter.

**Answer.** `{ data: CouponExample }`, one of four cases by `kind`:

| `kind` | When | Other fields |
|---|---|---|
| `cart` | There is a cart that reaches the minimum | `order_number` (`null` for a cart made from the products), `items`, `without`, `with`, `shipping`, `difference_cents` |
| `order_below_minimum` | The coupon's last order is below `min_subtotal_cents` | `order_number`, `items`, `subtotal_cents`, `min_subtotal_cents` |
| `no_products` | No order to show and no active product | — |
| `below_minimum` | 10 pieces of the product don't reach the minimum | `min_subtotal_cents` |

- **`items`**: `{ variant_id, product_name, variant_label, quantity, line_total_cents, image }[]`, as on
  `OrderItem`.
- **`without`, `with`**: `{ totals, items_after_discount_cents, vendor_share_cents }`. `totals` is
  `{ subtotal_cents, discount_cents, shipping_cents, tax_cents, grand_total_cents }`, and
  `vendor_share_cents` is the total minus the platform's fee. Both are computed with today's rules, as
  checkout computes them, so they can differ from what an older order paid.
- **`shipping`**: `lost` when shipping is free without the discount and charged with it, `free` when it
  is free with the discount, otherwise `charged`.
- **`difference_cents`**: `with.totals.grand_total_cents` minus `without.totals.grand_total_cents`. It
  is positive when the discount brings back more shipping than it takes off.

`GET /api/vendor/coupons/example?type=percentage&percent_bps=1000&min_subtotal_cents=5000&coupon_id=6`

```json
{
  "data": {
    "kind": "cart",
    "order_number": "CH-000120",
    "items": [
      { "variant_id": 90, "product_name": "Dinner plates, set of 4", "variant_label": "",
        "quantity": 4, "line_total_cents": 28800, "image": null },
      { "variant_id": 97, "product_name": "Ramen bowl", "variant_label": "", "quantity": 1,
        "line_total_cents": 3400, "image": null }
    ],
    "without": {
      "totals": { "subtotal_cents": 32200, "discount_cents": 0, "shipping_cents": 0,
        "tax_cents": 4508, "grand_total_cents": 36708 },
      "items_after_discount_cents": 32200,
      "vendor_share_cents": 35098
    },
    "with": {
      "totals": { "subtotal_cents": 32200, "discount_cents": 3220, "shipping_cents": 1500,
        "tax_cents": 4057, "grand_total_cents": 34537 },
      "items_after_discount_cents": 28980,
      "vendor_share_cents": 33088
    },
    "shipping": "lost",
    "difference_cents": -2171
  }
}
```

The other three cases:

```json
{ "data": { "kind": "order_below_minimum", "order_number": "CH-000120",
    "items": [{ "variant_id": 97, "product_name": "Ramen bowl", "variant_label": "", "quantity": 1,
      "line_total_cents": 3400, "image": null }],
    "subtotal_cents": 3400, "min_subtotal_cents": 5000 } }
```

```json
{ "data": { "kind": "no_products" } }
```

```json
{ "data": { "kind": "below_minimum", "min_subtotal_cents": 500000 } }
```

## Landing page (P1 builder; draft read is P0)

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/vendor/page` | — | `VendorPage` and `goods` (below) | — | US-PAGE-01 |
| `PUT /api/vendor/page/draft` | `{ store_id?, draft_version_seen, sections: [{ id, type, props }] }` (below) | `VendorPage` | `422`, `403 STORE_NOT_WRITABLE`, `409 STORE_CHANGED`, `409 PAGE_CHANGED` | US-PAGE-01 AC2, AC4 |
| `POST /api/vendor/page/publish` | `{ store_id?, draft_version_seen }` (below) | `VendorPage` | `422`, `403 STORE_NOT_WRITABLE`, `409 STORE_CHANGED`, `409 PAGE_CHANGED` | US-PAGE-01 AC3 |

Every endpoint above also answers `401 UNAUTHENTICATED` without a valid token, `403 FORBIDDEN` to a
user without a store and `429 TOO_MANY_REQUESTS`. A suspended store reads its page but can't save or
publish it. A pending or rejected store saves and publishes. The demo seller changes the demo store's
page.

**`VendorPage`**

| Field | Type | Content |
|---|---|---|
| `draft_sections` | section[] | The draft, in the stored form (data-model.md §StorePage) |
| `published_sections` | section[] | What shoppers see, in the stored form |
| `schema_version` | integer | `1` |
| `published_at` | string \| null | When the page was last published; `null` if never |
| `draft_version` | integer | Starts at 1 and grows by 1 with each change to the draft. Publishing doesn't change it |
| `draft_saved_at` | string \| null | When the draft was last saved. A new store's default page is saved and published when the store is created |
| `is_published_by_seller` | boolean | `true` once the page was published again after the store opened (below) |

A store without a page row gets an empty page that was never published: both section lists `[]`,
`schema_version` 1, `published_at` `null`, `draft_version` 1, `draft_saved_at` `null`,
`is_published_by_seller` `false`. Reading creates no row.

**`is_published_by_seller`** is `true` when `published_at` is later than the moment the page's row was
created. Both times are kept to the second. A new store's default page has the two together, so it
reads `false`, and publishing it unchanged changes nothing (§Publishing). The first publish that
changes the published page makes it `true`, and it stays `true`. The seeders publish some sample
pages themselves, and those can read `true` too.

### The goods

`GET /api/vendor/page` answers `VendorPage` with `goods`, what the builder's fields and previews show.
The two writes answer without it.

A **pick** is a product id in `featured_products.product_ids`, a category id in
`categories_grid.category_ids`, or a photo's key in `hero.image_key` or `text_image.image_key`. The
picks of both the draft and the published page count, because "Discard changes" brings the published
page back. A pick that was deleted appears in none of the lists.

| `goods` field | Type | Content |
|---|---|---|
| `products` | `ProductCard[]` ([public.md](public.md)) | Active products, newest first (`id`, highest first): the newest 200, and every picked active product, even if it is older than those 200 |
| `categories` | `{ id: integer, slug: string, name: string, name_ar: string, product_ids: integer[] }[]` | The categories of the products in `products`, in the order of the platform's category tree |
| `photos` | `{ image_key: string, urls, width: integer, height: integer, alt_text: string \| null, product_id: integer, product_name: string }[]` | Product photos (below) |
| `hidden_products` | `{ id: integer, name: string, status: "draft" \| "archived", image }[]` | Picked products that still exist in this store but aren't active, by `id`, highest first. `image` as in `ProductCard` |
| `unused_categories` | `{ id: integer, slug: string, name: string, name_ar: string }[]` | Picked categories that exist but aren't in `categories` (no product in `products` is in it, or it is inactive), in the order of the category tree |

- **`categories`** is built only from the products in `products`, so a count always matches what the
  filter shows. A category that is inactive, or whose parent is, is left out. `product_ids` is in the
  order of `products`. The tree's order is that of `GET /api/categories`: parents, then each parent's
  children, both by `sort_order`, then `name`.
- **`photos`** holds every photo of the products in `products`, and every photo that the draft or the
  published page uses, whatever the status of its product: a photo shows as long as it exists.
  `image_key` is the product image's object key, the value a section stores in `image_key`. `urls` is
  as on `Image`. Order: the order of `products`, then the photo's `sort_order`, then `id`. The photos
  of products that aren't in `products` come last: newer product first, then `sort_order`, then `id`.

The number of queries doesn't grow with the number of products, categories or sections.

```json
{
  "data": {
    "draft_sections": [
      { "id": "0b7c1e0a-4d2f-4c7e-9a1b-2f3c4d5e6f70", "type": "hero",
        "props": { "heading": "Acme", "subheading": "Cups made by hand.",
                   "image_key": "products/3/5f0d6c1e-8a2b-4f3d-9c4e-1a2b3c4d5e6f" } },
      { "id": "1c8d2f1b-5e30-4d8f-8b2c-3a4d5e6f7081", "type": "featured_products",
        "props": { "heading": "Our favourites", "product_ids": [41, 27] } },
      { "id": "2d9e302c-6f41-4e90-9c3d-4b5e6f708192", "type": "categories_grid",
        "props": { "category_ids": [12, 15] } },
      { "id": "3eaf413d-7052-4fa1-ad4e-5c6f708192a3", "type": "text_image",
        "props": { "body": "Fired in our own kiln.",
                   "image_key": "products/3/7a1e8b2c-9d3f-4a5b-8c6d-2e3f4a5b6c7d",
                   "image_side": "left" } },
      { "id": "4fb0524e-8163-40b2-be5f-6d708192a3b4", "type": "product_grid",
        "props": { "heading": "All products", "show_filter": true } }
    ],
    "published_sections": [
      { "id": "0b7c1e0a-4d2f-4c7e-9a1b-2f3c4d5e6f70", "type": "hero",
        "props": { "heading": "Acme", "subheading": "Cups made by hand." } },
      { "id": "4fb0524e-8163-40b2-be5f-6d708192a3b4", "type": "product_grid",
        "props": { "heading": "All products", "show_filter": true } }
    ],
    "schema_version": 1,
    "published_at": "2026-12-20T09:00:00+00:00",
    "draft_version": 4,
    "draft_saved_at": "2026-12-27T14:30:00+00:00",
    "is_published_by_seller": true,
    "goods": {
      "products": [
        { "id": 41, "slug": "blue-mug", "name": "Blue mug", "price_from_cents": 1800,
          "compare_at_from_cents": null,
          "image": { "urls": { "400": "...", "800": "...", "1600": "..." },
                     "width": 1200, "height": 900, "alt_text": "A blue mug" },
          "store": { "slug": "acme", "name": "Acme", "theme": {} },
          "default_variant_id": 90, "has_options": false },
        { "id": 38, "slug": "white-mug", "name": "White mug", "price_from_cents": 1600,
          "compare_at_from_cents": null, "image": null,
          "store": { "slug": "acme", "name": "Acme", "theme": {} },
          "default_variant_id": null, "has_options": false }
      ],
      "categories": [
        { "id": 12, "slug": "mugs", "name": "Mugs", "name_ar": "أكواب", "product_ids": [41, 38] }
      ],
      "photos": [
        { "image_key": "products/3/5f0d6c1e-8a2b-4f3d-9c4e-1a2b3c4d5e6f",
          "urls": { "400": "...", "800": "...", "1600": "..." }, "width": 1200, "height": 900,
          "alt_text": "A blue mug", "product_id": 41, "product_name": "Blue mug" },
        { "image_key": "products/3/7a1e8b2c-9d3f-4a5b-8c6d-2e3f4a5b6c7d",
          "urls": { "400": "...", "800": "...", "1600": "..." }, "width": 900, "height": 900,
          "alt_text": null, "product_id": 27, "product_name": "Old teapot" }
      ],
      "hidden_products": [
        { "id": 27, "name": "Old teapot", "status": "archived",
          "image": { "urls": { "400": "...", "800": "...", "1600": "..." },
                     "width": 900, "height": 900, "alt_text": null } }
      ],
      "unused_categories": [
        { "id": 15, "slug": "bowls", "name": "Bowls", "name_ar": "أوعية" }
      ]
    }
  }
}
```

### Writing the page

**The store a change is meant for.** Both writes take an optional `store_id`, the `id` of the store
the page shows. It works as on the product writes (§Catalog): another value answers
`409 STORE_CHANGED`. A suspended store gets `403 STORE_NOT_WRITABLE`.

**`draft_version_seen`** is a required integer in both writes: the `draft_version` the page last read
or was answered with. A missing or non-integer value answers `422` on `draft_version_seen`. This and
every id of a pick are JSON numbers: `"4"` is refused.

### Saving the draft

`PUT /api/vendor/page/draft` replaces the whole draft. The public page doesn't change.

`sections` must be sent. It is a list of at most 20 sections and may be `[]`. The section types,
their fields, limits and picks are in data-model.md §StorePage. The draft is saved in the stored form
there: texts trimmed, an optional field that is missing, `null` or blank left out of `props` (never
`null`), `show_filter` always present, ids as integers.

**Error keys** of `422 VALIDATION_FAILED`. `N` is the section's position in `sections` and `M` the
position in a list, both from 0.

| Key | When |
|---|---|
| `sections` | Missing, not a list, or more than 20 sections |
| `sections.N.id` | Not a UUID, or used twice in the page |
| `sections.N.type` | Missing or unknown |
| `sections.N.props.field` | A field breaks its rule, such as `sections.0.props.heading` or `sections.2.props.items.0.answer`. A button with only one of `cta_label` and `cta_href` is reported on the missing one |
| `sections.N.props.product_ids.M`, `sections.N.props.category_ids.M`, `sections.N.props.image_key` | A pick isn't allowed; for an id, also when it isn't a positive integer or is listed twice |

Another store's product or photo and one that doesn't exist get the same key and the same message.
They answer `422`, not `404`, because they are values in the body.

**Order of checks.** The shape rules (everything except the picks) run first. Then, in one
transaction:

1. The page's row is created if it is missing, and locked.
2. If the sent sections, in the stored form, equal the stored draft: `200`, nothing changes, whatever
   `draft_version_seen` is. So sending a request again is safe. The comparison ignores the order of
   the keys in an object, and is strict about types and about the order of sections and list items.
3. `draft_version_seen` differs from `draft_version`: `409 PAGE_CHANGED`, nothing changes.
4. The picks are checked against the locked row: `422`.
5. The draft is saved, `draft_version` grows by 1 and `draft_saved_at` is set to now.

`PAGE_CHANGED` has no `details`.

### Publishing

`POST /api/vendor/page/publish` copies the draft to the published page. It locks the row first. A
store without a row has `draft_version` 1 and an empty draft, and gets no row.

1. `draft_version_seen` differs from `draft_version`: `409 PAGE_CHANGED`, nothing changes.
2. The draft is empty: `422 VALIDATION_FAILED` on `sections`.
3. The page was published before and the draft equals the published page: `200`, nothing changes,
   `published_at` stays and no refresh is queued.
4. Otherwise the draft becomes the published page, `published_at` is set to now and the refresh of
   this store's public pages is queued after commit. `draft_version` doesn't change.

Publishing replaces the old version for good.

## Newsletter subscribers (P1)

The people on the store's list now: they signed up ([public.md](public.md) §Newsletter) and haven't
unsubscribed. The seller reads and exports them; CommerceHub never sends to them.

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/vendor/newsletter-subscribers` | `?q=&page=&per_page=` (below) | `Subscriber[]`, paginated, with `meta.total_all`, `meta.latest_at` and `meta.hides_people` | `422` | US-NEWS-03 |
| `GET /api/vendor/newsletter-subscribers/export` | — | `text/csv` (below) | — | US-NEWS-03 |

Every endpoint above also answers `401 UNAUTHENTICATED` without a valid token, `403 FORBIDDEN` to a
user without a store and `429 TOO_MANY_REQUESTS`.

**Store status.** Both only read, so a suspended store lists and exports too.

### Subscriber list

An empty parameter counts as not sent.

| Parameter | Values | Default |
|---|---|---|
| `q` | text, at most 100 characters once trimmed | none: no search |
| `page` | integer ≥ 1 | `1` |
| `per_page` | integer 1 to 100 | `10` |

Any other value answers `422 VALIDATION_FAILED` on that field.

**Order.** Newest first, by `subscribed_at` and then `id`, so pages are stable.

**Search.** `q` matches any part of the email, ignoring case. `%`, `_` and `\` are ordinary characters.

**Answer.** `{ data: Subscriber[], links, meta }`, the usual paginator. A `Subscriber` is
`{ id, email, subscribed_at }`. `meta.total` is the number of people who match. The fields below are
about **all of the store's subscribers**: `q`, `page` and `per_page` don't change them.

| Field | Type | Content |
|---|---|---|
| `meta.total_all` | integer | Everyone on the list; `0` means nobody is |
| `meta.latest_at` | string \| null | The newest `subscribed_at`; `null` with an empty list |
| `meta.hides_people` | boolean | Whether at least one address on the list is hidden from this viewer (below). Always `false` for a real seller |

```json
{
  "data": [
    { "id": 12, "email": "mona.hassan@example.com", "subscribed_at": "2026-12-28T10:11:28+00:00" },
    { "id": 9, "email": "o•••@•••", "subscribed_at": "2026-12-26T16:05:00+00:00" }
  ],
  "links": { "first": "...", "last": "...", "prev": null, "next": null },
  "meta": {
    "current_page": 1, "last_page": 1, "per_page": 10, "total": 2,
    "total_all": 2,
    "latest_at": "2026-12-28T10:11:28+00:00",
    "hides_people": true
  }
}
```

### The export

`GET /api/vendor/newsletter-subscribers/export` answers `200` with `Content-Type: text/csv;
charset=UTF-8`: everyone on the list, in the list's order. The error answers stay JSON.

The file is built whole before it is sent, so a failure is an error answer and never half a file.

| Header | Content |
|---|---|
| `Content-Length` | The file's size |
| `X-Subscriber-Count` | The number of people in the file |
| `Cache-Control` | `no-store` |

The file is UTF-8 with a byte order mark and its lines end in CRLF. A field is quoted when needed, and
a quote inside it is doubled.

| Column | Content |
|---|---|
| `email` | The address. One that starts with `=`, `+`, `-`, `@`, a tab or a carriage return gets an apostrophe in front, so a spreadsheet doesn't read it as a formula; a hidden one too |
| `subscribed_at` | ISO-8601 UTC, such as `2026-12-28T10:11:28Z` |
| `unsubscribe_url` | `{FRONTEND_URL}/unsubscribe?store={id}&email=&signature=`, without a language ([public.md](public.md) §Newsletter); empty for a hidden address |

```csv
email,subscribed_at,unsubscribe_url
mona.hassan@example.com,2026-12-28T10:11:28Z,https://shop.example/unsubscribe?store=3&email=mona.hassan%40example.com&signature=...
o•••@•••,2026-12-26T16:05:00Z,
```

### Hidden addresses

The demo seller sees only `@example.com` addresses, whatever account an address was typed from. Every
other one is sent as its first letter and dots (`o•••@•••`), in the list and in the file, and has no
unsubscribe link. `q` never finds a hidden one (data-model.md §Hidden personal data).

## Stats (P1)

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/vendor/stats` | — | `VendorStats` (below) | — | US-STAT-01 |

It also answers `401 UNAUTHENTICATED` without a valid token, `403 FORBIDDEN` to a user without a store
and `429 TOO_MANY_REQUESTS`. It only reads, so a pending, rejected or suspended store reads it too.

`GET /api/vendor/stats` takes no parameters and answers `{ data: VendorStats }`. The orders by status
aren't here: the order list sends them as `meta.counts` (§Order list).

| Field | Type | Content |
|---|---|---|
| `revenue_cents` | integer | The sum of `grand_total_cents` of the counted orders (below); `0` without one |
| `best_sellers` | `{ product_id: integer, name: string, image, units_sold: integer }[]` | At most 3 products of the counted orders, most units first, then by `product_id`, lowest first; `[]` without one |
| `low_stock` | `{ product_id: integer, name: string, image, variant_label: string \| null, available: integer }[]` | At most 3 products that are running out (below), fewest units first, then by `product_id`, lowest first; `[]` without one |

In both lists `name` and `image` are the product's as they are now, not as on the order. `image` is
`Image` \| `null`, as on `VendorProductSummary`: the first photo (lowest `sort_order`, then `id`).

**Counted orders.** The store's `confirmed` orders whose `paid_at` is in the last 30 days: 30 × 24
hours before now, the edge included. A cancelled order never counts. `revenue_cents` is what the
customers paid, before the platform's fee.

**`best_sellers`.** The lines of the counted orders, grouped by product. `units_sold` is the sum of
their `quantity`. A product counts whatever its status is now. A product with orders can't be deleted
(§Deleting and archiving a product), so every line has its product.

**`low_stock`.** One row for each `active` product whose `active` variant with the fewest units
available has from 0 to `LOW_STOCK_MAX` (§Product list). `available` and `variant_label` are that
variant's; between variants with the same number, the first by `position`, then `id`. `variant_label`
is as on `StockRow`, and `null` when the product has one active variant.

This differs from `stock=low` in the product list on purpose: it also holds sold-out variants, so a
product with variants at 0 and 20 is here and in neither stock filter. All its products are in
`GET /api/vendor/products?status=active&sort=stock`.

The number of queries doesn't grow with the number of orders or products.
