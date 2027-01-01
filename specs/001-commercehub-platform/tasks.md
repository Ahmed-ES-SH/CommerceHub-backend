---

description: "Task list for the CommerceHub backend (Laravel API)"
---

# Tasks: CommerceHub Multi-Store Platform (Backend)

**Input**: Design documents from `specs/001-commercehub-platform/`: [plan.md](plan.md), [spec.md](spec.md),
[research.md](research.md), [data-model.md](data-model.md), [contracts/](contracts/README.md),
[quickstart.md](quickstart.md). Column definitions come from `../docs/CommerceHub-schema-v6.sql`
("schema v6"; tasks marked [X] before 2026-12-09 say "schema v5"); rules cited as "spec §" come from `../docs/CommerceHub-Project-Spec-v3.md`.

**Tests**: Required. Constitution III makes tests mandatory: every acceptance scenario needs at least
one test, and money, auth, isolation, inventory, state machine, webhook and refund code is
**test-first** (the test exists and fails before the implementation). Test tasks are listed before
the implementation they cover.

**Organization**: grouped by user story. All P1 stories (US1–US7) form the MVP (PRD P0). They are
ordered by build dependency, not by story number: stores → catalog → discovery → cart/checkout →
order endings → admin → demo. P2 stories follow the plan's Phase 2 order.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: can run in parallel (different files, no dependency on an unfinished task)
- **[Story]**: the spec user story (US1–US13) the task serves
- `(L1)`…`(L4)`: delegation level from `CLAUDE.md`; no tag means the phase default. L0 tasks are
  never delegated.

## Conventions for every task

- **Paths** are relative to `backend/` (the spec-kit root); `../` points at the monorepo root.
- **Domain code** lives in `app/Domain/<Module>/{Actions,Models,Enums,Policies,Data,Exceptions,Jobs,Queries,Handlers}`;
  HTTP code in `app/Http/{Controllers/Api/<Group>,Middleware,Requests,Resources}` (plan §Project Structure).
- **Create files** with `php artisan make:* --no-interaction` (tests: `php artisan make:test --pest`,
  `--unit` for unit tests) and run PHP inside the `api` container (local PHP has no `pdo_pgsql`).
- **Controllers** only validate (Form Request), load the resource through a lookup scoped to the user's store (or to the user), authorize it with
  its Policy (ownership failures use `Response::denyAsNotFound()` so both layers answer `404`; research
  R15), call one Action
  and return a Resource. Errors are thrown as `ApiException` with an `ErrorCode`
  ([contracts/README.md](contracts/README.md)).
- **Transactions**: no Stripe call inside `DB::transaction`; side effects (jobs, alerts,
  revalidation, mail, file deletes) are dispatched `afterCommit()`.
- **Constrained fields** cite `data-model.md` `Entity.field`; the canonical rule lives there and in
  schema v5. A task only restates a rule when it narrows it.
- **Definition of done (constitution I)** for every implementation task, in order:
  `vendor/bin/pint --dirty --format agent` → `clean-code-guard` on changed production files →
  `test-guard` on changed tests → `php artisan test --compact` on the affected tests (L1 tasks:
  the full suite). Findings are fixed or waived with a reason.
- **Traceability**: test names or `describe` blocks carry the `US*`/`FR-*` IDs shown in the task.

---

## Phase 1: Setup (Shared Infrastructure)

**Purpose**: a PostgreSQL-backed Docker stack, the approved dependencies and tooling (plan steps
0.1, 0.2, 0.7). **Level**: L0.

