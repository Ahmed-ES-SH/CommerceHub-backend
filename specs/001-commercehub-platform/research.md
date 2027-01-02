# Phase 0 Research: CommerceHub Backend

Each entry: **Decision**, **Rationale**, **Alternatives considered**. Spec sections are from
`docs/CommerceHub-Project-Spec-v3.md`; "schema v6" is `docs/CommerceHub-schema-v6.sql`, which
supersedes v5 (2026-12-09: Stripe Connect removed, vendor ledger added). Entries written before
that say "schema v5"; everything they cite is unchanged in v6 unless R6, R7 or R21 says otherwise.
Laravel behaviour was checked against the Laravel 13.x docs (Boost `search-docs`).

Items marked **Confirm** are defaults chosen so planning is not blocked; they need the owner's yes.

---

## R1. Repository layout and database engine (PRD OQ-13) — Approved 2026-12-09

- **Decision**: keep `backend/` (Laravel) and `frontend/` (Next.js) at the repo root; use
  PostgreSQL 16 everywhere (local, CI, VPS). Replace the empty root `compose.yaml` with the full
  stack and drop the `mysql` Makefile target.
- **Rationale**: both apps already exist with their tooling; the spec's monorepo layout adds no
  product value. PostgreSQL is non-negotiable: schema v5 uses partial unique indexes, `pg_trgm`,
  generated columns, `NULLS NOT DISTINCT`, `ON DELETE SET NULL (col)` and a plpgsql trigger.
