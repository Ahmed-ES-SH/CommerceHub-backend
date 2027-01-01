# Data Model: CommerceHub Backend

The column-level definition is `docs/CommerceHub-schema-v6.sql` and is **not repeated here**. This
file maps each table to its owning module and model, and lists the invariants, validation rules
and state machines the application must enforce on top of (or in step with) the database.

Conventions: money is `*_cents` (bigint, USD); rates are `*_bps`; timestamps are `timestamptz`.
"DB" = enforced by schema v6; "App" = enforced in Form Requests/Actions; both are required where
listed (constitution IV). The Priority column below uses PRD numbering (P0 = MVP); spec.md and
tasks.md call the same items P1 and P2.

## Module ownership

| Table | Model | Module | Priority |
|---|---|---|---|
| `users` | `User` | Identity | P0 |
| `stores` | `Store` | Stores | P0 |
| `store_status_history` | `StoreStatusChange` | Stores | P0 |
| `store_pages` | `StorePage` | StorePages | P0 render / P1 builder |
| `categories` | `Category` | Catalog | P0 |
| `products` | `Product` | Catalog | P0 |
| `product_variants` | `ProductVariant` | Catalog (stock writes: Inventory) | P0 |
| `product_images` | `ProductImage` | Catalog | P0 |
| `inventory_movements` | `InventoryMovement` | Inventory | P0 |
| `cart_items` | `CartItem` | Cart | P0 |
| `cart_merges` | `CartMerge` | Cart | P0 |
| `coupons` | `Coupon` | Coupons | P1 |
| `orders` | `Order` | Orders (created by Checkout) | P0 |
| `order_items` | `OrderItem` | Orders | P0 |
| `order_status_history` | `OrderStatusChange` | Orders | P0 |
| `payment_events` | `PaymentEvent` | Payments | P0 |
| `vendor_ledger_entries` | `VendorLedgerEntry` | Ledger | P0 |
| `vendor_payouts` | `VendorPayout` | Ledger | P0 |
| `admin_alerts` | `AdminAlert` | Alerts | P0 |
| `store_newsletter_subscribers` | `NewsletterSubscriber` | Newsletter | P1 |
| `user_addresses` | `UserAddress` | Identity | P2 (model only) |
| `sandbox_sessions` | `SandboxSession` | Demo | P2 (model only) |

## Entities

### User (Identity)

- Roles are derived, never stored in a roles table: customer = any user; vendor = has `store`;
  admin = `is_platform_admin`.
- **Rules**: email trimmed and lower-cased before save (DB CHECK `email = lower(email)`); password
  hashed; `demo_role` only when `is_demo` (DB `users_demo_role_flag_check`); one user per demo role
  (DB `users_demo_role_unique`).
- **Seeded people**: `is_demo = true` with `demo_role = null` (the DB allows it). `is_demo` therefore
  means "not a real person"; `demo_role` names the three accounts anyone can sign in with. The owners of
  the sample catalogue's stores (`<slug>@seed.commercehub.test`) are seeded people.
- **Platform admins** (App): `admin:grant {email}` sets `is_platform_admin` (contracts/admin.md). It
  refuses `is_demo` accounts and unconfirmed emails. The demo admin comes from `DemoAccountsSeeder`,
  which runs only in local and testing.
- **Email confirmation** (App): `email_verified_at` is null after registration and after an email
  change. The 6-digit code is stored hashed in the cache for 15 minutes, one per user; a new code
  replaces the old one, it confirms only the address it was sent to, and 5 wrong tries end it. Only
  `admin:grant` depends on `email_verified_at`; no other role or rule does.
- **Language**: `locale`, `en` or `ar` (DB CHECK), default `en`. Registering saves the language of the
  request; after that only the user changes it, with `PATCH /api/me`. Reading and signing in don't.
  Order and store emails use it; account emails use the language of the page (contracts/customer.md).
- **Password reset** (App): Laravel's broker with `password_reset_tokens`, 30 minutes, single use.
- **Sessions**: a password change deletes the user's other tokens; a reset deletes all of them.
- **Relations**: `hasOne Store` (via `owner_id`), `hasMany CartItem`, `hasMany Order`,
  `hasMany UserAddress` (P2).

### Store (Stores)

- **Fields of note**: `slug` (`^[a-z0-9]+(-[a-z0-9]+)*$`, unique), `status`, `rejection_reason`,
  `submitted_at`, `reviewed_at`, `reviewed_by`, `logo_object_key`, `theme`, `is_demo`, `is_sandbox`.
  No payment-provider fields: every payment goes to the platform account and the store's money is its
  ledger (schema v6, owner decision 2026-12-09).
- **Limits** (App; schema v6 allows more): `name` ≤ 20, `description` required and ≤ 2000. `slug` is at
  most 80, set at creation and never changes (PRD OQ-25).