- [X] T001 Create the API image in `docker/php/Dockerfile`: PHP 8.5 CLI/FPM with `pdo_pgsql`, `redis`, `intl`, `pcntl`, and `imagick` (or `gd` built with WebP), plus Composer
- [X] T002 Fill `../compose.yaml` with services `api`, `queue` (`php artisan queue:work redis`), `scheduler` (`php artisan schedule:work`), `postgres` (16), `redis` (7) and `mailpit`, with healthchecks and a named Postgres volume; add `docker/postgres/init/01-create-test-db.sql` creating `commercehub_test` and enabling `pg_trgm` in both databases
- [X] T003 Update `../Makefile`: remove the `mysql` target; add `up`, `down`, `sh`, `migrate`, `test`, `pint` targets that run inside the `api` container
- [X] T004 Install the dependencies approved on 2026-12-09 inside the `api` container: `composer require laravel/sanctum stripe/stripe-php intervention/image league/flysystem-aws-s3-v3 dedoc/scramble resend/resend-php`, then `php artisan install:api --no-interaction` (creates `routes/api.php` and the Sanctum migration); confirm installed versions with `composer show --direct`
- [X] T005 Rewrite `.env.example` for the stack: `DB_CONNECTION=pgsql`, `QUEUE_CONNECTION=redis`, `CACHE_STORE=redis`, `MAIL_MAILER=smtp` to mailpit, and **placeholder-only** keys `STRIPE_KEY`, `STRIPE_WEBHOOK_SECRET`, `STRIPE_CONNECT_WEBHOOK_SECRET`, `STRIPE_PMC_ID`, `BFF_SHARED_SECRET`, `REVALIDATE_SECRET`, `NEXT_REVALIDATE_URL`, `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_BUCKET`, `R2_ENDPOINT`, `R2_PUBLIC_BASE_URL`, `IMAGES_DISK=public`, `COMMERCE_FONTS` (font keys from the frontend's registry), `RESEND_API_KEY`, `DEMO_STRIPE_ACCOUNT_ID` (no real values; never touch `.env`)
- [X] T006 Switch `phpunit.xml` to PostgreSQL: `DB_CONNECTION=pgsql`, `DB_HOST=postgres`, `DB_DATABASE=commercehub_test`, remove the SQLite `:memory:` and `DB_URL` entries; keep `QUEUE_CONNECTION=sync`, `CACHE_STORE=array`, `MAIL_MAILER=array`
- [X] T007 [P] Write `tests/Feature/DatabaseDriverTest.php`: fails unless `DB::connection()->getDriverName() === 'pgsql'` (research R4, plan risk "SQLite defaults")
- [X] T008 [P] Configure integrations: `r2` disk (S3 driver, R2 endpoint, `url` = `R2_PUBLIC_BASE_URL`, `visibility` public) in `config/filesystems.php`, and `IMAGES_DISK` (`public` for local development, `r2` in production) read as `config('commerce.image.disk')`; `stripe`, `bff`, `revalidate` and `resend` keys in `config/services.php`; a `resend` mailer in `config/mail.php`
- [X] T009 [P] Configure Scramble in `config/scramble.php`: document `api/*` routes, serve `/docs/api.json` outside production only (research R14)
- [X] T010 [P] Add CI workflow `../.github/workflows/backend.yml`: services `postgres:16` and `redis:7`; steps `composer install`, `vendor/bin/pint --test`, `php artisan test`, `php artisan checkout:prove-concurrency` (enabled once T130 lands), and export `/docs/api.json` as an artifact for `frontend/`

**Checkpoint**: `docker compose up -d --build` starts all services; `php artisan test --compact` runs on PostgreSQL.

---

## Phase 2: Foundational (Blocking Prerequisites)

**Purpose**: schema v5, error format, models, middleware, authentication and the shared domain
primitives (Stripe boundary, webhook pipeline, inventory, order transitions, alerts, images,
revalidation) that several stories depend on (plan steps 0.3–0.6, 1.1).

**⚠️ CRITICAL**: no user story work starts until this phase is complete.

### Schema v5 → migrations (L2; research R2)

> Write T011–T014 first; they must fail until the migrations exist.

- [X] T011 [P] Write `tests/Database/SchemaParityTest.php`: for every named CHECK, unique/partial/GIN index, composite FK, generated column and trigger in `../docs/CommerceHub-schema-v5.sql`, assert it exists by exact name via `pg_constraint`, `pg_indexes`, `pg_trigger` (NFR-DATA-1..4, PRD R9)
- [X] T012 [P] Write `tests/Database/StatusTransitionGuardsTest.php`: the `orders_status_transition_guard` trigger accepts every legal pair and rejects every illegal pair of `data-model.md` `Order.status` (Order status axis table); the transition CHECKs on `order_status_history` (status-axis rows) and `store_status_history` (`store_status_history_transition_check`) reject illegal rows (spec §20.2)
- [X] T013 [P] Write `tests/Database/LatePaymentRefundTest.php`: replay `../docs/verify-late-payment-refund.sql` step by step with factories and assert the same end state, at database level only (constraints and trigger accept it); the webhook path is covered by `tests/Feature/Payments/LatePaymentTest.php` in US5 (US5 AC3, AC5)
- [X] T014 [P] Write `tests/Database/TenantForeignKeysTest.php`: composite `(store_id, id)` FKs reject cross-store rows for `data-model.md` `CartItem.store_id`, order items, product images and coupons on orders (NFR-TEN-4)
- [X] T015 Adapt `database/migrations/0001_01_01_000000_create_users_table.php` to schema v5 `users` (`data-model.md` `User.email`, `User.demo_role`, `is_platform_admin`, `is_demo`); drop the `sessions` table (token auth); keep `password_reset_tokens` only if schema v5 has it
- [X] T016 Keep `cache`, `jobs`, `job_batches`, `failed_jobs` in `database/migrations/0001_01_01_000001_create_cache_table.php` and `0001_01_01_000002_create_jobs_table.php` unchanged (failed jobs are needed for webhook retries; research R2 note)
- [X] T017 Create `database/migrations/2026_12_09_000100_create_stores_tables.php`: `stores`, `store_status_history` with every schema v5 constraint for `data-model.md` `Store.slug`, `Store.owner_id`, `Store.status`, `Store.rejection_reason`, `Store.reviewed_at`, `Store.theme`, `Store.stripe_charges_enabled`, `Store.logo_object_key`, and `store_status_history_transition_check`
- [X] T018 Create `database/migrations/2026_12_09_000200_create_catalog_tables.php`: `CREATE EXTENSION IF NOT EXISTS pg_trgm`; `categories` (generated `level`/`parent_level`, composite parent FK; `data-model.md` `Category.slug`, `Category.parent_id`, `Category.name`), `store_pages` (`StorePage.draft_sections`, `StorePage.published_sections`, `StorePage.schema_version`), `products` (`Product.slug`, `Product.status`, `Product.archived_at`, `Product.featured_status`, `Product.featured_at`, `products_name_trgm_index`), `product_variants` (`ProductVariant.sku`, `ProductVariant.attributes`, `ProductVariant.options_signature`, `ProductVariant.price_cents`, `ProductVariant.compare_at_price_cents`, `ProductVariant.on_hand`, `ProductVariant.reserved`, `ProductVariant.status`), `product_images` (`ProductImage.object_key`, `ProductImage.variant_id`)
- [X] T019 Create `database/migrations/2026_12_09_000300_create_inventory_and_cart_tables.php`: `inventory_movements` (`data-model.md` `InventoryMovement.type`, `InventoryMovement.on_hand_delta`, `InventoryMovement.reserved_delta`, `InventoryMovement.order_id`, `inventory_movements_exactly_once`) and `cart_items` (`CartItem.quantity`, `CartItem.variant_id`, `CartItem.store_id`)
- [X] T020 Create `database/migrations/2026_12_09_000400_create_orders_and_payments_tables.php` in FK order: `coupons` (`data-model.md` `Coupon.code`, `Coupon.type`, `Coupon.amount_cents`, `Coupon.percent_bps`, `Coupon.min_subtotal_cents`, `Coupon.starts_at`, `Coupon.expires_at`, `Coupon.usage_limit`, `Coupon.used_count`), `orders` (`data-model.md` `Order.status`, `Order.payment_status`, `Order.fulfillment_status` with the axes-consistency and fulfillment-only-when-confirmed checks, the totals equation and caps, `Order.number` sequence default, `Order.cart_hash`, `Order.reserved_until`, `Order.shipping_address`, `Order.coupon_code`, one-pending and coupon-once partial uniques), `order_items` (`OrderItem.quantity`, `OrderItem.line_total_cents`), `payment_events` (`PaymentEvent.stripe_event_id`, `PaymentEvent.endpoint`, `PaymentEvent.payload_format`, `PaymentEvent.livemode`, `PaymentEvent.outcome`), `order_status_history` (`OrderStatusChange.axis`, `OrderStatusChange.actor_type`, `OrderStatusChange.actor_id`)
- [X] T021 Create `database/migrations/2026_12_09_000500_create_alerts_and_newsletter_tables.php`: `admin_alerts` (`data-model.md` `AdminAlert.type`, `AdminAlert.order_id`, `AdminAlert.message`, one-open partial unique) and `store_newsletter_subscribers` (`NewsletterSubscriber.email`, `NewsletterSubscriber.unsubscribed_at`)
- [X] T022 Create `database/migrations/2026_12_09_000600_create_p2_tables.php`: `user_addresses`, `sandbox_sessions` exactly as schema v5 (models only in this plan)
- [X] T023 Create `database/migrations/2026_12_09_000700_create_orders_status_transition_guard.php`: the plpgsql function and `orders_status_transition_guard` trigger from schema v5 via `DB::statement`, with `down()` dropping both
- [X] T024 Run `php artisan migrate:fresh` in the `api` container and fix `database/migrations/*` until `tests/Database/*` (T011–T014) pass

### Support: config, money, errors (L2)

- [X] T025 [P] Create `config/commerce.php` with every key in `data-model.md` §Configuration values plus the rate limits in [contracts/README.md](contracts/README.md) §Rate limits
- [X] T026 [P] Write `tests/Unit/Support/MoneyTest.php`: `roundHalfUp` rounds .5 up, handles exact division, zero and large values (NFR-DATA-4)
- [X] T027 Implement `app/Support/Money.php` with `roundHalfUp(int $numerator, int $denominator): int` using integer arithmetic only (research R10)
- [X] T028 [P] Create `app/Support/ErrorCode.php`: backed enum with every code in [contracts/README.md](contracts/README.md) §Error shape and an `httpStatus(): int` method
- [X] T029 [P] Write `tests/Feature/Support/ErrorFormatTest.php`: validation → `422 VALIDATION_FAILED` with `errors`; missing token → `401 UNAUTHENTICATED`; policy denial → `403 FORBIDDEN`; missing model → `404 NOT_FOUND`; throttle → `429 TOO_MANY_REQUESTS`; `ApiException` → its code, message and `details` (FR-043)
- [X] T030 Implement `app/Support/ApiException.php` (ErrorCode, message, optional `details` array) and register JSON rendering for `api/*` in `bootstrap/app.php` `withExceptions()` so T029 passes (research R13)

### Enums and models (L4 except state machines)

- [X] T031 [P] Write `tests/Unit/Orders/OrderTransitionsTest.php`: the full `OrderStatus` matrix matches `data-model.md` `Order.status` (and the trigger in T012); `PaymentStatus` and `FulfillmentStatus` allow only the transitions in `data-model.md` `Order.payment_status` and `Order.fulfillment_status` (FR-029) (L1)
- [X] T032 [P] Write `tests/Unit/Stores/StoreStatusTransitionsTest.php`: `StoreStatus::canTransitionTo()` allows only the pairs in `data-model.md` §Store status machine (`Store.status`) (FR-006)
- [X] T033 [P] Create order enums with `canTransitionTo()` in `app/Domain/Orders/Enums/`: `OrderStatus` (`data-model.md` `Order.status`), `PaymentStatus` (`Order.payment_status`), `FulfillmentStatus` (`Order.fulfillment_status`), `OrderStatusAxis`, `OrderActorType` (`data-model.md` `OrderStatusChange.actor_type`), `OrderStatusReason` (reasons in the Order status axis table) so T031 passes (L1)
- [X] T034 [P] Create `app/Domain/Stores/Enums/StoreStatus.php` so T032 passes
- [X] T035 [P] Create the remaining enums: `app/Domain/Catalog/Enums/{ProductStatus,FeaturedStatus,VariantStatus}.php`, `app/Domain/Inventory/Enums/InventoryMovementType.php`, `app/Domain/Coupons/Enums/CouponType.php`, `app/Domain/Payments/Enums/{PaymentEventOutcome,WebhookEndpoint,PayloadFormat}.php`, `app/Domain/Alerts/Enums/AdminAlertType.php`, `app/Domain/Identity/Enums/DemoRole.php` (values per the matching `data-model.md` fields)
- [X] T036 Move `app/Models/User.php` to `app/Domain/Identity/Models/User.php` (add `HasApiTokens`, casts, `store()` relation, `isVendor()`, `isPlatformAdmin()`), update `config/auth.php` and `database/factories/UserFactory.php`
- [X] T037 [P] Create `app/Domain/Stores/Models/{Store,StoreStatusChange}.php`: casts for `data-model.md` `Store.status`, `Store.theme`, `Store.stripe_requirements`; `canSell()`, `scopeSellable()` (excludes `is_sandbox`, uses the `stores_sellable_index` condition) and `isWritable()` exactly as `data-model.md` §Store
- [X] T038 [P] Create `app/Domain/Catalog/Models/{Category,Product,ProductVariant,ProductImage}.php` and `app/Domain/StorePages/Models/StorePage.php` with casts and relations; `ProductVariant::available()` = `on_hand − reserved` (`data-model.md` `ProductVariant.on_hand`, `ProductVariant.reserved`)
- [X] T039 [P] Create `app/Domain/Inventory/Models/InventoryMovement.php`, `app/Domain/Cart/Models/CartItem.php`, `app/Domain/Coupons/Models/Coupon.php`
- [X] T040 [P] Create `app/Domain/Orders/Models/{Order,OrderItem,OrderStatusChange}.php` (route key `number`), `app/Domain/Payments/Models/PaymentEvent.php`, `app/Domain/Alerts/Models/AdminAlert.php`, `app/Domain/Newsletter/Models/NewsletterSubscriber.php`, `app/Domain/Identity/Models/UserAddress.php`, `app/Domain/Demo/Models/SandboxSession.php`
- [X] T041 Create one factory per model in `database/factories/` bound with the `#[UseFactory]` attribute (confirm via `search-docs`), with states: Store `pending`/`active`/`rejected`/`suspended`/`sellable` (active + Stripe account + charges enabled); Product `active`/`archived`; Variant `withStock(int)`; Order `pendingPayment`/`paid`/`expired`; PaymentEvent `checkoutCompleted(Order)`; Coupon `fixed`/`percentage` (L4)
- [X] T042 Write `tests/Feature/Stores/SellabilityTest.php`: `canSell()` and `sellable()` agree for every status × charges × sandbox combination (FR-007)

### HTTP foundation (L1)

- [X] T043 [P] Write `tests/Feature/Http/TrustBffClientTest.php`: `X-Client-IP` replaces the request IP only with a valid `X-BFF-Secret` (constant-time compare); otherwise ignored (NFR-SEC-3, research R5)
- [X] T044 [P] Write `tests/Feature/Http/RoleMiddlewareTest.php`: user without store on a vendor route → `403 FORBIDDEN`; non-admin on an admin route → `403 FORBIDDEN`; suspended store mutation → `403 STORE_NOT_WRITABLE`; a route exempt from `EnsureStoreWritable` (a test-only route registered in the test) is still allowed; the real fulfillment and cancel routes are checked in US5/US6 (FR-002, FR-008)
- [X] T045 Implement `app/Http/Middleware/TrustBffClient.php` so T043 passes
- [X] T046 Implement `app/Http/Middleware/{EnsureVendor,EnsurePlatformAdmin,EnsureStoreWritable}.php`; `EnsureVendor` binds `$request->user()->store` into the container for vendor controllers (research R15); register aliases in `bootstrap/app.php`
- [X] T047 Define the named rate limiters (`auth`, `cart-preview`, `availability`, `search`, `checkout`, `store-registration`, `newsletter`, default authenticated) from `config('commerce')` and enable `Model::preventLazyLoading()` outside production in `app/Providers/AppServiceProvider.php`
- [X] T048 Lay out `routes/api.php` with the five groups and middleware stacks from [contracts/README.md](contracts/README.md) §Base and groups (public, customer, vendor, admin, webhooks); webhook routes exclude BFF middleware

### Authentication (L1; US1 prerequisite, FR-001..FR-004)

- [X] T049 [P] Write `tests/Feature/Identity/AuthTest.php`: register returns `201` with token, `expires_at` 7 days out and `Me`; email stored trimmed and lower-cased (`data-model.md` `User.email`); duplicate email `422`; login wrong password `422` generic message; logout deletes the current token and the token then gets `401`; expired token `401`; `GET /api/me` shape per [contracts/customer.md](contracts/customer.md) (US-AUTH-01, US-AUTH-02)
- [X] T050 Create `app/Http/Requests/Auth/{RegisterRequest,LoginRequest}.php`
- [X] T051 Implement `app/Domain/Identity/Actions/{RegisterUser,IssueApiToken,RevokeCurrentToken}.php` (`createToken(..., expiresAt: now()->plus(weeks: 1))`, research R3)
- [X] T052 Implement `app/Http/Controllers/Api/Customer/{AuthController,MeController}.php` and `app/Http/Resources/MeResource.php`; wire routes under throttle `auth` so T049 passes
- [X] T053 Schedule `sanctum:prune-expired --hours=24` daily in `routes/console.php`

### Shared domain primitives (L1)

- [X] T054 ~~Stripe spike (Connect test mode, Accounts v2 events)~~ **Dropped 2026-12-09** (no Stripe Connect, research R6)
- [X] T055 [P] Write `tests/Feature/Inventory/InventoryActionsTest.php` (test-first): reserve uses the conditional update and reserves nothing if any line is short (`InsufficientStock` with variant ids); lines locked in `variant_id` order; commit/release/restock/adjust write the movement rows in `data-model.md` §InventoryMovement with `on_hand_after`/`reserved_after`; a second call for the same `(order, variant, type)` is a no-op; `reserved ≤ on_hand` always holds (FR-026)
- [X] T056 Implement `app/Domain/Inventory/Actions/{ReserveStock,CommitStock,ReleaseStock,RestockOrder,AdjustStock}.php` and `app/Domain/Inventory/Exceptions/InsufficientStock.php` (maps to `422 INSUFFICIENT_STOCK` with `details.variant_ids`) so T055 passes; these are the only writers of `data-model.md` `ProductVariant.on_hand` and `ProductVariant.reserved` (research R9)
- [X] T057 [P] Write `tests/Feature/Orders/TransitionOrderTest.php` (test-first): each axis change writes exactly one `OrderStatusChange` in the same transaction with actor, reason and optional `payment_event_id`; illegal change throws `ILLEGAL_TRANSITION`; `confirmed_at`, `paid_at`, `expired_at`, `cancelled_at`, `shipped_at`, `delivered_at` set as schema v5 requires (FR-029)
- [X] T058 Implement `app/Domain/Orders/Actions/TransitionOrder.php` so T057 passes (research R8)
- [X] T059 [P] Write `tests/Feature/Payments/StripeGatewayTest.php` (test-first) with a fake stripe-php HTTP client (confirm the hook in the installed version, for example `ApiRequestor::setHttpClient`): each write sends its request object's `Idempotency-Key` and parameters (`application_fee_amount`, `transfer_data[destination]`, `expires_at`, `reverse_transfer`, `refund_application_fee`); a Stripe API error becomes `PaymentProviderUnavailable`; `constructEvent` rejects a bad signature for each endpoint secret (FR-028, FR-034)
- [X] T060 Implement `app/Domain/Payments/StripeGateway.php`, the only class calling Stripe, so T059 passes. Each write takes a readonly request object from `app/Domain/Payments/Data/` that carries its idempotency key ([contracts/integrations.md](contracts/integrations.md) §Outbound): `createCheckoutSession(CheckoutSessionRequest)`, built by `CheckoutSessionRequest::forOrder(Order)` (amount `grand_total_cents`, `metadata.order_id`, `client_reference_id` = order number, `payment_method_configuration`, expiry from `checkout_session_minutes`); `expireCheckoutSession(ExpireSessionRequest)`; `createRefund(RefundRequest)`, built by `RefundRequest::forOrder(Order)` (full amount). Reads: `constructEvent(payload, signature)`. No Connect calls. Stripe errors become `PaymentProviderUnavailable` (`502`) (research R6)
- [X] T061 [P] Write `tests/Feature/Alerts/RaiseAdminAlertTest.php`: one open alert per `(type, order_id)` via `insertOrIgnore` (`data-model.md` `AdminAlert.type`, `AdminAlert.order_id`); message truncated to 500 chars and contains no Stripe secret, token or card data (`AdminAlert.message`); raised only after the surrounding transaction commits (FR-038)
- [X] T062 Implement `app/Domain/Alerts/Actions/RaiseAdminAlert.php` so T061 passes
- [X] T063 [P] Write `tests/Feature/Payments/WebhookIngestTest.php` (test-first): invalid signature `400` and nothing stored; `livemode=true` `400` and nothing stored; valid event stored once in `payment_events` with `endpoint` and `payload_format` (`data-model.md` `PaymentEvent.endpoint`, `PaymentEvent.payload_format`, `PaymentEvent.livemode`) and one `ProcessPaymentEvent` dispatched; duplicate delivery `200` with no second job; each endpoint uses its own secret (FR-028)
- [X] T064 Implement `app/Domain/Payments/Actions/RecordPaymentEvent.php` (`INSERT … ON CONFLICT (stripe_event_id) DO NOTHING`, returns whether new) and `app/Http/Controllers/Api/Webhooks/StripeWebhookController.php` (`platform`, `connect`) so T063 passes (research R7)
- [X] T065 [P] Write `tests/Feature/Payments/ProcessPaymentEventTest.php` (test-first): routes the event to the handler registered for its type; unknown type → `ignored`; handler state mismatch or SQLSTATE `23514` on `orders_status_transition_guard` → `ignored` with error logged and no retry; unexpected error retried 5 times, then `outcome=failed`, `error` stored without secrets and one `webhook_processing_failed` alert (`data-model.md` `PaymentEvent.outcome`) (NFR-OPS-1)
- [X] T066 Implement `app/Domain/Payments/Jobs/ProcessPaymentEvent.php` and the handler contract `app/Domain/Payments/Handlers/PaymentEventHandler.php` plus a type → handler map in `config/commerce.php` (`webhook_handlers`) so T065 passes; handlers lock the related order with `lockForUpdate()`
- [X] T067 [P] Write `tests/Feature/Support/ImageProcessorTest.php` with `Storage::fake()` on the images disk: JPEG/PNG/WebP accepted by content; spoofed extension, over-limit size and non-image rejected; output re-encoded to WebP in the configured sizes with EXIF/GPS removed; object keys match `data-model.md` `ProductImage.object_key` and `Store.logo_object_key` shapes (FR-009, FR-013)
- [X] T068 Implement `app/Support/ImageProcessor.php` (Intervention Image; accepts an uploaded file or raw image bytes, writes to `config('commerce.image.disk')`) and `app/Support/Jobs/DeleteStoredObjects.php` (queued, after commit) so T067 passes (research R11) (L2)
- [X] T069 [P] Write `tests/Feature/Support/RevalidateStorefrontTest.php` with `Http::fake()`: POSTs `{"tags": [...]}` with the bearer secret to `NEXT_REVALIDATE_URL`; a second dispatch for the same store within 10 s is dropped; store jobs send `store:{id}`, platform jobs send `featured` and `store-directory`; failures retried 3 times then logged (FR-016)
- [X] T070 Implement `app/Support/Jobs/RevalidateStorefront.php` (`ShouldQueue`, `ShouldBeUnique`, `#[UniqueFor(10)]`, `uniqueId()`, dispatched `afterCommit()`) with named constructors `forStore(Store)` and `forPlatformHome()` so T069 passes (research R12) (L2)

### Schema v6: no Stripe Connect, vendor ledger (owner decision 2026-12-09; L1)

- [X] T210 Port schema v6: remove the `stripe_*` store columns, `orders.stripe_destination_account_id` and `payment_events` `endpoint`/`payload_format`/`stripe_account_id` from the migrations; add `vendor_payouts` and `vendor_ledger_entries` with every named constraint and index; `Store::canSell()` = active, `sellable()` and `stores_sellable_index` on status only; models `app/Domain/Ledger/Models/{VendorLedgerEntry,VendorPayout}` with factories; remove Connect from `StripeGateway`, `CheckoutSessionRequest`, `WebhookEndpoint`, the connect webhook route, `STRIPE_CONNECT_WEBHOOK_SECRET`, the factory `sellable` state and the resources' `stripe` blocks; `ErrorCode::InsufficientBalance` replaces `StripeNotConnected`; config `vendor_funds_hold_days` = 7; update `SchemaParityTest` (v6), `SellabilityTest`, `StripeGatewayTest`, `WebhookIngestTest`, `VendorStoreTest`

**Checkpoint**: migrations match schema v6, the error format, auth, webhook ingest and the shared
primitives are green. Story phases can start.

---

## Phase 3: User Story 2 - Open a store, get approved and get paid (Priority: P1) 🎯 MVP

**Goal**: a user creates one store, an admin approves or rejects it, the vendor resubmits, uploads a
logo and sees its balance; the store sells when active (no Stripe Connect, 2026-12-09).

**Independent Test**: create a store → admin rejects with a reason → vendor resubmits → admin
approves → store appears in `GET /api/stores` (quickstart #3).

**Level**: L1 (store status) / L2 (logo, resources, balance reads).

### Tests for User Story 2 ⚠️ write first, confirm they fail

- [X] T071 [P] [US2] Write `tests/Feature/Stores/CreateStoreTest.php`: new store is `pending` with `submitted_at` and one history row by the vendor (AC1); second store `422 STORE_ALREADY_EXISTS` (AC2, `data-model.md` `Store.owner_id`); invalid or taken slug `422` (`Store.slug`); throttle `store-registration`
- [X] T072 [P] [US2] Write `tests/Feature/Stores/ChangeStoreStatusTest.php`: each allowed transition updates `stores` and writes exactly one history row in one transaction; reject without reason refused, with reason sets `Store.rejection_reason` and `Store.reviewed_at`; `rejected → active` refused with `409 ILLEGAL_TRANSITION` (FR-006; covers US6 AC2, AC3)
- [X] T073 [P] [US2] Write `tests/Feature/Stores/ResubmitStoreTest.php`: vendor sees the latest rejection reason in `GET /api/vendor/store` (AC3); resubmit returns to `pending` and resets `submitted_at`; the 4th resubmission within 24 h → `429 RESUBMIT_LIMIT_REACHED` (AC4, FR-011)
- [X] T074 [P] [US2] Write `tests/Feature/Stores/StoreLogoTest.php`: wrong type, > 2 MB or disguised file `422`; valid logo stored in two sizes with `logo` URLs in `VendorStore`; replacing deletes the old object only after commit; no logo → `initials` (AC6, FR-009)
- [X] T075 [US2] ~~Write `StripeOnboardingTest.php`~~ **Dropped 2026-12-09** (no Stripe Connect, research R6); replaced by T211
- [X] T076 [P] [US2] Write `tests/Unit/Policies/StorePolicyTest.php` with in-memory models: only the owner may update, resubmit, change the logo and start Stripe onboarding for their store; only platform admins have the `review` ability (approve, reject, suspend, reactivate) (spec §20.1, FR-041)

### Implementation for User Story 2

- [X] T077 [US2] Implement `app/Domain/Stores/Actions/ChangeStoreStatus.php`: the only writer of `data-model.md` `Store.status`, including the initial `null → pending` history entry for new stores; validates with `StoreStatus::canTransitionTo()`, writes `Store.rejection_reason`, `Store.reviewed_at`, `reviewed_by`, `Store.submitted_at` and one `StoreStatusChange` in one transaction; after commit dispatches the side effects in the status machine table that exist so far (revalidation) (L1)
- [X] T078 [US2] Implement `app/Domain/Stores/Actions/{CreateStore,ResubmitStore}.php` (resubmit limit counted from `store_status_history`, `config('commerce.store_resubmit_limit')`) and `app/Http/Requests/Store/CreateStoreRequest.php` (`data-model.md` `Store.slug`; `STORE_ALREADY_EXISTS` per `Store.owner_id`). Neither action writes `Store.status` itself: `ResubmitStore` calls `ChangeStoreStatus` (`rejected → pending`), and `CreateStore` inserts the store with the column default and lets `ChangeStoreStatus` write the `null → pending` history row in the same transaction (constitution IV)
- [X] T079 [US2] Implement `app/Http/Resources/{VendorStoreResource,StoreStatusChangeResource,AdminStoreResource}.php` per [contracts/vendor.md](contracts/vendor.md) `VendorStore` and [contracts/admin.md](contracts/admin.md)
- [X] T080 [US2] Implement `app/Domain/Stores/Policies/StorePolicy.php` (auto-discovered from the module's `Policies` folder; confirm with `search-docs`) so T076 passes; the controllers in T081–T084 authorize with it
- [X] T081 [US2] Implement `app/Http/Controllers/Api/Customer/StoreController.php` (`POST /api/stores`) and `app/Http/Controllers/Api/Vendor/StoreController.php` (`GET`/`PATCH /api/vendor/store` for name and description, `POST /resubmit`, `GET /history`) with `app/Http/Requests/Vendor/UpdateStoreRequest.php`; register routes
- [X] T082 [US2] Implement `app/Http/Controllers/Api/Admin/StoreReviewController.php` (`POST /api/admin/stores/{id}/approve`, `/reject` with `app/Http/Requests/Admin/RejectStoreRequest.php`, reason required ≤ 1000) calling `ChangeStoreStatus`
- [X] T083 [US2] Implement `app/Domain/Stores/Actions/{UpdateStoreLogo,RemoveStoreLogo}.php`, `app/Http/Requests/Vendor/StoreLogoRequest.php` and `app/Http/Controllers/Api/Vendor/StoreLogoController.php` (`config('commerce.image.logo_sizes')`, `data-model.md` `Store.logo_object_key`; revalidate after commit) (L2)
- [X] T084 [US2] ~~Implement Stripe onboarding actions and controller~~ **Dropped 2026-12-09** (no Stripe Connect, research R6); replaced by T212
- [X] T211 [P] [US2] Write `tests/Feature/Ledger/VendorBalanceTest.php`: `GET /api/vendor/balance` splits entries by `available_at` into available and pending with `next_available_at`; `GET /api/vendor/ledger` newest first, `type` filter; `GET /api/vendor/payouts`; another store's entries never appear; a user without a store `403` (AC5, FR-010)
- [X] T212 [US2] Implement `app/Domain/Ledger/Queries/StoreBalance.php`, `app/Http/Resources/{VendorLedgerEntryResource,VendorPayoutResource}.php` and `app/Http/Controllers/Api/Vendor/BalanceController.php` (balance, ledger, payouts) per [contracts/vendor.md](contracts/vendor.md) §Balance so T211 passes (L2)
- [X] T085 [US2] ~~Implement `ConnectedAccountUpdated` handler~~ **Dropped 2026-12-09** (no Stripe Connect, research R6)

- [x] T217 [US2] Store limits (FR-005, PRD OQ-25): extend `tests/Feature/Stores/CreateStoreTest.php` and the vendor store update tests first (name > 20 `422`, missing or empty description `422`, `slug` in `PATCH` ignored, editing works while `pending` and `rejected`), then change `CreateStoreRequest` and `UpdateStoreRequest`; shorten factory and seed names where needed (L3)
- [x] T218 [US2] Review race (FR-006): extend `tests/Feature/Stores/ChangeStoreStatusTest.php` first (approve and reject with an older `updated_at` → `409 STORE_CHANGED` and no history row), then add `updated_at` to `AdminStoreResource`, `RejectStoreRequest` and a new `ApproveStoreRequest`, compare it under the row lock in `ChangeStoreStatus`, and add the `ErrorCode` (L1)
- [x] T221 [P] [US2] Write `tests/Feature/Stores/DeleteStoreTest.php`: an unused store is deleted with its products, page, coupons and subscribers, files removed after commit, slug free again; with an order, payout or ledger entry `409 STORE_HAS_HISTORY` and nothing changes; suspended `403 STORE_NOT_WRITABLE`; demo vendor `403 DEMO_RESTRICTED` (FR-048) (P2)
- [x] T222 [US2] Implement `app/Domain/Stores/Actions/DeleteStore.php`, the `delete` ability in `StorePolicy` and `DELETE /api/vendor/store` in `app/Http/Controllers/Api/Vendor/StoreController.php`; revalidate after commit, so T221 passes (L1, P2)

**Checkpoint**: quickstart scenario 3 passes in tests; T071–T076 green.

---

## Phase 4: User Story 3 - Manage products, variants and stock (Priority: P1)

**Goal**: vendors manage products with variants, images and stock; admins manage two-level
categories; products with orders are archived, never deleted.

**Independent Test**: create a product with three variants and an image, try a duplicate SKU and a
6 MB image, adjust stock, archive a variant (quickstart #4).

**Level**: L2.

### Tests for User Story 3 ⚠️

- [X] T086 [P] [US3] Write `tests/Unit/Catalog/OptionsSignatureTest.php`: keys sorted, lower-cased `key:value` joined by `|`; empty attributes → `''` (`data-model.md` `ProductVariant.options_signature`)
- [X] T087 [P] [US3] Write `tests/Feature/Catalog/AdminCategoryTest.php`: create root and child; third level `422`; duplicate slug or sibling name `422`; delete used category `409`; vendor or customer cannot write (AC7, FR-014)
- [X] T088 [P] [US3] Write `tests/Feature/Catalog/VendorProductTest.php`: product saved with ≥ 1 variant, simple product has one variant with empty options (AC1); duplicate option combination or store SKU `422` (AC2); compare-at ≤ price or negative/non-integer price `422` (AC3); level-1 or inactive category `422` on create and update (`data-model.md` `Product.category_id`); initial stock written as `adjustment` movements; delete never-ordered → `204`, ordered → `409 PRODUCT_IN_ORDERS` (AC6); archiving the last active variant of an active product `422`
- [X] T089 [P] [US3] Write `tests/Feature/Catalog/ProductImageTest.php`: > 4 MB, wrong type, spoofed extension `422`; valid image stored in three sizes with GPS removed, `urls` built from the images disk URL (`R2_PUBLIC_BASE_URL` on R2); delete removes files after commit; `variant_id` not accepted (AC4, FR-013)
- [X] T090 [P] [US3] Write `tests/Feature/Catalog/StockAdjustmentTest.php`: adjustment with note records one movement (AC5); delta 0 `422`; result below `reserved` or 0 `422`; movements list filtered by variant
- [X] T091 [P] [US3] Write `tests/Unit/Policies/ProductPolicyTest.php` with in-memory models: the vendor of the product's store may view, update and delete it (variants, images and stock adjustments authorize through their product); any other vendor gets `denyAsNotFound()` (spec §20.1, FR-041)

### Implementation for User Story 3

- [X] T092 [P] [US3] Implement `app/Domain/Catalog/Support/OptionsSignature.php` so T086 passes
- [X] T093 [P] [US3] Implement admin categories: `app/Http/Requests/Admin/{StoreCategoryRequest,UpdateCategoryRequest}.php` (`data-model.md` `Category.slug`, `Category.parent_id`, `Category.name`), `app/Domain/Catalog/Actions/{SaveCategory,DeleteCategory}.php`, `app/Http/Resources/CategoryResource.php`, `app/Http/Controllers/Api/Admin/CategoryController.php`
- [X] T094 [US3] Implement `app/Domain/Catalog/Actions/CreateProduct.php`: product and variants in one transaction, initial stock through `AdjustStock`; and `app/Http/Requests/Vendor/StoreProductRequest.php` (`data-model.md` `Product.slug`, `Product.status`, `Product.category_id` (active level-2 only), `ProductVariant.sku`, `ProductVariant.attributes`, `ProductVariant.price_cents`, `ProductVariant.compare_at_price_cents`, `ProductVariant.on_hand`)
- [X] T095 [US3] Implement `app/Domain/Catalog/Actions/{UpdateProduct,DeleteProduct,AddVariant,UpdateVariant}.php` and their Form Requests in `app/Http/Requests/Vendor/` (`UpdateProduct` validates `data-model.md` `Product.category_id` like create); archiving sets `data-model.md` `Product.archived_at` / `ProductVariant.status`; variant updates never touch stock fields
- [X] T096 [US3] Implement `app/Domain/Catalog/Actions/{AddProductImage,UpdateProductImage,DeleteProductImage}.php` and `app/Http/Requests/Vendor/ProductImageRequest.php` using `ImageProcessor` (`data-model.md` `ProductImage.object_key`, `ProductImage.variant_id` always null)
- [X] T097 [US3] Implement `app/Http/Resources/{VendorProductResource,VariantResource,ProductImageResource,InventoryMovementResource}.php` per [contracts/vendor.md](contracts/vendor.md)
- [X] T098 [US3] Implement `app/Domain/Catalog/Policies/ProductPolicy.php` so T091 passes; the controllers in T099 authorize with it
- [X] T099 [US3] Implement `app/Http/Controllers/Api/Vendor/{ProductController,VariantController,ProductImageController,StockAdjustmentController,InventoryMovementController}.php` with lookups scoped through the bound store (`$store->products()->findOrFail($id)`, research R15); register vendor catalog routes

- [ ] T219 [US3] Product limits (FR-012, FR-013, PRD OQ-28): extend the product, variant and image tests first (4th option name, 51st active variant and 9th image `422`; an active product without an image is accepted), then add the limits to `app/Domain/Catalog/Support/CatalogLimits.php` and the Form Requests (L3)

**Checkpoint**: quickstart scenario 4 passes in tests; T086–T091 green.

---

## Phase 5: User Story 4 - Discover products and browse branded storefronts (Priority: P1)

**Goal**: home, directory, global search, storefront and product pages from sellable stores only;
live availability; vendor changes refresh only that store's pages within 60 s.

**Independent Test**: search `hoodie` returns results from two stores with store names; a suspended
store's products are absent; a price change triggers one `store:{id}` revalidation (quickstart #5).

**Level**: L2.

### Tests for User Story 4 ⚠️

- [X] T100 [P] [US4] Write `tests/Feature/Catalog/SearchTest.php`: only `active` products of sellable, non-sandbox stores; each result has `store {slug, name}`; ordered by similarity; `q` shorter than 2 `422`; throttle `search` (AC1, FR-015)
- [X] T101 [P] [US4] Write `tests/Feature/Catalog/StorefrontReadTest.php`: `GET /api/home` featured only `approved` newest first (≤ 12) and directory of sellable stores with logo or initials (AC2); store page returns `published_sections` and theme; unsellable or suspended store `404 STORE_UNAVAILABLE` with `{store: {slug, name}}`; product page omits stock; archived products and variants absent; category tree is two levels of active categories
- [X] T102 [P] [US4] Write `tests/Feature/Catalog/AvailabilityTest.php`: `available = on_hand − reserved`; `purchasable` false when archived or store unsellable; > 50 ids `422`; throttle `availability` (AC4, NFR-PERF-2)
- [X] T103 [P] [US4] Write `tests/Feature/Catalog/RevalidationWiringTest.php` with `Queue::fake()`: product price/status/archive, variant, image, logo and store status changes dispatch `RevalidateStorefront` for that store only, after commit; nothing is dispatched when the transaction rolls back (AC3, FR-016, NFR-TEN-5)

### Implementation for User Story 4

- [X] T104 [P] [US4] Implement `app/Domain/Catalog/Queries/SearchProducts.php` (ILIKE + `similarity()` on `products_name_trgm_index`, `Store::sellable()`, paginated; research R16)
- [X] T105 [P] [US4] Implement `app/Domain/Catalog/Queries/VariantAvailability.php` and `app/Http/Controllers/Api/Public/VariantAvailabilityController.php`
- [X] T106 [US4] Implement `app/Http/Resources/{StoreCardResource,ProductCardResource,ProductPageResource,StorefrontResource}.php` per [contracts/public.md](contracts/public.md) (initials derived from the store name)
- [X] T107 [US4] Implement `app/Http/Controllers/Api/Public/{HomeController,StoreDirectoryController,StorefrontController,ProductPageController,CategoryTreeController,SearchController}.php`; unsellable store → `ApiException(STORE_UNAVAILABLE)` with the store summary in `details`; register public routes with their throttles
- [X] T108 [US4] Create the default landing page when a store is created: extend `app/Domain/Stores/Actions/CreateStore.php` to insert a `StorePage` with a default `hero` + `featured_products` section in both `data-model.md` `StorePage.draft_sections` and `StorePage.published_sections` (FR-017)
- [X] T109 [US4] Dispatch `RevalidateStorefront::forStore()` after commit from the catalog actions in `app/Domain/Catalog/Actions/` (T094–T096), `ChangeStoreStatus`, `UpdateStoreLogo`/`RemoveStoreLogo`; `forPlatformHome()` on store status changes, so T103 passes

- [X] T220 [US4] Default landing page (FR-017, PRD OQ-27): update the `CreateStore` test first, then insert `hero` (store name, first 240 characters of the description) and `product_grid` (heading `All products`, or `كل المنتجات` for an Arabic seller, from `Accept-Language`) instead of `hero` + an empty `featured_products`, which breaks the new section rules (L3)

**Checkpoint**: quickstart scenario 5 passes in tests; T100–T103 green.

---

## Phase 6: User Story 1 - Shop across stores and pay for one store's cart (Priority: P1)

**Goal**: guest cart preview grouped by store, merge on login, server-computed quote, one pending
order per store with reservation, Stripe Checkout, confirmation only by webhook, cart cleared only
for the paid store.

**Independent Test**: preview a cart from two stores → register → merge → quote and checkout store A
→ simulate `checkout.session.completed` → order `confirmed/paid`, store B's items still in the cart
(quickstart #1, #2).

**Level**: L1 (checkout, inventory, webhook) / L2 (cart).

### Tests for User Story 1 ⚠️ test-first

- [X] T110 [P] [US1] Write `tests/Unit/Cart/CartHashTest.php`: SHA-256 of `variant_id:quantity` sorted by variant joined by `|` plus `|coupon:` + upper-case code; independent of line order; changes with quantity or coupon (`data-model.md` `Order.cart_hash`, research R19)
- [X] T111 [P] [US1] Write `tests/Unit/Checkout/ComputeOrderTotalsTest.php`: spec §8.2 with no discount: subtotal 28000 → shipping 1500, tax 3920, grand total 33420, platform fee 1400; tax and fee rounded once with `Money::roundHalfUp`, not per line; shipping free from `free_shipping_threshold_cents` (29999 pays shipping, 30000 does not) (FR-022, `data-model.md` `Order` totals; the §8.3 coupon example is tested in US10)
- [ ] T112 [P] [US1] Write `tests/Feature/Cart/CartPreviewTest.php`: lines grouped by store with subtotal and `can_sell`; `item_count` counts all items (AC1); unknown/archived variants only in `adjustments` as `removed_unavailable`; > 50 lines or quantity outside 1–10 `422` (`data-model.md` `CartItem.quantity`); throttle `cart-preview`; prices never read from the request (FR-020)
- [ ] T113 [P] [US1] Write `tests/Feature/Cart/CartMergeTest.php`: duplicates summed, capped at availability and at 10 with `quantity_reduced`; archived variants `removed_unavailable`; unsellable stores `removed_store_unavailable`; every adjustment reported (AC2, FR-021)
- [ ] T114 [P] [US1] Write `tests/Feature/Cart/CartItemsTest.php`: `GET /api/cart` grouped; `PUT` caps at availability; `DELETE` removes; another user's rows untouched
- [ ] T115 [P] [US1] Write `tests/Feature/Checkout/CheckoutQuoteTest.php`: totals computed on the server only (AC3); empty store cart `422 CART_EMPTY`; unsellable store `404 STORE_UNAVAILABLE`
- [ ] T116 [P] [US1] Write `tests/Feature/Checkout/StartCheckoutTest.php` (StripeGateway mocked): creates order with snapshot items, totals, address (`data-model.md` `Order.shipping_address`), `Order.reserved_until`, reserve movements and one history row, then exactly one `createCheckoutSession` call whose `CheckoutSessionRequest` has key `checkout-order-{id}`, amount = `grand_total_cents`, application fee = `platform_fee_cents`, destination = the store's `stripe_account_id`, `metadata.order_id`, `client_reference_id` = order number and a 31-minute expiry (AC3, FR-034); the order totals equal `GET quote` for the same cart (SC-008); same cart twice → same order, `reused: true`, `200` (AC4); changed cart → old Stripe session expired first, old order `expired`/`CUSTOMER_ABANDONED`, new order created (AC5); replacing an order whose old session already completed → `409 ORDER_ALREADY_PAID` and nothing changes; short stock `422 INSUFFICIENT_STOCK` and nothing reserved (AC6); Stripe failure → reservation released, order `expired`, `502 PAYMENT_PROVIDER_UNAVAILABLE`; store suspended mid-checkout `404 STORE_UNAVAILABLE` and cart kept; the 11th request in a minute → `429 TOO_MANY_REQUESTS` (throttle `checkout`, FR-042); all of it works for a shopper whose email is not verified (FR-004); Stripe is never called inside a transaction (assert `DB::transactionLevel() === 0` in the mock)
- [ ] T117 [P] [US1] Write `tests/Feature/Payments/CheckoutSessionCompletedTest.php`: completed event for a pending order with matching amount → stock committed, `confirmed`/`paid`, history with `payment_event_id`, only that store's cart rows deleted (AC7, FR-025); one `sale_credit` of `grand_total_cents − platform_fee_cents` available at `paid_at + vendor_funds_hold_days` (FR-010); delivering it again changes nothing, still one credit, and is recorded (SC-004)
- [ ] T118 [P] [US1] Write `tests/Feature/Orders/OrderStatusPollTest.php`: `GET /api/orders/{number}/status` returns the three statuses and never changes state (AC8); another user's number `404`

### Implementation for User Story 1

- [X] T119 [P] [US1] Implement `app/Domain/Cart/Support/CartHash.php` so T110 passes
- [X] T120 [P] [US1] Implement `app/Domain/Checkout/Actions/ComputeOrderTotals.php` and `app/Domain/Checkout/Data/OrderTotals.php` (readonly; takes the subtotal; the discount step is added in US10 by T183) so T111 passes (research R10)
- [ ] T121 [US1] Implement `app/Domain/Cart/Queries/PriceCart.php` (groups lines by store, live prices and availability, adjustments) and `app/Domain/Cart/Data/CartGroups.php`, plus `app/Http/Resources/CartGroupsResource.php` per [contracts/public.md](contracts/public.md) §Cart preview
- [ ] T122 [US1] Implement `app/Domain/Cart/Actions/{MergeGuestCart,SetCartItemQuantity,RemoveCartItem}.php` (upserts on `data-model.md` `CartItem.variant_id`, caps at `config('commerce.cart_max_quantity')`) and `app/Http/Requests/Cart/{CartLinesRequest,SetCartItemRequest}.php`
- [X] T123 [US1] Implement `app/Http/Controllers/Api/Public/CartPreviewController.php` and `app/Http/Controllers/Api/Customer/CartController.php`; register routes so T112–T114 pass
- [X] T124 [US1] Implement `app/Domain/Checkout/Actions/QuoteCheckout.php`, `app/Http/Requests/Checkout/StartCheckoutRequest.php` (`data-model.md` `Order.shipping_address`; no `coupon_code` until US10) so T115 passes
- [X] T125 [US1] Implement `app/Domain/Orders/Actions/ExpireOrder.php` (release stock and transition to `expired` with the given reason, in one transaction; coupon release is added in US10 by T183) and `app/Domain/Payments/Actions/CloseUnpaidOrder.php` (expire the Stripe session outside any transaction; a session that is already complete → `409 ORDER_ALREADY_PAID`; then `ExpireOrder` with the caller's reason) (FR-030) (L1)
- [X] T126 [US1] Implement `app/Domain/Checkout/Actions/StartCheckout.php` following the "Start checkout" row of `data-model.md` §Flows: hash the cart; reuse the pending order when `cart_hash` and the total match and `reserved_until` leaves ≥ `checkout_reuse_min_minutes_left`; otherwise call `CloseUnpaidOrder` on the old order; in one transaction create order, items, totals, `ReserveStock`, history; after commit create the session from `CheckoutSessionRequest::forOrder()` and save `stripe_checkout_session_id`/`checkout_url`; on Stripe failure run the compensation transaction and throw `PAYMENT_PROVIDER_UNAVAILABLE` (FR-022..FR-024) (L1)
- [X] T127 [US1] Implement `app/Http/Controllers/Api/Customer/CheckoutController.php` (`GET quote` under throttle `checkout-quote`; `POST` → `201` or `200` with `reused`, under throttle `checkout`), so T116 passes
- [X] T128 [US1] Implement `app/Domain/Payments/Handlers/CheckoutSessionCompleted.php` happy path: lock the order, `CommitStock`, `TransitionOrder` to `confirmed`/`paid` with `payment_event_id`, delete only the ordered store's cart rows, save Stripe ids, call `RecordSaleCredit` (T213) in the same transaction; register for `checkout.session.completed` and `checkout.session.async_payment_succeeded`, so T117 passes (L1)
- [X] T213 [US1] Implement `app/Domain/Ledger/Actions/RecordSaleCredit.php` (vendor share `grand_total_cents − platform_fee_cents`, `available_at = paid_at + vendor_funds_hold_days`, idempotent on `vendor_ledger_entries_order_once`), called by T128 inside its transaction (L1)
- [X] T129 [US1] Implement `app/Http/Controllers/Api/Customer/OrderStatusController.php` so T118 passes
- [X] T130 [US1] Implement `app/Console/Commands/ProveCheckoutConcurrency.php` (`checkout:prove-concurrency --clients= --stock= [--same-user]`): seed a sellable store and a variant on a dedicated database, run N parallel `StartCheckout` processes with a fake gateway, assert exactly `stock` successful orders and `reserved ≤ on_hand`, or exactly one pending order with `--same-user` (SC-002, SC-003, research R4) (L0 review)

**Checkpoint**: quickstart scenarios 1 and 2 pass; both concurrency runs pass; the MVP purchase
path works end to end with the Stripe CLI.

---

## Phase 7: User Story 5 - Orders end cleanly and late payments are refunded (Priority: P1)

**Goal**: every unpaid ending expires the order and frees stock and coupon; late or mismatched
payments are refunded automatically with one alert; vendors fulfill; vendor and admin order views.

**Independent Test**: expire a pending order → stock released; deliver a payment for it three
times → one full refund job and one admin alert (quickstart #6, #7).

**Level**: L1.

### Tests for User Story 5 ⚠️ test-first

- [X] T131 [P] [US5] Write `tests/Feature/Payments/UnpaidEndingsTest.php`: `checkout.session.expired` → `expired`/`SESSION_EXPIRED`; `async_payment_failed` → `expired`/`failed`/`ASYNC_PAYMENT_FAILED`; each releases stock exactly once; repeat delivery is `ignored` (AC1, FR-030)
- [X] T132 [P] [US5] Write `tests/Feature/Orders/AbandonOrderTest.php`: abandon expires the Stripe session first, then `expired`/`CUSTOMER_ABANDONED` with release (AC1); session already complete → `409 ORDER_ALREADY_PAID` and nothing changes (AC2)
- [ ] T133 [P] [US5] Write `tests/Feature/Payments/LatePaymentTest.php`: completed event for an `expired` order → status stays `expired`, `paid → refund_pending`, history `ORDER_NOT_PAYABLE`, one `RefundOrder` job and one `auto_refund_order_not_payable` alert, even when delivered 3 times (AC3); a second order using the same coupon is untouched (AC5)
- [X] T134 [P] [US5] Write `tests/Feature/Payments/AmountMismatchTest.php`: completed with amount ≠ `grand_total_cents` → `cancelled`/`AMOUNT_MISMATCH`, stock released, `refund_pending`, refund job, one `auto_refund_amount_mismatch` alert (AC4)
- [X] T135 [P] [US5] Write `tests/Feature/Payments/RefundOrderTest.php`: job calls `createRefund` with a `RefundRequest` for the full amount with key `refund-order-{id}` (FR-034); refund succeeded event → `refunded` + `refunded_at`; neither result writes a ledger entry (PRD OQ-21). Also write `tests/Feature/Ledger/RecordRefundDebitTest.php`: one `refund_debit` equal to the order's `sale_credit` (none for an order never credited, FR-010), also when called twice; its `available_at` is the credit's when cancelled inside the hold (pending drops, available unchanged) and now when cancelled after it (available drops); cancelled after the credit was paid out → debit still written, available balance negative (OQ-15). Refund failed → `refund_failed`, reason stored, one `refund_failed` alert
- [X] T136 [P] [US5] Write `tests/Feature/Orders/VendorFulfillmentTest.php`: `processing → shipped → delivered` forward only on `confirmed` orders, each with actor and time (`shipped_at`, `delivered_at`) (AC6, FR-031); backwards or skipped `409 ILLEGAL_TRANSITION`
- [X] T137 [P] [US5] Write `tests/Feature/Orders/OrderReadsTest.php`: vendor list filters by the three statuses and shows customer name; vendor detail includes `platform_fee_cents`; another store's order `404` (AC7); admin detail shows the full history with linked `payment_event` (AC8); admin `late_paid=1` filter — Done (plan 08) in `{VendorOrderList,VendorOrderDetails,AdminOrderList,AdminOrderDetails}Test.php`; the `late_paid` filter was dropped from the contract.
- [X] T138 [P] [US5] Write `tests/Feature/Orders/ExpireStaleOrdersTest.php`: pending orders past `reserved_until + 5 min` get the Stripe session expired first, then `ExpireOrder`; orders already handled by the webhook are untouched (FR-027)
- [ ] T139 [P] [US5] Write `tests/Unit/Policies/OrderPolicyTest.php` with in-memory models: a customer may view and abandon their own orders; a vendor may view and fulfill their store's orders; a platform admin may view any order; everyone else gets `denyAsNotFound()` (spec §20.1, FR-041) — Not built (plan 08), there is no `OrderPolicy`: each lookup starts from the signed-in person's own orders or store, so another one is `404`, and the admin routes sit behind the admin middleware.

### Implementation for User Story 5

- [X] T140 [US5] Implement `app/Domain/Payments/Handlers/{CheckoutSessionExpired,AsyncPaymentFailed}.php` calling `ExpireOrder`; register them, so T131 passes
- [ ] T141 [US5] Implement `app/Domain/Orders/Policies/OrderPolicy.php` so T139 passes; `OrderStatusController` (T129) and the order controllers in T142, T145 and T147 authorize with it — Not built (plan 08): see T139.
- [X] T142 [US5] Add `POST /api/orders/{number}/abandon` to `app/Http/Controllers/Api/Customer/OrderController.php`, calling `CloseUnpaidOrder` (T125), so T132 passes
- [X] T143 [US5] Implement `app/Domain/Payments/Jobs/RefundOrder.php` (queued, `afterCommit`, sends `RefundRequest::forOrder()`, stores `stripe_refund_id`) and `app/Domain/Payments/Handlers/RefundUpdated.php` (succeeded/failed, event names confirmed against the installed stripe-php; no ledger write) so T135 passes (FR-032)
- [X] T144 [US5] Extend `app/Domain/Payments/Handlers/CheckoutSessionCompleted.php` with the `ORDER_NOT_PAYABLE` and `AMOUNT_MISMATCH` paths from `data-model.md` §Flows, dispatching `RefundOrder` and `RaiseAdminAlert` after commit, so T133–T134 pass
- [X] T214 [US5] Implement `app/Domain/Ledger/Actions/RecordRefundDebit.php` (negates the order's `sale_credit`, `available_at` = later of now and the credit's; no-op without a credit; idempotent; never blocked by the store's balance, so it may make `available` negative, OQ-15), so the ledger part of T135 passes. `CancelPaidOrder` (T170) calls it inside its transaction; `RefundUpdated` never does (PRD OQ-21) (L1)
- [X] T145 [US5] Implement `app/Domain/Orders/Actions/AdvanceFulfillment.php`, `app/Http/Requests/Vendor/AdvanceFulfillmentRequest.php` and `POST /api/vendor/orders/{number}/fulfillment` (allowed for suspended stores) so T136 passes
- [X] T146 [US5] Implement `app/Http/Resources/{OrderDetailResource,OrderHistoryResource,VendorOrderSummaryResource,AdminOrderSummaryResource,AdminOrderDetailResource}.php` per [contracts/customer.md](contracts/customer.md) and [contracts/admin.md](contracts/admin.md) — Done (plan 08); some have other names (`OrderStatusChangeResource`, `AdminOrderResource`).
- [X] T147 [US5] Implement `app/Http/Controllers/Api/Vendor/OrderController.php` (index, show) and `app/Http/Controllers/Api/Admin/OrderController.php` (index with filters incl. `late_paid`, show with payment events) so T137 passes — Done (plan 08), without `late_paid`.
- [X] T148 [US5] Implement `app/Console/Commands/ExpireStaleOrders.php` (`orders:expire-stale`) and schedule it every 5 minutes in `routes/console.php` so T138 passes

**Checkpoint**: quickstart scenarios 6 and 7 pass; `tests/Database/LatePaymentRefundTest.php` green.

---

## Phase 8: User Story 6 - Platform admin keeps control (Priority: P1)

**Goal**: review queue oldest first, suspension that protects paid customers, reactivation, and a
deduplicated alerts inbox with resolve.

**Independent Test**: approve one store, reject another, suspend a store with a pending and a paid
order, resolve an alert (quickstart #8, #9). AC2 and AC3 are covered by T072.

**Level**: L1 (suspension) / L2 (inbox).

### Tests for User Story 6 ⚠️

- [X] T149 [P] [US6] Write `tests/Feature/Stores/AdminStoreQueueTest.php`: default `status=pending` ordered by `submitted_at` ascending (AC1); store detail with owner, history and counts; admin users list with search — Done: the store list and details in `AdminStoreListTest.php` and `AdminStoreDetailsTest.php` (plan 06; without `status` the list now shows every store, contracts/admin.md), the users list in `tests/Feature/Identity/AdminUserListTest.php` (plan 14).
- [X] T150 [P] [US6] Write `tests/Feature/Stores/SuspendStoreTest.php`: suspend without a reason `422`, and no email is sent (PRD OQ-25, OQ-33); storefront `404 STORE_UNAVAILABLE`; products leave search, featured and directory; each pending order gets its Stripe session expired and becomes `expired`/`STORE_SUSPENDED`; carts kept but checkout `404 STORE_UNAVAILABLE`; the paid order can still be fulfilled by the vendor (cancelling by customer and admin: T169); reactivate restores sellability; both revalidate (AC4, FR-008) — Done: `SuspendStoreTest.php`, `ExpireSuspendedStoreOrderTest.php`, `ChangeStoreStatusTest.php` (both revalidations) and, for the paid order, `SuspendedVendorTest.php`.
- [X] T151 [P] [US6] Write `tests/Feature/Stores/SuspendedVendorTest.php`: every vendor mutation except fulfillment (cancel included, once US9 lands) returns `403 STORE_NOT_WRITABLE`; reads still work (AC5) — Done: `SuspendedVendorTest.php`.
- [X] T152 [P] [US6] Write `tests/Feature/Alerts/AdminAlertsInboxTest.php`: open alerts that need action first, then newest (contracts/admin.md §Alert list), filter by state, type and store; count endpoint; resolve with note keeps it in history as resolved and lowers the open count; resolving twice `409` (AC6, AC7) — Done: resolving in `ResolveAdminAlertTest.php` and `ResolveAlertEndpointTest.php` (plan 08), the list and the count in `AdminAlertListTest.php` and `AdminAlertCountTest.php` (plan 14).
- [ ] T153 [P] [US6] Write `tests/Unit/Policies/AdminAlertPolicyTest.php`: only platform admins may view and resolve alerts (spec §20.1) — Not built (plan 14): the `admin` middleware covers it, as with orders (T139).

### Implementation for User Story 6

- [X] T154 [US6] Implement `app/Http/Controllers/Api/Admin/StoreController.php` (index with `status`/`q`, show with counts) and `app/Http/Controllers/Api/Admin/UserController.php` (`GET /api/admin/users`) with `app/Http/Resources/AdminUserResource.php`, so T149 passes — Done: `StoreController` (index, show) in plan 06, `UserController` and `AdminUserResource` in plan 14.
- [X] T155 [US6] Implement `app/Domain/Stores/Jobs/ExpireSuspendedStoreOrder.php` (per pending order: Stripe expire, then `ExpireOrder(STORE_SUSPENDED)`) and dispatch one per pending order after commit from `ChangeStoreStatus` on `active → suspended` (L1)
- [X] T156 [US6] Add `POST /api/admin/stores/{id}/suspend` (`app/Http/Requests/Admin/SuspendStoreRequest.php`, reason required ≤ 1000) and `/reactivate` to `app/Http/Controllers/Api/Admin/StoreReviewController.php` so T150–T151 pass
- [X] T215 [P] [US6] Write `tests/Feature/Ledger/VendorPayoutTest.php`: admin payout ≤ available → `201` with one `payout_debit`; > available `422 INSUFFICIENT_BALANCE` and nothing written; amount ≤ 0 `422`; after the `refund_debit` of an already paid-out credit, `available` is negative and any payout → `422 INSUFFICIENT_BALANCE` until later credits make it positive, then a payout up to the new available passes; pending + available still equals credits − refunds − payouts (SC-013, OQ-15); a suspended store can be paid out; the vendor reads `note` in `GET /api/vendor/payouts` (PRD OQ-34); non-admin `403`; demo admin `403 DEMO_READ_ONLY`; admin store balances and payout list (FR-010, SC-013) — Done (plan 09): `VendorPayoutTest.php`, `AdminStoreBalancesTest.php` and `AdminPayoutListTest.php`; there is no endpoint for one store's balance, which Store details sends.
- [X] T216 [US6] Implement `app/Domain/Ledger/Actions/RecordVendorPayout.php` (locks the store row, rechecks available balance, writes payout and debit in one transaction), `app/Http/Requests/Admin/RecordPayoutRequest.php`, `app/Http/Resources/AdminPayoutResource.php` and `app/Http/Controllers/Api/Admin/PayoutController.php` per [contracts/admin.md](contracts/admin.md) §Vendor payouts so T215 passes (L1) — Done (plan 09).
- [ ] T157 [US6] Implement `app/Domain/Alerts/Policies/AdminAlertPolicy.php` so T153 passes; `AlertController` (T158) authorizes with it — Not built (plan 14): the `admin` middleware covers it, as with orders (T139).
- [X] T158 [US6] Implement `app/Domain/Alerts/Actions/ResolveAdminAlert.php`, `app/Http/Requests/Admin/ResolveAlertRequest.php` (note ≤ 1000), `app/Http/Resources/AdminAlertResource.php` and `app/Http/Controllers/Api/Admin/AlertController.php` (index, count, resolve) so T152 passes — Done: resolve in plan 08, index and count in plan 14 (the list's rows use `AdminAlertRowResource`).

**Checkpoint**: quickstart scenarios 8 and 9 pass.

---

## Phase 9: User Story 7 - Reviewer tries every role safely (Priority: P1)

**Goal**: one demo account per role, read-only demo admin, restricted demo vendor and shopper,
nightly reset.

**Independent Test**: log in as each demo role, buy as the demo shopper, try a mutation as the demo
admin, run `demo:reset` (quickstart #10).

**Level**: L2.

### Tests for User Story 7 ⚠️

- [X] T159 [P] [US7] Write `tests/Feature/Demo/DemoSeederTest.php`: exactly one user per `data-model.md` `User.demo_role` (AC1); the demo store is sellable and has stocked products; with `Http::fake()` serving a fixture JPEG, every seeded product has ≥ 1 image whose key matches `data-model.md` `ProductImage.object_key`, and a second seed run makes no HTTP request (images already stored); `Me` exposes `is_demo` and `demo_role`. Done differently (plan 15, part B): the photos are files in `database/seeders/data/demo/photos/`, so nothing is downloaded, and every run writes them under new names instead of reusing them. There is no `DemoSeederTest.php`; the sample state is tested in `tests/Feature/Demo/RestoreDemoStateTest.php` and `RestoreDemoAgainTest.php`, and the logins with `is_demo` and `demo_role` in `tests/Feature/Identity/DemoAccountsSeederTest.php`.
- [X] T160 [P] [US7] Write `tests/Feature/Demo/DemoRestrictionsTest.php`: demo admin non-GET admin requests `403 DEMO_READ_ONLY` (AC2); demo vendor/shopper email or password change `403 DEMO_RESTRICTED`; other actions (checkout, product edit) work (AC3); non-demo users can update their profile; email or password without `current_password` `422`; a new email clears `email_verified_at`; a new password deletes the other tokens and keeps the current one (FR-047). Done (plans 06 and 15): `tests/Feature/Demo/DemoRestrictionsTest.php` and `DemoRestrictionsLoginTest.php` cover what each demo login is refused, that the demo shopper and seller can still check out, their request limits and the switch; the profile rules are in `tests/Feature/Identity/UpdateProfileTest.php`.
- [X] T161 [P] [US7] Write `tests/Feature/Demo/DemoResetTest.php`: after demo data is changed, `demo:reset` pauses queue processing, drops queued jobs for demo orders and stores, restores seed data in one transaction without downloading images again (reuses stored objects), resumes and dispatches revalidation for the demo store and platform home (AC4). Done differently (plan 15, part B): by owner decision D8 the reset doesn't pause the queue or drop jobs, and it writes the photos anew. What it does is tested in `tests/Feature/Demo/DemoReset{,Retries,SampleStores,Schedule}Test.php` and `tests/Feature/Payments/{DemoResetLateEvents,DeletedOrderJobs}Test.php`.

### Implementation for User Story 7

- [X] T162 [US7] Implement `app/Http/Middleware/{BlockDemoMutations,RestrictDemoAccount}.php` and add them to the admin and customer stacks in `routes/api.php`. Done (plan 15, part B), with one middleware, `RestrictDemoAccount` (`demo.restrict`), on the whole signed-in group; `BlockDemoMutations` is removed.
- [X] T163 [US7] Implement `app/Domain/Identity/Actions/UpdateProfile.php`, `app/Http/Requests/UpdateProfileRequest.php` and `PATCH /api/me` in `MeController` — Done, with the demo accounts' refusal of a new email or password. Plan 15 part A added `locale`.
- [X] T164 [US7] Implement `database/seeders/{CategorySeeder,DemoSeeder,DatabaseSeeder}.php`: platform categories (roots with second-level children; seed products use second-level categories only), the three demo users (`is_demo`, `data-model.md` `User.demo_role`), seeded people for orders and subscribers (`is_demo` without `demo_role`, `@example.com` addresses, FR-049), an active demo store with products and stock; product images come from a curated list of free Unsplash photo URLs in `database/seeders/data/unsplash-images.php` (direct `images.unsplash.com` links, no API key, Unsplash License; one entry per seed product with `alt_text`), downloaded with `Http` and passed through `ImageProcessor` so stored keys stay `products/{store_id}/{uuid}`; the UUID is a deterministic UUIDv5 of store id, product slug and source URL (one URL can serve several products; FR-013's random names apply to vendor uploads) and the download is skipped when the object already exists (L4 for data, L2 for wiring). Done differently (plan 15, part B): there is no `DemoSeeder.php` and nothing is downloaded. `app/Domain/Demo/Actions/RestoreDemo.php` writes the demo from `database/seeders/data/demo/`, photos included, for `DemoAccountsSeeder` (local and testing) and for `demo:reset`; `DatabaseSeeder` runs `CategorySeeder` and `CatalogueSeeder` only.
- [X] T165 [US7] Implement `app/Domain/Demo/Actions/ResetDemoData.php` and the thin command `app/Console/Commands/ResetDemoData.php` (`demo:reset`) per research R17 (verify `queue:pause`/`queue:continue` in Laravel 13 with `search-docs`; else a cache flag checked by job middleware) and schedule it daily at 03:00 UTC with `withoutOverlapping()` in `routes/console.php`. Done (plan 15, part B), as research R17 now reads: the action is `app/Domain/Demo/Actions/ResetDemo.php` (the command is `ResetDemoData.php`), scheduled 03:07 UTC with retries at 04:07 and 05:07; the queue isn't paused (D8), and the action takes its own lock in place of `withoutOverlapping()`.

- [X] T223 [P] [US7] Write `tests/Feature/Demo/PersonalDataMaskTest.php`: for the demo admin and demo vendor, real names, emails and addresses are hidden in users, stores, orders, alerts, payouts, subscribers and the CSV export, and `q` never finds them; `is_demo` people stay visible; the address of an order placed with a demo login is hidden; a real admin and a real vendor see everything (FR-049, PRD OQ-23) — Partly done (plan 06): names and emails in `tests/Unit/Demo/PersonalDataMaskTest.php`, and the admin store list, search and details in their feature tests. Orders and their addresses (plan 08). Payouts and store balances (plan 09). Subscribers and the CSV export, in `tests/Feature/Newsletter/` (plan 13). Done with users and the alerts list (plan 14), in `AdminUserListTest.php` and `AdminAlertListTest.php`.
- [X] T224 [US7] Implement `app/Domain/Demo/Support/PersonalDataMask.php` (research R22) and use it in the resources and search queries named in T223; resources built later (newsletter, T202) use it from the start, so T223 passes (L1) — Partly done (plan 06): names, emails and order addresses are hidden (other people's since plan 08), and the admin store resources, the order views and their searches and, since plan 09, the payouts and store balances use it, and since plan 13 the subscriber list, its search and its CSV export. Done with the users and the alerts list (plan 14).

**Checkpoint**: quickstart scenario 10 passes.

---

## Phase 10: MVP Proof (P1 gate, plan step 1.13)

**Purpose**: prove the P1 isolation and concurrency claims before Phase 2 work. **Level**: L0.

- [X] T166 [P] Write `tests/Feature/Isolation/VendorIsolationTest.php`: vendor B gets `404 NOT_FOUND` for vendor A's products, variants, images, stock adjustments, inventory movements and orders (show, fulfillment), using a dataset so each new vendor resource adds one row (NFR-TEN-1..4, SC-007, quickstart #11) — Partly done (plan 08): another store's orders, in the Orders tests. Done (plan 16, on `feat/final-check`, 2027-01-01): this file and its dataset, which is compared with Laravel's route list.
- [X] T167 [P] Write `tests/Feature/Isolation/CustomerIsolationTest.php`: customer B gets `404` for customer A's order status, detail and abandon; cart routes only touch the caller's rows — Partly done (plan 08): another shopper's order, in the Orders tests. Done (plan 16, on `feat/final-check`, 2027-01-01): this file.
- [ ] T168 Run the full suite (`tests/`), both `checkout:prove-concurrency` modes and quickstart scenarios 1–11 against the Docker stack; record the results in the session summary for the case study (spec §20.3; SC-002, SC-003, SC-010)

**Checkpoint**: MVP (all P1 stories) is done and demoable.

---

## Phase 11: User Story 9 - Cancel a paid order with a full refund (Priority: P2)

**Goal**: shopper, vendor or admin cancels a paid, unfulfilled order with full refund and
exactly-once restock. Reuses `RefundOrder` from US5.

**Independent Test**: cancel a paid order as each role; refund and restock happen once; a
processing order cannot be cancelled.

**Level**: L1.

- [X] T169 [P] [US9] Write `tests/Feature/Orders/CancelPaidOrderTest.php`: each role cancels a `confirmed`/`paid`/`unfulfilled` order → `cancelled`, `refund_pending`, one `restock` movement, one `refund_debit` in the same transaction that stays when the refund later fails (FR-010, PRD OQ-21), history reason `CUSTOMER_CANCELLED`/`VENDOR_CANCELLED`/`ADMIN_CANCELLED`, coupon not restored (AC1); `processing` or later → `409 ORDER_NOT_CANCELLABLE` (AC2); on a suspended store the vendor gets `403 STORE_NOT_WRITABLE` while customer and admin can cancel (AC4); other store/user `404`; extend `tests/Unit/Policies/OrderPolicyTest.php` with the `cancel` ability per role (FR-033) — Done (plan 08), without a policy (see T139).
- [X] T170 [US9] Implement `app/Domain/Orders/Actions/CancelPaidOrder.php`: one transaction with `TransitionOrder` (status and payment axes), `RestockOrder` and `RecordRefundDebit` (T214); after commit `RefundOrder`; add the `cancel` ability (customer, vendor of the store, admin) to `app/Domain/Orders/Policies/OrderPolicy.php` (FR-033) — Done (plan 08), without a policy (see T139).
- [X] T171 [US9] Add `POST cancel` to `app/Http/Controllers/Api/Customer/OrderController.php`, `app/Http/Controllers/Api/Vendor/OrderController.php` (behind `EnsureStoreWritable`) and `app/Http/Controllers/Api/Admin/OrderController.php` so T169 passes

**Checkpoint**: refund outcome (AC3) is already covered by T135. The ledger invariant (SC-013) holds
while a refund is pending, succeeded and failed.

---

## Phase 12: User Story 8 - Build and publish a branded landing page (Priority: P2)

**Goal**: draft editing with eight validated section types, publish, and a theme (color + font).

**Independent Test**: edit a draft, public page unchanged; publish; only this store revalidates.

**Level**: L2.

- [X] T172 [P] [US8] Write `tests/Feature/StorePages/PageDraftTest.php`: saving changes only the draft (AC1); each section type rejects a missing required field and over-length text with errors keyed `sections.N.props.field`, and unknown types and > 20 sections are refused (AC3); `product_grid` accepted and `text` rejected; `cta_label` without `cta_href` (and the reverse) rejected; new picks of another store rejected, old picks that were deleted kept; `409 PAGE_CHANGED` for an older `draft_version_seen`; markup stored as plain text and returned unchanged for escaping (AC4)
- [X] T173 [P] [US8] Write `tests/Feature/StorePages/PublishPageTest.php`: publish copies draft to published, sets `published_at`, dispatches revalidation for this store only (AC2); an empty draft and an older version are refused, and a draft that is already public changes nothing
- [X] T174 [P] [US8] In `tests/Feature/Stores/VendorStoreTest.php` (US-PAGE-02): `primary_color` not `#RRGGBB` or font not in `config('commerce.fonts')` (the list comes from `COMMERCE_FONTS`) `422`; valid theme saved and revalidated (AC5, FR-019)
- [X] T175 [US8] Implement `app/Domain/StorePages/Support/SectionSchemas.php`: the stored form and the validation rules per type exactly as `data-model.md` §StorePage section table (`StorePage.draft_sections`); the tenant check for ids is `app/Domain/StorePages/Queries/FindRefusedPicks.php`
- [X] T176 [US8] Implement `app/Http/Requests/Vendor/{SavePageDraftRequest,PublishPageRequest}.php`, `app/Domain/StorePages/Actions/{SavePageDraft,PublishPage}.php`, `app/Http/Resources/VendorPageResource.php` and `app/Http/Controllers/Api/Vendor/PageController.php` so T172–T173 pass
- [X] T177 [US8] Add `theme` to `app/Http/Requests/Vendor/UpdateStoreRequest.php` (`data-model.md` `Store.theme`) and revalidate on change, so T174 passes

---

## Phase 13: User Story 10 - Store coupons (Priority: P2)

**Goal**: per-store coupons, once per shopper, consumed atomically in checkout, released only on
expiry. Adds the coupon input, the discount step and the consume/release calls to the US1/US5
checkout and expiry actions.

**Independent Test**: coupon with limit 1 raced by two shoppers → one success; expired order frees
it again.

**Level**: L1 (checkout wiring) / L2 (CRUD).

- [x] T178 [P] [US10] Write `tests/Feature/Coupons/VendorCouponTest.php`: code stored upper-case and unique per store (AC1, `data-model.md` `Coupon.code`); invalid type/value/window `422` (`Coupon.type`, `Coupon.amount_cents`, `Coupon.percent_bps`, `Coupon.starts_at`, `Coupon.expires_at`); update cannot change code or type; delete of a coupon no order points to `204`; one that any order points to, an expired one too, is turned off instead
- [x] T179 [P] [US10] Write `tests/Feature/Coupons/CouponCheckoutTest.php`: Store A coupon never applies at Store B (AC2); for a refused code the quote answers `200` with the reason and paying answers `422`: `COUPON_ALREADY_USED` when a paid or cancelled order holds it, while the shopper's own pending order in that store doesn't count as a use (AC3); `COUPON_INVALID` when inactive, outside the window, below `Coupon.min_subtotal_cents` or at `Coupon.usage_limit`; every expired path releases it and it can be used again (session expired, async payment failed, abandon, store suspended, safety-net expiry, Stripe failure at checkout); an `AMOUNT_MISMATCH` cancellation does not release it; cancellation after payment does not restore it; quote shows `below_free_shipping_notice` when the discount drops below the threshold (FR-035, FR-045)
- [x] T180 [P] [US10] Write `tests/Unit/Checkout/DiscountTotalsTest.php`: the spec §8.3 worked example (10% of 28000 → discount 2800, taxable 25200, shipping 1500, tax 3528, total 30228, fee 1260); percentage discounts round half up once (1999 at 1250 bps → 250); a fixed discount is capped at the subtotal; a 10000 bps discount equals the subtotal and leaves a total of 1500 (shipping only); a discount that drops the taxable amount below 30000 adds shipping and sets `below_free_shipping` (spec §20.1, FR-035)
- [x] T181 [P] [US10] Write `tests/Unit/Policies/CouponPolicyTest.php` with in-memory models: the vendor of the coupon's store may view, update and delete it; any other vendor gets `denyAsNotFound()` (spec §20.1, FR-041)
- [x] T182 [US10] Implement `app/Domain/Coupons/Actions/{CheckCouponEligibility,ConsumeCoupon,ReleaseCoupon}.php` (`ConsumeCoupon` uses the conditional `UPDATE` on `data-model.md` `Coupon.used_count`)
- [x] T183 [US10] Add `coupon_code` to `StartCheckoutRequest` and the quote query, and wire coupons into `QuoteCheckout`, `StartCheckout` (consume inside the order transaction; snapshot `data-model.md` `Order.coupon_code`), `ComputeOrderTotals` (the §8.2 discount step, fixed and percentage) and `ExpireOrder` (release) so T179 and T180 pass (L1)
- [x] T184 [US10] Implement `app/Domain/Coupons/Policies/CouponPolicy.php` so T181 passes; `CouponController` (T185) authorizes with it
- [x] T185 [US10] Implement `app/Http/Requests/Vendor/{StoreCouponRequest,UpdateCouponRequest}.php`, `app/Domain/Coupons/Actions/{SaveCoupon,DeleteOrDeactivateCoupon}.php`, `app/Http/Resources/CouponResource.php` and `app/Http/Controllers/Api/Vendor/CouponController.php` so T178 passes
- [x] T186 [US10] Add `--coupon-limit=1` mode to `app/Console/Commands/ProveCheckoutConcurrency.php` asserting uses never exceed the limit (AC4)

---

## Phase 14: User Story 11 - Featured products on the home page (Priority: P2)

**Goal**: vendor nominations and admin moderation feed the home featured section.

**Independent Test**: nominate → approve → appears on `GET /api/home`; rejected never appears.

**Level**: L2.

- [X] T187 [P] [US11] Write `tests/Feature/Catalog/FeaturedModerationTest.php` (with `FeaturedNominationTest.php` for the vendor's request and `AdminFeaturedProductTest.php` for the admin's lists, search and access): vendor `none|rejected → nominated`; admin `approve`/`reject` only from `nominated`, `feature` from `none|nominated|rejected`, `unfeature` from `approved`; nominating, `approve` and `feature` need a product on sale; others `409 ILLEGAL_TRANSITION` (`data-model.md` `Product.featured_status`, `Product.featured_at`); nomination queue holds only products on sale, ordered by `featured_nominated_at` then `id`; only approved appear on home (AC1); `approve`, `feature` and `unfeature` dispatch `forPlatformHome()`, nominating and `reject` don't (AC2)
- [X] T188 [US11] Implement `app/Domain/Catalog/Actions/{NominateProduct,ModerateFeaturedProduct}.php`
- [X] T189 [US11] Add `POST /api/vendor/products/{id}/featured-nomination` to `ProductController` and implement `app/Http/Controllers/Api/Admin/FeaturedController.php` (index, decision) with `app/Http/Requests/Admin/FeaturedDecisionRequest.php`, plus the admin product search `GET /api/admin/products` in `app/Http/Controllers/Api/Admin/ProductController.php` with `app/Http/Requests/Admin/ProductIndexRequest.php`, so T187 passes

---

## Phase 15: User Story 12 - Order history, stats and emails (Priority: P2)

**Goal**: customer order history, vendor and platform stats, transactional emails.

**Independent Test**: two orders in two stores appear in history and stats; a confirmation email is
queued.

**Level**: L3.

- [X] T190 [P] [US12] Write `tests/Feature/Orders/CustomerOrderHistoryTest.php`: orders across stores newest first with store name, `CH-` number, totals and three statuses (AC1); detail with items and history; another user's number `404`
- [X] T191 [P] [US12] Write `tests/Feature/Reporting/VendorStatsTest.php`: revenue from confirmed orders paid in the last 30 days, so cancelled ones never count; at most 3 best sellers; at most 3 products on sale that are running out, each by its option with the fewest units (0 to 5); only own store; no date range, and the orders by status come from the order list (contracts/vendor.md §Stats) — Done (plan 14): `VendorStatsTest.php`.
- [X] T192 [P] [US12] Write `tests/Feature/Reporting/PlatformStatsTest.php`: sales volume (with shipping and tax) and commission without cancelled orders whatever their refund status (AC2, PRD OQ-32), every order in `orders_total`, payouts, store balances and open stores; all time, no range; at most 5 top stores (contracts/admin.md §Platform stats) — Done (plan 14): `PlatformStatsTest.php`.
- [X] T193 [P] [US12] Write `tests/Feature/Notifications/TransactionalEmailsTest.php` with `Mail::fake()`: order confirmed, refunded, refund delayed (failed), store approved and rejected (with reason) are queued after commit to the right recipient; cancelling alone, suspending and reactivating queue nothing; in production nothing goes to `is_demo` users (PRD OQ-33); nothing sent when the transaction rolls back (FR-040) — Done (plan 15, part A), with `EmailContentTest.php` for what the emails say. They read the sent emails from the test mailer instead of using `Mail::fake()`.
- [X] T194 [US12] Add `GET /api/orders` and `GET /api/orders/{number}` to `app/Http/Controllers/Api/Customer/OrderController.php` with `app/Http/Resources/OrderSummaryResource.php` so T190 passes
- [X] T195 [P] [US12] Implement `app/Domain/Reporting/Queries/{VendorStats,PlatformStats}.php`, `app/Http/Controllers/Api/Vendor/StatsController.php` and `app/Http/Controllers/Api/Admin/StatsController.php` so T191–T192 pass — Done (plan 14).
- [X] T196 [US12] Implement mailables `app/Mail/{OrderConfirmed,OrderRefunded,OrderRefundDelayed,StoreApproved,StoreRejected}.php` with Markdown views in `resources/views/mail/`, queued `afterCommit()` from `CheckoutSessionCompleted`, `RefundUpdated` and `ChangeStoreStatus`, so T193 passes (research R18) — Done (plan 15, part A), with Blade table views in place of Markdown ones, because mail apps need tables; the texts are in `lang/{en,ar}/order_mail.php` and `store_mail.php`.

---

### Account emails (US-AUTH-01, US-AUTH-04; P2, decided 2026-12-12)

- [ ] T225 [P] Write `tests/Feature/Identity/PasswordResetTest.php`: `202` with the same body for known, unknown and demo addresses, a link only for the first; token works once and for 30 minutes; reset deletes all tokens of the user; throttle `auth` (FR-046)
- [ ] T226 Implement `POST /api/auth/forgot-password` and `/reset-password` with Laravel's password broker (`expire` 30 in `config/auth.php`), a link to the frontend page and the mailable, so T225 passes (research R23) (L1)
- [ ] T227 [P] Write `tests/Feature/Identity/EmailCodeTest.php`: a code is sent after registration and after an email change; right code sets `email_verified_at`; wrong, older, expired (15 minutes) or after 5 wrong tries `422`; buying and opening a store work without confirming (FR-004)
- [ ] T228 Implement `app/Domain/Identity/Actions/{SendEmailCode,ConfirmEmail}.php`, `POST /api/auth/email/code` and `/confirm`, the mailable and `email_verified_at` in `MeResource`, so T227 passes (research R23) (L1)

---

## Phase 16: User Story 13 - Store newsletter signup (Priority: P2, scope open)

**Goal**: subscribe with consent, signed unsubscribe, vendor list and CSV export. Confirm PRD
OQ-1..3 defaults with the owner before starting (research open items).

**Independent Test**: subscribe twice, unsubscribe via the link, export as the vendor; another
vendor cannot see the list.

**Level**: L3.

- [X] T197 [P] [US13] Write `tests/Feature/Newsletter/SubscribeTest.php`: new, duplicate and returning emails all `202 accepted` (AC1); honeypot hit `202` with nothing stored; email lower-cased (`data-model.md` `NewsletterSubscriber.email`); resubscribe clears `NewsletterSubscriber.unsubscribed_at`; `user_id` set when logged in; missing consent `422`; unsellable store `404 STORE_UNAVAILABLE`; throttle `newsletter`
- [X] T198 [P] [US13] Write `tests/Feature/Newsletter/UnsubscribeTest.php`: valid signature `GET` shows store and email, `POST` unsubscribes (also for unknown/already unsubscribed); both work for a suspended store, and for a deleted one with `store: null` (AC4); throttle `unsubscribe` on `POST` and `unsubscribe-page` on `GET`; tampered signature `403` (AC2)
- [X] T199 [P] [US13] Write `tests/Feature/Newsletter/VendorSubscribersTest.php`: list and CSV contain only the vendor's active subscribers with `email,subscribed_at,unsubscribe_url` (AC3) — The file's tests are in `SubscriberExportTest.php`.
- [X] T200 [US13] Implement `app/Domain/Newsletter/Support/UnsubscribeSignature.php` (HMAC over store id and email with the app key, `hash_equals` check) and `app/Domain/Newsletter/Actions/{SubscribeToNewsletter,UnsubscribeFromNewsletter}.php`
- [X] T201 [US13] Implement `app/Http/Requests/Newsletter/SubscribeRequest.php`, `app/Http/Controllers/Api/Public/NewsletterController.php` (subscribe, unsubscribe show/confirm) so T197–T198 pass
- [X] T202 [US13] Implement `app/Http/Controllers/Api/Vendor/NewsletterSubscriberController.php` (paginated list, CSV export built whole before it is sent) and `app/Http/Resources/NewsletterSubscriberResource.php` so T199 passes

---

## Phase 17: Polish & Cross-Cutting Concerns

**Purpose**: complete isolation proof, OpenAPI hand-off, housekeeping and final validation.

- [X] T203 [P] Extend `tests/Feature/Isolation/VendorIsolationTest.php` with coupons, page drafts (ids in sections), newsletter subscribers and export, featured nomination of another store's product, and a vendor calling admin alerts (SC-007). The alert routes' `403` to a seller is covered by `AdminAlertListTest.php`, `AdminAlertCountTest.php` and `ResolveAlertEndpointTest.php`. The featured part is covered by `tests/Feature/Catalog/FeaturedNominationTest.php`, and the subscriber list and export by `tests/Feature/Newsletter/VendorSubscribersTest.php` and `SubscriberExportTest.php`. Done (plan 16, on `feat/final-check`, 2027-01-01): coupon rows in `VendorIsolationTest.php` and the seller's `403` on every admin route in `AreaAccessTest.php`; ids in page drafts are covered by `tests/Feature/StorePages/PageDraftTest.php`.
- [X] T204 [P] Write `tests/Feature/OpenApiDocumentTest.php`: `/docs/api.json` is served outside production, lists every route group, and is `404` in production (NFR-OPS-6, research R14). Done (plan 16, on `feat/final-check`, 2027-01-01): this file; that the document covers every route is tested in `tests/Feature/Http/ApiDocsTest.php`.
- [ ] T205 [P] Implement `app/Console/Commands/PruneOrphanUploads.php` (`uploads:prune-orphans`, optional): delete `r2` objects older than 1 day with no `ProductImage`/`Store` row; schedule daily (NFR-DATA-6)
- [ ] T206 [P] Update `../docs/CommerceHub-Project-Spec-v3.md` §14.2 to the approved `backend/` + `frontend/` layout (L0; research open item)
- [ ] T207 Decide with the owner whether to raise the PHP constraint in `composer.json` from `^8.3` to match the 8.5 runtime (L0; research open item)
- [ ] T208 [P] Write `tests/Feature/Performance/QueryBudgetTest.php`: fixed query-count budgets (via `DB::listen`) with seeded data for `GET /api/home`, search, product page, cart preview, availability and checkout creation, so N+1 regressions fail CI (proxy for plan Performance Goals; p95 timing is measured on the deployed stack, deferred with deployment)
- [ ] T209 Run the full suite (`tests/`), all three `checkout:prove-concurrency` modes and quickstart scenarios 1–12 on the Docker stack; confirm Pint, `clean-code-guard` and `test-guard` are clean for the whole `app/` and `tests/` trees (SC-010)

---

## Dependencies & Execution Order

### Phase Dependencies

- **Setup (Phase 1)**: none.
- **Foundational (Phase 2)**: needs Setup; blocks every story. T210 (schema v6, Connect removal)
  blocks T060 and every ledger task (T211–T216).
- **P1 stories (Phases 3–9)**: need Foundational. Recommended order US2 → US3 → US4 → US1 → US5 →
  US6 → US7, because:
  - US3 tests need stores (factories suffice, but the routes use `EnsureVendor` from a real store);
  - US4 reads the catalog built in US3 and extends `CreateStore` (US2);
  - US1 prices carts from catalog data and reuses `ExpireOrder` later in US5;
  - US5 extends the US1 completed handler and needs `StartCheckout`;
  - US6 suspension uses `ExpireOrder` (US1) and the order reads (US5);
  - US7 seeds data for every earlier story.
- **MVP Proof (Phase 10)**: needs all P1 stories.
- **Decisions of 2026-12-12** (T217–T228, PRD OQ-21 to OQ-35): T217–T220 change code that is already
  built, so do them before the story that uses it next. T221–T222 and T225–T228 are P2 and need no
  other P2 story. T223 needs T147, T154 and T164.
- **P2 stories (Phases 11–16)**: need Phase 10. They are independent of each other except:
  US10 edits `StartCheckout`/`ExpireOrder` (do not run in parallel with US9 if both touch
  `CancelPaidOrder` tests); US12 emails hook into the US5 handlers.
- **Polish (Phase 17)**: needs the stories it covers.

### Within Each Story

- Tests first; they must fail before implementation (constitution III).
- Requests and resources → actions → controllers and routes → wiring into other modules.
- Each story ends with its checkpoint and the definition-of-done gates.

### Parallel Opportunities

- Setup: T007–T010 in parallel after T001–T006.
- Foundational: T011–T014 together; T025, T026, T028, T029 together; T031–T035 together;
  T037–T040 together; T043/T044; and the test tasks T055, T057, T059, T061, T063, T065, T067, T069
  together once models exist.
- Inside each story every `[P]` test task can be written at the same time.
- P2 stories US8, US11 and US13 touch disjoint files and can run in parallel (different
  delegated agents, per `CLAUDE.md` "Parallel work").

---

## Parallel Example: User Story 1

```text
# All US1 tests together (one agent each, different files):
Task: "T110 Write tests/Unit/Cart/CartHashTest.php"
Task: "T111 Write tests/Unit/Checkout/ComputeOrderTotalsTest.php"
Task: "T112 Write tests/Feature/Cart/CartPreviewTest.php"
Task: "T116 Write tests/Feature/Checkout/StartCheckoutTest.php"
Task: "T117 Write tests/Feature/Payments/CheckoutSessionCompletedTest.php"

# Pure logic together:
Task: "T119 Implement app/Domain/Cart/Support/CartHash.php"
Task: "T120 Implement app/Domain/Checkout/Actions/ComputeOrderTotals.php"
```

## Parallel Example: Phase 2

```text
Task: "T011 tests/Database/SchemaParityTest.php"
Task: "T012 tests/Database/StatusTransitionGuardsTest.php"
Task: "T013 tests/Database/LatePaymentRefundTest.php"
Task: "T014 tests/Database/TenantForeignKeysTest.php"
```

---

## Implementation Strategy

### MVP first (all P1 stories, PRD P0)

1. Phase 1 Setup → Phase 2 Foundational (the largest risk: schema parity and the shared
   primitives).
2. US2 → US3 → US4: a vendor can open a store and list products that shoppers can find.
3. US1: the first sale. **First demo checkpoint**: buy with a test card end to end.
4. US5 → US6 → US7: every unpaid ending, refunds, admin control and the reviewer demo.
5. Phase 10 MVP Proof: isolation suite, concurrency runs, quickstart 1–11. **Stop and validate.**

### Incremental delivery (P2)

US9 (cancellation, reuses the refund job) → US8 (builder) → US10 (coupons) → US11 (featured) →
US12 (history, stats, emails) → US13 (newsletter, first to cut per PRD R3). Each story is tested
and landed on its own.

### Delegation

Levels follow `CLAUDE.md` and research R20. L1 tasks run the full suite before landing. If Gemini 4
Carbon is not listed in `agy models`, L1 work goes to L2 with high effort or stays at L0. Two
delegated agents never edit the same files at the same time.

---

## Notes

- `[P]` = different files and no dependency on an unfinished task.
- Never delete existing tests without approval (`tests/Feature/ExampleTest.php`,
  `tests/Unit/ExampleTest.php` stay unless the owner agrees).
- No real secrets: `.env.example` only, placeholders only.
- Images: the demo store's photos are free Unsplash photos kept as files in
  `database/seeders/data/demo/photos/` and stored through `ImageProcessor` on each restore (T164),
  because schema v5 stores object keys, never URLs. Vendors still upload their own product images
  and logos (T083, T096).
- Frontend-owned checks (tested in `frontend/`, not here): US1 AC9 redirect rule (FR-003), the
  "excl. tax" label (US4 AC4), demo toast and banner (US7 AC2), and the spec §20.4 Playwright
  journeys.
- Commit only when the owner asks; commit messages cite the task, story and FR IDs.