- **Alternatives**: move to `apps/api` + `apps/web` (rejected: churn for no gain); MySQL
  (rejected: cannot express the schema's guarantees).

## R2. Porting schema v5 to migrations

- **Decision**: one migration per table group in dependency order (identity → stores → catalog →
  inventory/cart → coupons/orders → payments/history → alerts/newsletter → P2 tables), plus a final
  migration for the trigger function. Columns and plain FKs via the schema builder; every named
  CHECK, partial/GIN index, generated column, composite FK and the trigger via `DB::statement`
  with the **exact constraint names from schema v5**. Laravel's default `users`, `cache` and `jobs`
  migrations are adapted: `users` gets schema v5 columns (`email` lower-case CHECK, demo flags);
  the `jobs` table stays only if the database queue is a fallback (schema note v6 #3); `sessions`
  is not needed (token auth).
- **Rationale**: the constitution (VI) makes schema v5 the source of truth; keeping names lets
  the app map SQLSTATE + constraint name to stable errors (R8, R13).
- **Verification**: `tests/Database/SchemaParityTest` queries `pg_constraint`, `pg_indexes` and
  `pg_trigger` for every named object in schema v5; `tests/Database/LatePaymentRefundTest` replays
  `docs/verify-late-payment-refund.sql` as a Pest test.
- **Alternatives**: load the SQL file as one raw migration (rejected: no rollback granularity,
  hard to diff later); builder-only (rejected: loses constraints).

## R3. Authentication behind the BFF

- **Decision**: Sanctum personal access tokens, installed with `php artisan install:api`. Login and
  register return the plain-text token **only** to the Next.js route handlers, which store it in
  an httpOnly cookie (spec §15.2). Each token is created with a 7-day expiry
  (`createToken(name, ['*'], now()->plus(weeks: 1))`); schedule `sanctum:prune-expired --hours=24`.
  Logout deletes the current token. `GET /api/me` returns roles (`is_vendor`, `is_platform_admin`,
  `demo_role`, store summary).
- **Rationale**: cross-domain (`*.vercel.app` ↔ VPS) rules out Sanctum SPA cookies; tokens never
  reach browser JS because only server-side handlers see them.
- **Alternatives**: Passport/OAuth (overkill); JWT packages (new dependency, no gain).

## R4. Test database and concurrency proof

- **Decision**: `phpunit.xml` uses `DB_CONNECTION=pgsql` against a `commercehub_test` database in
  Docker; normal tests use `RefreshDatabase`. A smoke test fails if the driver is not `pgsql`.
  The concurrency proof is an Artisan command `checkout:prove-concurrency` that seeds a variant
  with stock 5, launches 20 parallel checkout processes (separate DB connections, Stripe faked),
  then asserts exactly 5 pending orders and `reserved <= on_hand`; mode `--same-user` asserts one
  pending order. It runs in CI against a dedicated database.
- **Rationale**: transactions wrapping a test would serialise the race and hide bugs; real
  PostgreSQL is required for the partial indexes and trigger (constitution III).
- **Alternatives**: k6 against the HTTP API (kept as an option for the case study; needs a running
  stack and a Stripe fake server).

## R5. Rate limiting and client IP

- **Decision**: middleware `TrustBffClient` replaces the request IP with `X-Client-IP` only when
  `X-BFF-Secret` matches `BFF_SHARED_SECRET` (constant-time compare); otherwise the request is
  rejected with `403 BFF_REQUIRED` (contracts/README.md §Calling convention). Named
  limiters in `AppServiceProvider`: `auth` (per IP), `cart-preview`, `availability`, `search`
  (per IP), `checkout` (per user), `store-registration` (per user),
  `newsletter` (5/min and 20/h per IP). The store resubmission limit (3 per 24 h) is a domain rule
  counted from `store_status_history`, not a throttle, and returns `429 RESUBMIT_LIMIT_REACHED`.
- **Rationale**: Laravel sees Vercel's IP; per-user limits for authenticated routes (spec §15.2).
- **Alternatives**: trust `X-Forwarded-For` (spoofable).

## R6. Stripe integration (one platform account)

- **Decision**: owner decision 2026-12-09: no Stripe Connect. Every payment goes to the platform's
  own Stripe account in test mode. `stripe/stripe-php` is wrapped by one class
  `Payments\StripeGateway` (the only place that calls Stripe), using a restricted key. Operations:
  create Checkout Session (single line item `Order #CH-000123`, amount `grand_total_cents`,
  `metadata.order_id`, `client_reference_id` = order number, `payment_method_configuration` from
  config, `expires_at = now + 31 min` because Stripe's minimum of 30 is measured when it receives the
  request, idempotency key `checkout-order-{id}`), expire session, create
  refund for the full amount (idempotency key `refund-order-{id}`). The vendor's share is tracked in
  the ledger (R21), never moved through Stripe. Tests fake `StripeGateway` (the system boundary),
  never the database.
- **Rationale**: CommerceHub is a portfolio project; Connect onboarding, account capabilities and
  transfers add setup and failure modes without showing anything a reviewer can use. One boundary
  class still keeps Stripe out of transactions by construction (actions call it only before or
  after `DB::transaction`) and gives tests one seam.
- **Alternatives**: Stripe Connect destination charges (the original plan: real split payments,
  but needs a Connect-enabled platform account, onboarding and Accounts v2 events); Laravel
  Cashier (built for subscriptions).

## R7. Webhook pipeline

- **Decision**: one endpoint, `POST /api/webhooks/stripe`, with its own signing secret
  (`STRIPE_WEBHOOK_SECRET`). The controller verifies the signature, rejects `livemode = true` (and the DB
  CHECK backs it), inserts into `payment_events` with `INSERT … ON CONFLICT (stripe_event_id) DO
  NOTHING`, dispatches `ProcessPaymentEvent` (queued, 5 tries with backoff) and returns `200`. The
  job locks the related order (`SELECT … FOR UPDATE`), runs the handler as a state-machine
  transition, and records `outcome` (`processed`, `ignored` on state mismatch, `failed` after the
  last try → `webhook_processing_failed` alert). Events are snapshot events; there is no thin-event
  path.
- **Rationale**: fast `200` avoids Stripe retry storms; idempotency at the event row and at the
  inventory/order level; mismatches never loop (NFR-OPS-1).
- **Alternatives**: process synchronously in the request (slower response, retries harder to
  control).

## R8. State machines

- **Decision**: backed PHP enums `OrderStatus`, `PaymentStatus`, `FulfillmentStatus`,
  `StoreStatus` with `canTransitionTo()`. One action per axis writes the change and its history row
  in the same transaction (`Orders\TransitionOrder`, `Stores\ChangeStoreStatus`). A unit test
  asserts the full 4 × 4 `OrderStatus` matrix equals the DB trigger's rule; a database test asserts
  the trigger rejects each illegal pair. SQLSTATE `23514` with constraint
  `orders_status_transition_guard` inside a webhook job becomes `outcome = ignored` with the error
  logged (no retry), per spec §10.5.
- **Alternatives**: a state-machine package (new dependency for four small enums).

## R9. Inventory reservation

- **Decision**: actions `ReserveStock`, `CommitStock`, `ReleaseStock`, `RestockOrder`,
  `AdjustStock` in `Inventory`. Reserve uses the conditional update from spec §9.3, ordered by
  `variant_id` to avoid deadlocks, and throws `InsufficientStock` when 0 rows change. Every action
  writes an `inventory_movements` row; the order-scoped ones rely on
  `inventory_movements_exactly_once` and treat a unique violation as "already done" (idempotent
  no-op) rather than an error.
- **Alternatives**: `SELECT … FOR UPDATE` on variants then update (more round trips, same result).

## R10. Totals and money

- **Decision**: pure class `Checkout\ComputeOrderTotals` implementing spec §8.2 with integer
  arithmetic and `Support\Money::roundHalfUp(int $numerator, int $denominator)`; rates from
  `config/commerce.php` (`tax_bps=1400`, `shipping_cents=1500`, `free_shipping_threshold_cents=30000`,
  `platform_fee_bps=500`). Returns a readonly `OrderTotals` data object snapshotted on the order.
  Unit tests cover the §8.3 worked example and rounding edges.
- **Alternatives**: a money library (unneeded for single-currency integer cents).

## R11. Image and logo processing

- **Decision**: `intervention/image` (driver: Imagick if available in the image, else GD with WebP)
  behind `Support\ImageProcessor`. Validate with Form Request `mimetypes:image/jpeg,image/png,image/webp`
  (content-based via `finfo`) and size (4 MB products, 2 MB logos); re-encode to WebP (strips
  EXIF); sizes 400/800/1600 width for products, 128/512 bounding box for logos; key
  `products/{store_id}/{uuid}` or `stores/{store_id}/{uuid}`; upload to the `r2` disk (S3 driver).
  Old objects are deleted by a queued job dispatched after commit.
- **Seed and development images** (owner decision 2026-12-09): no image-generation API. Seed and
  demo products use free Unsplash photo URLs (direct `images.unsplash.com` links under the Unsplash
  License, no API key). The seeder downloads each once and runs it through `ImageProcessor`, so the
  DB keeps `products/{store_id}/{uuid}` keys as schema v5 requires (`product_images_object_key_check`).
  Keys use a deterministic UUIDv5 of store id, product slug and source URL (FR-013's random names
  apply to vendor uploads) so re-seeding reuses stored objects without network calls. The demo
  store's photos are files in the repository, written under new names by each `demo:reset` (R17).
  Locally the images disk is `public`; production uses `r2`.
  Vendors keep uploading their own images and logos.
- **Rationale**: matches spec §6.1 and §6.1.1; the DB CHECKs verify key shape.

## R12. Storefront revalidation

- **Decision**: job `RevalidateStorefront` implementing `ShouldQueue` + `ShouldBeUniqueUntilProcessing` with
  `#[UniqueFor(10)]` and `uniqueId()` = store id (or `platform-home`), dispatched with
  `afterCommit()`. It POSTs `{ "tags": [...] }` to `NEXT_REVALIDATE_URL` with
  `Authorization: Bearer REVALIDATE_SECRET`. Triggered by: product, variant and image changes, stock
  adjustments, store details, theme or logo change, store status change, store deletion. Publish,
  featured moderation and demo reset will trigger it when they are built. Unique locks use Redis
  (shared by all containers).
- **Note**: duplicates are dropped while one waits in the queue, which is the intended 10 s
  debounce. The lock is released when the job starts, so a change saved during the call queues
  another refresh. A dropped dispatch loses nothing because the store job always sends `store:{id}`, and
  every product page also carries `store:{id}` (spec §14.5), so one tag refreshes all of that
  store's pages. Platform-home jobs send `featured` and `store-directory`.
- **Frontend as built** (plan 05): `app/api/revalidate` checks the bearer secret, accepts 1 to 50
  tags of the contract's forms, and clears the whole catalogue cache, because every catalogue read
  is cached under one tag.

## R13. Error format and codes

- **Decision**: every error response is
  `{ "code": "STRING_CODE", "message": "Human text", "errors": { field: [..] } | null }`. Validation
  → `422 VALIDATION_FAILED`; unauthenticated → `401 UNAUTHENTICATED`; policy denial → `403
  FORBIDDEN`; cross-store or missing → `404 NOT_FOUND`; throttled → `429 TOO_MANY_REQUESTS`. Domain
  codes live in `Support\ErrorCode` (enum): `DEMO_READ_ONLY`, `DEMO_RESTRICTED`,
  `INSUFFICIENT_STOCK`, `STORE_UNAVAILABLE`, `STORE_NOT_WRITABLE`, `ORDER_ALREADY_PAID`,
  `ORDER_NOT_CANCELLABLE`, `PAYMENT_PROVIDER_UNAVAILABLE`, `COUPON_INVALID`, `COUPON_ALREADY_USED`,
  `CART_EMPTY`, `STORE_ALREADY_EXISTS`, `RESUBMIT_LIMIT_REACHED`, `ILLEGAL_TRANSITION`,
  `INSUFFICIENT_BALANCE` (replaces `STRIPE_NOT_CONNECTED`, 2026-12-09). Rendered in
  `bootstrap/app.php` `withExceptions`.
- **Rationale**: frontend maps codes to toasts and banners (FR-045); new codes go through the enum
  and the contract (constitution V).

## R14. OpenAPI and frontend types

- **Decision**: `dedoc/scramble` generates OpenAPI from routes, Form Requests and Resources;
  served in non-production and exported in CI to `frontend/` (`openapi-typescript` there).
- **Alternatives**: hand-written OpenAPI (drifts).

## R15. Tenant isolation in code

- **Decision**: vendor routes never take a store id; middleware `EnsureVendor` resolves
  `$request->user()->store` and binds it. Route model binding for vendor resources is scoped
  through the store (`$store->products()->findOrFail($id)`), so another store's id raises
  `ModelNotFoundException` → `404`. Policies check ownership as a second line. DB composite FKs are
  the third. An IDOR feature suite (`tests/Feature/Isolation`) covers products, variants, images,
  orders, coupons, subscribers, alerts and page drafts.

## R16. Global search

- **Decision**: `ILIKE %term%` on the product's name, ordered by `similarity` desc (or by price,
  contracts/public.md), with name and term both passed through `normalize_search_text` (data-model.md
  §Product); backed by `products_name_trgm_index`, a GIN trigram index on
  `normalize_search_text(name)`; filtered to `status = active` and sellable stores (join on the
  `stores_sellable_index` condition), excluding `is_sandbox`; paginated; min term length 2, also
  after normalization.
- **Why normalized**: Arabic search is P0 (PRD OQ-19, FR-I18N-5). Without it "احمر" doesn't find
  "أحمر". The first decision was a plain search.
- **Alternatives**: Scout/Meilisearch (new infra, not needed at demo scale).

## R17. Demo reset

- **Decision**: command `demo:reset`, scheduled daily at 03:07 UTC (two payment commands run at
  03:00). While no run has succeeded since 03:00, it is tried again at 04:07 and 05:07; by then every
  open payment page has expired. The time of the last success is kept in the cache, so a run that died
  counts as failed. One run at a time. It never runs by itself locally.
  - Closes the Stripe pages of unpaid orders first, outside any transaction, and asks for the refunds
    that still wait, which would be lost with their orders. A refund Stripe refuses is logged and does
    not block the reset.
  - Starts over, three tries at most, after a deadlock or when shoppers added an order or made a
    refund due while it ran.
  - Locks the orders' Stripe events, then the orders, then the store, the same order as payments, in
    the transaction that deletes and writes the demo store's data (data-model.md §Demo reset).
  - Does not pause the queue and deletes no queued job: jobs that hold an order have
    `DeleteWhenMissingModels` and end quietly when it is gone.
  - Payment pages of the orders it can delete carry a mark in their Stripe metadata. A late event with
    the mark and no order is ignored without an alert.
- **Why no pause** (owner decision D8, 2026-12-29; replaces US-DEMO-03 and spec 3.2 on this point): a
  pause would also hold up real refunds and emails, doesn't stop a job that is already running, and
  keeps a payment waiting that the reset needs settled. Row locks do the work instead.

## R18. Email

- **Decision**: Laravel mailables queued after commit; `mailpit` locally, Resend transport in
  production (`resend/resend-php`). P1 scope: order confirmation, refund completed, refund delayed
  (failed), store approved/rejected, password reset, confirmation code. Cancelling sends nothing by
  itself. Never to newsletter subscribers, and in production never to `is_demo` users (PRD OQ-33).

## R19. `cart_hash`

- **Decision**: SHA-256 hex of the cart lines sorted by `variant_id` as `variant_id:quantity`
  joined by `|`, then `|coupon:` + upper-case coupon code (or empty). Unit test proves order
  independence and coupon sensitivity.

## R20. Delegation

- **Decision**: levels per `CLAUDE.md`: L1 for identity/BFF auth, store status and suspension,
  checkout, inventory, webhooks, refunds, state machine, coupons-in-checkout; L2 for migrations,
  catalog CRUD, cart, alerts, demo, builder, featured; L3 for newsletter, stats, emails, single
  requests/resources; L4 for factories, seeders, PHPDoc and Pint fixes. If Gemini 4 Carbon is not
  listed in `agy models`, L1 work goes to L2 with high effort or stays at L0.

## R21. Vendor ledger and payouts

- **Decision**: owner decision 2026-12-09. A store's money is an append-only ledger
  (`vendor_ledger_entries`, schema v6) owned by a new `Ledger` module: `sale_credit` when payment
  confirms an order (vendor share = `grand_total_cents − platform_fee_cents`, available after
  `vendor_funds_hold_days` = 7), `refund_debit` in the transaction that cancels the paid order
  (PRD OQ-21, 2026-12-12), `payout_debit` when an admin records a payout (`vendor_payouts`). Balances are sums over the ledger, split by
  `available_at`, never stored. Unique `(order_id, type)` and per-payout indexes make credits and
  debits idempotent under webhook replays; `RecordVendorPayout` locks the store row so two payouts
  cannot both pass the available-balance check.
- **Rationale**: an append-only ledger with a hold period is how marketplaces account for seller
  money (it survives refunds after payout, gives an audit trail per movement and needs no
  reconciliation job). Payouts are recorded, not sent, because no money leaves the test account.
  Debiting at cancellation instead of at refund success means a pending or failed refund can never be
  paid out to the seller.
- **Alternatives**: a stored `balance_cents` column on `stores` (needs locking on every order and
  drifts from history); balance computed from orders on read (no audit trail of payouts, refunds
  after payout are invisible).

---

## R22. Hiding real people from the demo accounts

- **Decision**: one `Demo\Support\PersonalDataMask`, used by the resources that show people. It looks
  at the viewer's `demo_role` and the person's `is_demo`. Seeded people are `is_demo` users without a
  `demo_role`, so no schema change is needed (PRD OQ-23, 2026-12-12).
- **Rationale**: anyone can sign in with the demo accounts, and real visitors can register, order from
  the demo store and subscribe. Doing it in the resources keeps the data out of the response.
- **Alternatives**: hiding it in the page (the browser still receives it); hiding everyone (the demo
  would look empty).

## R23. Password reset and email confirmation

- **Decision**: Laravel's password broker with a 30-minute token for the reset; a 6-digit code, stored
  hashed in the cache for 15 minutes, for confirming an email. The BFF calls both; the links open
  frontend pages (PRD OQ-26, 2026-12-12).
- **Rationale**: the framework covers the reset, and a short-lived code needs no table.
- **Alternatives**: signed confirmation links (the built page asks for a code).

---

## Open items carried forward (not blocking the plan)

| Item | Owner action | Blocks |
|---|---|---|
| ~~OQ-10 Stripe country / Connect test mode / Accounts v2 events~~ | Closed 2026-12-09: no Stripe Connect (R6, R21) | — |
| ~~OQ-13 repo layout and DB~~ | Approved 2026-12-09: `backend/` + `frontend/`, PostgreSQL 16 | — |
| ~~Dependency approval (R3, R6, R11, R14, R18)~~ | Approved 2026-12-09: Sanctum, stripe-php, Intervention Image, flysystem S3 (R2), Scramble, Resend | — |
| Update spec §14.2 to the approved layout | Edit `docs/CommerceHub-Project-Spec-v3.md` | None |
| ~~New folders~~ | Approved 2026-12-09: `app/Domain/*`, `app/Support`, `docker/`, `database/seeders/data/`, and `User` moved to `app/Domain/Identity/Models` | — |
| ~~Font list~~ | Decided 2026-12-09: the frontend owns the list; the backend mirrors its keys via `COMMERCE_FONTS` and still rejects unknown keys (US8 AC5) | — |
| ~~Product category level~~ | Decided 2026-12-09: products only in active level-2 categories, App rule only (no schema v6; recorded in plan.md Complexity Tracking) | — |
| OQ-1..3 newsletter scope | Confirm defaults | Step 2.7 only |
| `composer.json` PHP constraint `^8.3` vs runtime 8.5 | Decide whether to raise to `^8.4`/`^8.5` | None |