- **Theme**: `{ primary_color, font }`. A vendor sends both keys or no theme; a store that never picked
  one has `{}`. A new theme replaces the stored one, so colors derived from the old one can't stay
  behind; only `bag` (`handle`, `width`, `height`; set by the sample stores) survives. The sample
  stores also hold `on_color`, `text_color`, `tint_color` and `face` until their theme is changed.
  `primary_color` is stored lower-case.
- **Rules**: one store per owner (DB unique `owner_id`; App returns `422 STORE_ALREADY_EXISTS`);
  rejected requires reason (DB); non-pending requires `reviewed_at` (DB); theme color `#RRGGBB` (DB)
  and font key in `config('commerce.fonts')` (App; the frontend owns the font list and the backend
  mirrors its keys: `zilla-slab`, `young-serif`, `big-shoulders`, `courier-prime`, `silkscreen`,
  `fredoka`, unless `COMMERCE_FONTS` replaces them).
- **Sellability**: `Store::canSell(): bool` = `status === Active`.
  Query scope `sellable()` mirrors it for lists (uses `stores_sellable_index`) and excludes
  `is_sandbox`. These two are the only places the rule is written.
- **Writable**: `Store::isWritable()` = `status !== Suspended`; `EnsureStoreWritable` blocks vendor
  mutations except fulfillment updates when false (`403 STORE_NOT_WRITABLE`). Cancelling an order is
  blocked too.
- **Delete** (App, `DeleteStore`): only without orders, payouts and ledger entries (DB `ON DELETE
  RESTRICT` backs it), else `409 STORE_HAS_HISTORY`. Products, page, coupons, history and subscribers
  cascade; image and logo files are deleted after commit.
- **Review race**: approve and reject send the `updated_at` the admin read. Under the row lock a
  different value answers `409 STORE_CHANGED`.

#### Store status machine (`StoreStatus`)

| From | To | Actor | Side effects (after commit) |
|---|---|---|---|
| `null` | `pending` | vendor (create) / system (seed) | — |
| `pending` | `active` | admin | revalidate home + store; `StoreApproved` email |
| `pending` | `rejected` | admin (reason required) | `StoreRejected` email |
| `rejected` | `pending` | vendor (resubmit; max 3 per 24 h counted from history, each counted until 24 h after it) | `submitted_at = now()` |
| `active` | `suspended` | admin (reason required, ≤ 1000) | one queued job per pending order closes its page and expires it (`STORE_SUSPENDED`), revalidate; no email |
| `suspended` | `active` | admin | revalidate; no email |

All changes go through `Stores\Actions\ChangeStoreStatus`, which updates `stores` and inserts one
`store_status_history` row in one transaction. It refuses a rejection or a suspension without a reason
for every caller (DB checks only the rejection). Unpaid orders are looked up after the commit: an order
is never locked while the store is, because a payment locks them the other way round. DB `store_status_history_transition_check` rejects
any other pair.

### StorePage (StorePages)

- `draft_sections` and `published_sections`: ordered arrays of `{ id: uuid, type, props }`.
  `schema_version` starts at 1. Publish copies draft → published and sets `published_at`.
- `draft_version` (integer, default 1, DB `>= 1`): grows by 1 with each change to the draft. Saving and
  publishing send the version last seen; another one answers `409 PAGE_CHANGED`, so two tabs don't
  overwrite each other (contracts/vendor.md §Landing page).
- `draft_saved_at` (nullable): when the draft was last saved. The migration that adds the two columns
  fills it from `updated_at` on existing rows.
- **Section types and props** (App validation per type; Zod mirror in the frontend):

| Type | Props (all text plain, escaped on render) |
|---|---|
| `hero` | `heading` (≤80, required), `subheading` (≤240, required), `cta_label` (≤40), `cta_href` (link, ≤500), `image_key` (optional photo) |
| `featured_products` | `heading` (≤60, required), `product_ids` (1–8 product ids, required) |
| `product_grid` | `heading` (≤60, required), `lede` (≤200), `show_filter` (boolean, default true) |
| `categories_grid` | `heading` (≤120), `category_ids` (1–12 category ids, required) |
| `banner` | `text` (≤200, required), `cta_label` (≤40), `cta_href` (link, ≤500) |
| `text_image` | `heading` (≤120), `body` (≤2000, required), `image_key` (optional photo), `image_side` (`left`/`right`, optional) |
| `faq` | `heading` (≤120), `items` (1–20 × `{question ≤200, answer ≤1000}`, both required) |
| `newsletter_cta` | `heading` (≤60, required), `body` (≤240, required), `button_label` (≤30, required) |

- **Shape rules** (`422 VALIDATION_FAILED`; error keys in contracts/vendor.md): at most 20 sections,
  and the list may be empty; `id` is a UUID used once in the page; an unknown `type` is refused;
  unknown fields in `props` are dropped; no field accepts HTML.
  - Lengths are counted in Unicode code points after trimming: an emoji of one code point counts as
    one. A null character is refused in every text (PostgreSQL can't store it).
  - `cta_label` and `cta_href` come together or not at all (`hero`, `banner`).
  - A link (`cta_href`) starts with exactly one `/`, has no backslash and no control character, and
    has at most 500 characters.
  - `image_side` without `image_key` is dropped, not refused. `image_key` without `image_side` is
    allowed.
  - The ids in `product_ids` and in `category_ids` are distinct integers.
- **Picks** (`product_ids`, `category_ids`, `image_key`), checked against the locked row when the
  draft is saved: a product or a photo belongs to this store, whatever the product's status; a
  category is an existing level-2 category, active or not. An id or key that the current draft or
  published page already has is always accepted, even when it was deleted since or its category was
  moved to the top level, so an old pick never blocks a save.
- **Stored form:** texts are trimmed; an optional field that is missing, `null` or blank is left out
  of `props`, never stored as `null`; `show_filter` is always stored (default `true`); ids are
  integers. The frontend relies on this.
- `product_grid` lists every product the page gets. `text_image` without `image_key` is the plain text
  section; there is no separate `text` type. Photos are always product images of the store, and one
  shows as long as it exists, also when its product is archived.
- **Default page** (`CreateStore`): `hero` (store name, start of the description) and `product_grid`.
  The `product_grid` heading is written in the seller's language, chosen from `Accept-Language` like
  the emails: `All products`, or `كل المنتجات` in Arabic. `CreateStore` sets `draft_saved_at` to now,
  like `published_at`.
- **Known limits:** a store's page shows at most its newest 200 active products, plus the picked ones.
  Publishing replaces the old version for good.

### Category (Catalog)

- Two levels via generated `level`/`parent_level` and composite FK (DB rejects a third level).
- Products attach only to active level-2 categories (see Product).
- `slug` unique; `(parent_id, name)` and `(parent_id, name_ar)` unique with `NULLS NOT DISTINCT`. Admin-only writes.
- Without a `sort_order`, a new category goes to the end of its level.

### Product (Catalog)

- **Fields**: `store_id`, `category_id`, `name`, `slug` (unique per store), `description`, `status`
  (`draft`/`active`/`archived`), `featured_status` (`none`/`nominated`/`approved`/`rejected`),
  `featured_nominated_at`, `featured_at`, `featured_reviewed_by`, `archived_at`.
- **Search text** (DB): the SQL function `normalize_search_text(text)`, `IMMUTABLE STRICT PARALLEL SAFE`.
  It removes the Arabic diacritics U+064B to U+0652 and U+0670 and the tatweel U+0640, and maps أ إ آ ٱ
  to ا, ة to ه and ى to ي. It doesn't change letter case: `ILIKE` handles that.
  `products_name_trgm_index` is a GIN trigram index on `normalize_search_text(name)`. Names are matched
  through it in the public search, the admin's product search and the seller's product list, and the
  two searches order by similarity on it (research R16).
- **Rules**: `archived_at` set iff archived (DB); approved featured requires `featured_at` (DB);
  delete allowed only if no `order_items` reference any variant, else `409 PRODUCT_IN_ORDERS` and
  nothing changes (App; DB `ON DELETE RESTRICT` on `order_items_variant_foreign`
  backs it).
- **Archive**: a status change of the product only. Its variants keep their status, stock, SKU and
  options. Archiving an archived product keeps its `archived_at`. It can be active again while it has
  an active variant.
- **Low stock and sold out** (App): derived, never stored; only for active products, from their active
  variants (contracts/vendor.md §Product list).
- **Limits** (App, `CatalogLimits`): ≤ 3 option names across the product's variants, ≤ 50 active
  variants, ≤ 8 images. An active product needs no image (PRD OQ-28).
- **Category** (`Product.category_id`): must be an active level-2 category (App only; owner decision
  2026-12-09). Schema v6, like v5, has a plain FK, so the database does not check the
  level; see plan.md Complexity Tracking.
- **Featured flow**: vendor `none|rejected → nominated`; admin `nominated → approved|rejected`;
  admin direct `none|nominated|rejected → approved`; admin `approved → none` (unfeature). Requesting,
  approving and featuring need a product on sale (active product in an active store, the public
  pages' rule); rejecting and unfeaturing don't. A request whose product goes off sale stays
  `nominated` but is out of the admin's queue until it is on sale again. Approve, feature and
  unfeature revalidate `featured`; a request and a rejection change no public page.

### ProductVariant (Catalog / Inventory)

- **Fields**: `sku` (unique per store), `attributes` (object), `options_signature`, `price_cents`,
  `compare_at_price_cents`, `on_hand`, `reserved`, `status` (`active`/`archived`), `position`.
- **Rules**: every product has ≥ 1 variant (App: create product with its variants in one
  transaction; block archiving the last active variant of an active product); simple product =
  `attributes = {}` and `options_signature = ''` (DB); signature = keys sorted, lower-cased
  `key:value` joined by `|` (App builds it, DB unique per product); `compare_at > price` (DB);
  `0 ≤ reserved ≤ on_hand` (DB). `on_hand` and `reserved` are written only by Inventory actions.
- **Archived variants keep their keys**: the unique `(product_id, options_signature)` and
  `(store_id, sku)` also cover them. A removed option combination is brought back by making its
  archived variant active again, not by adding a new one, and its SKU stays taken in the store.
- **Renaming an option name** applies to every variant of the product, archived ones too, so a
  variant made active again carries the current names (vendor.md §Renaming a product's option names).
- **Availability** = `on_hand − reserved` for active variants of active products in sellable stores.

### ProductImage (Catalog)

- Base `object_key` `products/{store_id}/{uuid}`; files `{key}_{400|800|1600}.webp`. `variant_id`
  always `NULL` in MVP (not accepted by the API). Resource exposes `urls` built from the images
  disk URL (`R2_PUBLIC_BASE_URL` on R2, the `public` disk locally), plus `id`, `key`, `width`,
  `height`, `alt_text`, `sort_order`.
- **Sources**: vendor uploads, and for seed/demo data free Unsplash photo URLs that the seeder
  downloads and processes into the same key shape (never stored as URLs; research R11).

### InventoryMovement (Inventory)

| Type | `on_hand_delta` | `reserved_delta` | `order_id` | Trigger |
|---|---|---|---|---|
| `reserve` | 0 | +qty | required | order created |
| `commit` | −qty | −qty | required | payment confirmed |
| `release` | 0 | −qty | required | order expired / `AMOUNT_MISMATCH` |
| `restock` | +qty | 0 | required | paid order cancelled |
| `adjustment` | ≠ 0 | 0 | null | vendor stock change (`note` required for one variant, optional for a product's) |

Exactly once per `(order_id, variant_id, type)` (DB partial unique). `on_hand_after`,
`reserved_after` record the resulting values.

A change of a product's stock (`POST /vendor/products/{id}/stock-adjustments`) is one transaction
over its rows, locked and applied in `variant_id` order, the order checkout takes them in, without
locking the product. The rows are locked `FOR NO KEY UPDATE`, not `FOR UPDATE`: when checkout inserts
order lines, in cart order, it takes `KEY SHARE` locks on their variants, and `FOR UPDATE` deadlocked
with that. Under those locks a row whose `on_hand` differs from `on_hand_seen`, or whose
result would be below `reserved`, ends it with `409 STOCK_CHANGED` and nothing changes.

### CartItem (Cart)

- `UNIQUE (user_id, variant_id)`, `quantity` 1–10 (DB), `store_id` must match the variant's store
  (composite FK). Upserts on merge. Cleared only on commit, only for the ordered store's variants.
- **Merge rules** (App): sum duplicates, cap at availability and at 10, drop archived/unavailable
  variants and unsellable stores; report `adjustments[]` with types `quantity_reduced`,
  `removed_unavailable`, `removed_store_unavailable`.

### CartMerge (Cart)

A guest cart merge that was already done, so a retry does not add the quantities twice.

- `user_id` (cascade on delete), `merge_id` (uuid, chosen by the browser), `created_at`;
  `UNIQUE (user_id, merge_id)`, so ids are scoped per user.
- **Rules** (App): looked up after the user row is locked and written in the same transaction as the
  cart lines, so both commit or neither does. A known id changes nothing. A merge without an id
  leaves no row. Rows older than 30 days are pruned daily.

### Coupon (Coupons)

- `code` upper-case `^[A-Z0-9_-]{3,40}$`, unique per store; `fixed` (`amount_cents > 0`) or
  `percentage` (`percent_bps` 1–10000); optional `min_subtotal_cents`, `starts_at`/`expires_at`,
  `usage_limit`, `is_active`; `used_count ≤ usage_limit` (DB). Limits (App): amounts at most
  10000000000 cents, `usage_limit` at most 1000000.
- **Eligibility** (App): active, inside window, subtotal ≥ min, `used_count < usage_limit`, no
  non-expired order of this user with this coupon (DB `orders_coupon_once_per_customer` backs it).
  The user's own `pending_payment` order in that store is not a use, because checkout reuses or
  replaces it; when it holds this coupon, the limit counts one use fewer. A `confirmed` or
  `cancelled` order still counts.
- **Consume**: `UPDATE … SET used_count = used_count + 1 WHERE id = ? AND (usage_limit IS NULL OR
  used_count < usage_limit)` inside the checkout transaction. **Release**: decrement on every
  `expired` ending only, and only by the call that ended a `pending_payment` order, so one use is
  never given back twice; never after payment.
- **Delete** (App): a coupon no order points to (expired ones included) is deleted; any other is
  turned off.

### Order (Orders)

- Totals per spec §8.2 (see research R10), snapshotted with `tax_rate_bps`, `platform_fee_bps`,
  `coupon_code`, `shipping_address` (`recipient_name`, `line1`, `city`, `postal_code`, `country`
  required; `line2`, `state`, `phone` optional). `number` generated by the DB (`CH-000123`).
- **Checkout fields**: `cart_hash`, `reserved_until`, `stripe_checkout_session_id`, `checkout_url`.
- **Payment fields**: `stripe_payment_intent_id`, `stripe_charge_id`, `stripe_refund_id`,
  `refund_failure_reason`, timestamps. `platform_fee_cents` is the platform's share of the order;
  the rest is the vendor's (see VendorLedgerEntry).
- **DB invariants**: total equation, discount ≤ subtotal, fee ≤ taxable, coupon snapshot pairing,
  axes consistency, fulfillment only when confirmed, pending requires `reserved_until`, paid
  timestamps, one pending per `(user, store)`, coupon once per customer (non-expired), status
  trigger.

#### Order status axis (`OrderStatus`)

| From | To | Actor | Reason |
|---|---|---|---|
| `null` | `pending_payment` | customer | — |
| `pending_payment` | `confirmed` | stripe | — |
| `pending_payment` | `expired` | stripe / system / customer | `SESSION_EXPIRED`, `ASYNC_PAYMENT_FAILED`, `CUSTOMER_ABANDONED`, `STORE_SUSPENDED` |
| `pending_payment` | `cancelled` | stripe | `AMOUNT_MISMATCH` only |
| `confirmed` | `cancelled` | customer / vendor / admin | `CUSTOMER_CANCELLED`, `VENDOR_CANCELLED`, `ADMIN_CANCELLED` |

`expired` and `cancelled` are terminal. Mirrors the DB trigger exactly (unit-tested matrix).
`STORE_SUSPENDED` comes from the suspension job, and from a `checkout.session.expired` event of an
order whose store is suspended.

#### Payment status axis (`PaymentStatus`)

`unpaid → paid | failed`; `paid → refund_pending`; `refund_pending → refunded | refund_failed`;
`refunded → refund_failed`, because a bank can return a refund that Stripe first reported as succeeded;
`failed → paid` only inside the auto-refund path. `refund_failed` is final. Allowed `(status, payment_status)` pairs follow
`orders_axes_consistency_check`.

#### Fulfillment axis (`FulfillmentStatus`)

`unfulfilled → processing → shipped → delivered`, forward only, only when `status = confirmed`;
sets `shipped_at` / `delivered_at`. Allowed while the store is suspended.

#### Flows (transaction boundaries)

| Flow | Before transaction | In one transaction | After commit |
|---|---|---|---|
| Start checkout | load cart, check the coupon, compute hash (with the code) and total; reuse the pending order when both are unchanged; check `FRONTEND_URL` and `STRIPE_PMC_ID`; if an old pending order must be replaced: Stripe expire session | create order + items, totals, reserve stock, consume coupon, history | Stripe create session (key `checkout-order-{id}`), save session id/url under the order's lock, even if the order ended meanwhile (then no address is given out); on failure: transaction to release + expire (`502 PAYMENT_PROVIDER_UNAVAILABLE`) |
| Abandon | Stripe expire session (409 `ORDER_ALREADY_PAID` if complete) | lock order; if a page was saved since it was read, stop, close that page and run again; release stock and coupon only if this call ended a `pending_payment` order, `expired`/`CUSTOMER_ABANDONED`, history | revalidate nothing |
| Session completed (pending, amount OK) | — | lock order, commit stock, `confirmed`/`paid`, clear cart rows, history with `payment_event_id` | `OrderConfirmed` email |
| Session completed (pending, amount mismatch) | — | lock, release stock, `cancelled`, `paid → refund_pending`, history (`AMOUNT_MISMATCH`); coupon stays consumed (released only on `expired`, FR-035) | refund job, alert `auto_refund_amount_mismatch` |
| Session completed (order expired) | — | lock, `paid → refund_pending` (status stays `expired`), history (`ORDER_NOT_PAYABLE`) | refund job, alert `auto_refund_order_not_payable` |
| Session expired / async failed | — | lock order; release stock and coupon only if this call ended a `pending_payment` order, `expired` with reason | — |
| Store suspended | after the suspension's commit: one queued job per pending order (5 tries), which first expires its Stripe session | per order, as for Abandon: release (only if this call ended a `pending_payment` order), `expired`/`STORE_SUSPENDED` | revalidate |
| Cancel paid order (P1) | — | lock order and check it ([below](#cancelling-a-paid-order)), `cancelled`, `refund_pending`, restock, `refund_debit` ledger entry, history (role reason) | refund job (`refund-order-{id}`), revalidate; no email (the refund webhook sends it) |
| Refund webhook | — | `refunded` or `refund_failed` (+ `refund_failure_reason`); a late failure moves `refunded` to `refund_failed` | refund email on success; alert `refund_failed` and "refund delayed" email on failure. Never a ledger entry |

#### Cancelling a paid order

`CancelPaidOrder` is the one action behind the customer's, the seller's and the admin's cancel
endpoints; who may ask is checked before it. In one transaction:

1. Lock the order. If its history already holds the reason of the side that asks
   (`CUSTOMER_CANCELLED`, `VENDOR_CANCELLED` or `ADMIN_CANCELLED`), return it and change nothing.
   Otherwise it must be `confirmed`, `paid` and `unfulfilled`, or the answer is
   `409 ORDER_NOT_CANCELLABLE`. This check is what keeps a started delivery from being cancelled: the
   state machine only guards a change of `fulfillment_status`.
2. `TransitionOrder`: `cancelled` and `refund_pending`, with the side's actor and reason.
3. `RestockOrder`: the items go back on hand, once per order.
4. `RecordRefundDebit`: a `refund_debit` that negates exactly the order's `sale_credit`
   (§VendorLedgerEntry).

After the commit: `RefundOrder` and `RevalidateStorefront` for the store, whose sold-out items may be
for sale again.

Known limit: a refund made by hand in Stripe while the order is still `confirmed` isn't recorded on
it. A cancellation afterwards can stay `refund_pending`, because Stripe refuses a second refund; the
`refund_failed` alert then tells an admin.

### OrderItem (Orders)

Snapshots `product_name`, `variant_label`, `sku`, `unit_price_cents`, `quantity` (1–10),
`line_total_cents = unit_price × quantity` (DB). One row per variant per order (DB unique).

### OrderStatusChange (Orders)

`axis`, `from_value`, `to_value`, `actor_type` (`customer|vendor|admin|system|stripe`),
`actor_id` (null for `system`/`stripe`, DB), `reason`, `payment_event_id`, `metadata`. Status-axis
rows must be legal transitions (DB).

**One save.** `TransitionOrder` writes every history row of one change, and the order's own
timestamps, with the same time (whole seconds). The API's `save_id` groups the rows of one save: it
is the lowest `id` among them. Two rows of one order belong to one save when their `actor_type`,
`actor_id`, `reason` and `payment_event_id` are all equal and `reason` or `payment_event_id` is set.
That cause decides, not the time, so rows written before the times were equal group the same way.
Rows with neither (the order was placed, a delivery step, a sample order) also need the exact same
time and different axes; two rows of one axis are never one save.

### PaymentEvent (Payments)

`stripe_event_id` unique; one webhook endpoint, snapshot payloads only; `livemode` must be false
(DB); resolved refs (`object_type`, `object_id`, `order_id`, `store_id`); `payload`; `outcome`
(`processed`/`ignored`/`failed`) with `processed_at` required for the first two (DB), which are final;
a `failed` event can run again (`payments:reconcile`). `attempts`; `error` (no secrets).

### VendorLedgerEntry, VendorPayout (Ledger)

A store's balance is an append-only ledger; nothing updates or deletes an entry. The vendor's share
of an order is `grand_total_cents − platform_fee_cents`.

| `type` | `amount_cents` | Written by | `available_at` |
|---|---|---|---|
| `sale_credit` | `+` vendor share | the payment handler that confirms the order (US1), same transaction | `paid_at + vendor_funds_hold_days` |
| `refund_debit` | `−` the order's `sale_credit` amount | `CancelPaidOrder` (US9) through `RecordRefundDebit`, same transaction as the cancellation (PRD OQ-21) | the later of now and the credit's `available_at` |
| `payout_debit` | `−` payout amount | `RecordVendorPayout` (admin, US6), with its `vendor_payouts` row | now |

- **DB**: sign by type (`vendor_ledger_entries_sign_check`); `sale_credit`/`refund_debit` carry an
  `order_id` and `payout_debit` a `payout_id`, never both (`vendor_ledger_entries_reference_check`);
  at most one entry per `(order_id, type)` (`vendor_ledger_entries_order_once`) and per payout
  (`vendor_ledger_entries_payout_once`), so a replayed webhook cannot credit or debit twice; order
  and payout FKs are composite with `store_id` (tenant isolation).
- **Balance** (`Ledger\Queries\StoreBalance`): `available` = sum of entries with
  `available_at ≤ now`; `pending` = sum of the rest. Both are computed, never stored. `available`
  may be negative: a `refund_debit` on a credit that was already paid out is not blocked, later
  credits net it off, and no payout passes while `available ≤ 0` (PRD OQ-15, 2026-12-10).
- **Payout** (App): `RecordVendorPayout` runs in one transaction. It first locks the store row
  `FOR UPDATE`. A ledger insert holds a key lock on that row, so a cancel and a payout wait for each
  other. It then refuses with `409 PAYOUTS_CHANGED` when the sum of the store's payouts differs from
  the request's `paid_out_cents_seen`, so one payout isn't recorded twice. It reads `available` with
  the clock read after the lock and refuses `amount_cents > available` with
  `422 INSUFFICIENT_BALANCE`. Otherwise it writes the `vendor_payouts` row (`amount_cents > 0`,
  optional `reference` and `note`, `paid_by`, `paid_at`) and its `payout_debit`. Money is not sent
  anywhere: the payout records a transfer made outside the platform.
- A `refund_debit` is exactly the order's `sale_credit` negated, never an amount computed again. An
  order without a credit gets no debit.
- A late payment on an expired order never confirms it, so it gets no `sale_credit` and its
  automatic refund writes no `refund_debit`. The same holds for an amount mismatch.
- A failed refund leaves the `refund_debit` in place: the order stays cancelled and the seller is not
  paid for it. `refund_failed` is final; the admin repays the shopper outside the platform.

### AdminAlert (Alerts)

Types: `refund_failed`, `auto_refund_amount_mismatch`, `auto_refund_order_not_payable` (order
required, DB), `webhook_processing_failed` (order optional). One open alert per `(type, order_id)`
(DB partial unique); raised with `insertOrIgnore` after commit. `message` ≤ 500 chars, no secrets.
A new alert also writes one error line to the log, with its type and ids only; a repeat of an open one
writes nothing.
An alert is resolved once (`ResolveAdminAlert`): it sets `resolved_at`, `resolved_by` and
`resolution_note` on an open alert only, so of two admins at the same moment one gets
`409 ILLEGAL_TRANSITION`. Resolving a `refund_failed` alert says the shopper has been dealt with by
hand, so the platform asks Stripe for no further refund of that order: `ResendMissingRefunds`
(`payments:reconcile`) skips it, and so does a `RefundOrder` job that was already waiting, even if a
newer alert about the order is open.
That order's refund is **stopped** while it is still `refund_pending`. An open alert **needs action**
when it is a `refund_failed` or a `webhook_processing_failed`, or an automatic refund whose order is
neither `refunded` nor `refund_pending`, or whose refund is stopped; the admin's list puts these first
(contracts/admin.md §Alert list).

### Hidden personal data for demo viewers (Demo)

When the viewer has `demo_role` `admin` or `vendor`, resources hide the data of everyone who is not
`is_demo` (FR-049, PRD OQ-23); newsletter subscribers are judged by their address instead (below). It
happens in the API, never only in the page.

| Data | Sent instead |
|---|---|
| Name (also a recipient's) | first letter of each word and dots, for example `O••• K•••` |
| Email | first letter and dots, `o•••@•••` |
| Address and phone | `city` and `country` only; on an order `line1`, `line2`, `state`, `postal_code` and `phone` are `null` |
| The note of a resolved alert | `null`, whoever wrote it: its free text may name anyone |
| The `reference` and `note` of a payout | to the demo admin only: `null`, whoever wrote them, with `is_hidden: true`: the free text may hold a bank reference or a name. The seller's own views send both, to the demo vendor too |

- Covers users, store owners, customers, the people in a store's status history and in an order's
  history (`actor_name`), the people who resolved alerts or recorded payouts, subscribers and the CSV
  export.
- A subscriber's address is visible only when it ends in `@example.com`, whatever account it was typed
  from: a visitor on a demo login may have typed a real one. A hidden one has no unsubscribe link in
  the CSV export.
- An order's `ship_city` is its address's city, so it stays.
- An order placed with one of the three demo logins keeps its address hidden too, because a visitor may
  have typed a real one. That includes the person who is signed in with that login, the demo customer
  too: everyone shares it, and order numbers count up, so one visitor could open another's order. Items,
  totals and payment stay visible.
- Every word of a name gets the same number of dots, so its length stays hidden. Hidden parts of an
  address are sent as `null`.
- `q` filters never match a hidden name or email.
- On the admin's user list, the role counts that go with a `q` leave hidden people out too, and the
  name sorts put hidden people last, by id, in both directions (contracts/admin.md §User list).

### Demo reset (Demo)

`demo:reset` and the demo seeder write the demo store with one action, `RestoreDemo`, so the first
run and the nightly one can't differ. The seeder needs no Stripe; `demo:reset` (`ResetDemo`) does what
a live site needs around it (US-DEMO-03, research R17). It refuses while `DEMO_ENABLED` is off or
another run holds its lock (ends after 30 minutes), and any failure exits non-zero and is logged.

**Afterwards:** the three demo accounts have their own fields again, the demo store is open with its
sample data, and the demo carts are empty. Only the accounts and the store keep their ids; everything
else is made again.

| Data | What happens |
|---|---|
| The demo store's ledger, orders, payouts, coupons, newsletter sign-ups and products | Deleted, also the orders and sign-ups of real accounts, then written again from the sample data |
| The demo logins' orders in the seven sample stores | Deleted: the units go back to stock, the coupon use is given back, the ledger entries go |
| The demo logins' orders in a real seller's store | Kept, or that seller's balance would change |

**Sample data:** 8 products with options (one low on stock, one sold out) and photos from files in the
repository, 3 coupons (active, scheduled, ended), a landing page, 12 subscribers, one product waiting
to be featured, and about 14 orders over 40 days with their history, ledger, stock movements and one
payout. Buyers are seeded people; two orders are the demo customer's. Totals come from
`ComputeOrderTotals`, dates count back from today, stock equals the sum of its movements and the
ledger matches the orders. A sample order has no Stripe payment, so cancelling one marks it
`refunded` without calling Stripe; this holds only for an order of the demo store without a payment.

**Order of a run:**

1. Check that every category the sample products need exists, and that no real account or store is
   in the way. If not, stop and change nothing.
2. With Stripe, outside any transaction:
   - close the pages of the unpaid orders of the demo store and of the demo logins' orders in the
     sample stores. A page that is already paid counts as closed; an order whose time ran out more
     than an hour ago needs no call. If Stripe does not answer, stop with nothing deleted.
   - ask for the refunds that still wait on those orders (`refund_pending`, a payment, no refund id),
     with the same call and idempotency key as `RefundOrder`, whose job is dropped with the order. A
     request that fails is logged with the order number and the run goes on.
3. Delete the demo logins' orders in the sample stores, each in its own short transaction: lock its
   events, then the order; release or restock its units, give back the coupon use unless the order
   had expired (it gave it back then), mark its unfinished events as ignored, delete it. Its ledger
   entries and stock movements go with it.
4. Write the photo files under new names, so a waiting delete job can't remove them.
5. In one transaction, lock the orders' Stripe events, then the orders, then the store, as payments
   do; delete, mark the unfinished events of those orders as ignored, write the sample data, restore
   the accounts, reopen the store and empty the demo carts.
6. After the commit, delete the old photos and refresh the cache of the store and the home page (step
   3 refreshes each sample store it changed).

After a deadlock, or when an order appeared or came to need Stripe again (a new order, a refund that
became due), the run starts again from step 1, three tries at most. What step 3 deleted stays
deleted, and a failed try leaves no photo files.

The queue keeps running. A queued job whose order is gone is dropped (`DeleteWhenMissingModels`), and
a late Stripe event for such an order is ignored (contracts/integrations.md §Stripe webhooks).

### NewsletterSubscriber (Newsletter)

`UNIQUE (store_id, email)`, email lower-case (DB). Subscribing adds the row or, for someone who
unsubscribed, clears `unsubscribed_at` and sets a new `subscribed_at`; someone already on the list
keeps the date. Unsubscribe sets `unsubscribed_at`. Active = `unsubscribed_at IS NULL`. `user_id` set
when the subscriber was logged in. The signed link keeps working when the store is suspended or
deleted: the signature covers the store id and email, so no row is needed to answer success
([contracts/public.md](contracts/public.md) §Newsletter).

### UserAddress, SandboxSession (P2)

Models and factories only; no endpoints in this plan's P0/P1 scope.

## Configuration values (`config/commerce.php`)

| Key | Value | Source |
|---|---|---|
| `tax_bps` | 1400 | spec §8.1 |
| `shipping_cents` | 1500 | spec §8.1 |
| `free_shipping_threshold_cents` | 30000 | spec §8.1 |
| `platform_fee_bps` | 500 | spec §8.1 |
| `cart_max_quantity` | 10 | spec §7.2 |
| `checkout_session_minutes` | 31 | spec §9.4: Stripe's minimum is 30 minutes, measured when Stripe receives the request |
| `checkout_reuse_min_minutes_left` | 5 | spec §10.3 |
| `store_resubmit_limit` | 3 per 24 h | OQ-9 default |
| `low_stock_max` | 5: a variant with 1 to this many available is low | plan 07; the frontend's `LOW_STOCK_MAX` |
| `vendor_funds_hold_days` | 7 | owner decision 2026-12-09 |
| `password_reset_minutes` | 30 (`config/auth.php` `expire`) | PRD OQ-26 |
| `email_code_minutes` | 15, 5 tries | PRD OQ-26 |
| `fonts` | font keys from the frontend's font registry, read from `COMMERCE_FONTS` (comma-separated); the frontend owns the list (owner decision 2026-12-09) | spec §5.2 |
| `image.product_sizes` | 400, 800, 1600 | spec §6.1 |
| `image.logo_sizes` | 128, 512 | OQ-6 default |
| `image.max_kb` | 4096 products, 2048 logos | plan 07 D2 (products), OQ-6 (logos) |
| `image.disk` | `env('IMAGES_DISK', 'r2')`; `public` in local development | research R11 |
