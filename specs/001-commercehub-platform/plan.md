# Implementation Plan: CommerceHub Multi-Store Platform (Backend)

**Branch**: `001-commercehub-platform` | **Date**: 2026-12-09 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/001-commercehub-platform/spec.md`, plus the source documents
in `../docs`: `CommerceHub-PRD.md`, `CommerceHub-Project-Spec-v3.md` (cited as "spec §"),
`CommerceHub-schema-v6.sql` (cited as "schema v6"; it replaced v5 on 2026-12-09 when Stripe Connect
was dropped, so earlier rows that say "schema v5" mean the unchanged parts) and
`verify-late-payment-refund.sql`.

**Scope of this plan**: the Laravel API in `backend/`. The Next.js app in `frontend/` is out of scope
for implementation here, but every backend contract it depends on (BFF headers, error format,
OpenAPI, revalidation callback, availability and cart-preview endpoints, image URLs) is designed
here so the frontend can be built against it.

## Summary

Build CommerceHub's backend as a Laravel modular monolith that serves a REST API to the Next.js
BFF and receives Stripe webhooks directly. The data model is schema v5, ported to migrations
without drift (tables, CHECKs, partial unique indexes, composite tenant FKs, the order-status
trigger). Business rules live in one action per rule inside domain modules (spec §14.3): store
lifecycle through `ChangeStoreStatus`, sellability through `Store::canSell()`, stock through
reserve/commit/release/restock/adjust actions guarded by exactly-once indexes, orders through a
three-axis state machine mirrored by the database trigger. Payments go to one platform Stripe account
in test mode (no Connect, owner decision 2026-12-09); each store's share is an append-only vendor
ledger with admin-recorded payouts, with Stripe calls outside DB transactions, idempotency keys on every write,
and a verified, idempotent webhook pipeline that is the only source of payment truth. Side effects
(refund jobs, alerts, storefront revalidation, file deletion, emails) run after commit.

Delivery follows the PRD release plan: Phase 0 foundation, Phase 1 P0 core (spec P1 stories 1–7),
Phase 2 P1 features (spec P2 stories 8–13), with the refund job pulled into Phase 1 because the
automatic-refund path needs it.

## Technical Context

**Language/Version**: PHP 8.5 runtime (local CLI 8.5.13); `composer.json` requires `^8.3`.
Laravel framework `^13.17`.

**Primary Dependencies**: Installed: `laravel/framework` 13, `pestphp/pest` 5 with the Laravel
plugin, `laravel/pint`, `laravel/boost`. **Approved by the owner on 2026-12-09, to be installed in Phase 0.2**
(constitution V): `laravel/sanctum` (via `php artisan install:api`), `stripe/stripe-php`,
`intervention/image` (WebP encoding), `league/flysystem-aws-s3-v3` (Cloudflare R2 through the S3
driver), `dedoc/scramble` (OpenAPI), `resend/resend-php` (Resend mail transport). PHP extensions
needed in the runtime image: `pdo_pgsql`, `redis`, `gd` or `imagick` (with WebP), `intl`,
`bcmath` not required (integer cents only). See [research.md](research.md) R3, R6, R11, R14, R18.

**Storage**: PostgreSQL 16 (15+ required by schema v5: `NULLS NOT DISTINCT`,
`ON DELETE SET NULL (col)`), extension `pg_trgm`. Redis 7 for queue, cache and unique-job locks.
Cloudflare R2 public bucket for product images and logos (object keys stored, never URLs).

**Testing**: Pest 5 feature tests by default, unit tests for pure logic (totals, `cart_hash`,
state machines, section schemas). All tests that touch the database run against PostgreSQL 16,
never SQLite (constitution III). Stripe is faked at the SDK boundary; webhook tests build signed
payloads with the test signing secret. A concurrency proof runs as an Artisan command against a
real database with parallel processes (spec §20.3). Playwright E2E lives in `frontend/`.

**Target Platform**: Linux VPS with Docker Compose (`caddy`, `api`, `queue`, `scheduler`,
`postgres`, `redis`), HTTPS via Caddy + sslip.io. Local development runs the same stack in Docker
because the local PHP has no `pdo_pgsql`, `redis` or image extensions.

**Project Type**: Web service (REST API) behind a Next.js BFF; second app `frontend/` consumes it.

**Performance Goals**: p95 under 300 ms for catalog reads and cart preview, under 800 ms for
checkout creation excluding the Stripe call (NFR-PERF-7, proposed). Vendor change visible on the
public page within 60 s (10 s debounce + job + revalidate, NFR-PERF-6).

**Constraints**: integer cents, USD only; no Stripe call inside a DB transaction; every Stripe
write has an idempotency key; live-mode events rejected; vendor store resolved from the user only;
cross-store access returns `404`; tokens never in a response body readable by browser JS (the BFF
receives them server-side); logs never contain tokens, secrets or card data.

**Scale/Scope**: portfolio demo scale (tens of stores, thousands of products, low concurrent
traffic), but correctness proven under 20 concurrent checkouts. 19 domain tables, 13 domain
modules, ~85 endpoints across five groups (see [contracts/](contracts/)).

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

Constitution v1.0.0 (`.specify/memory/constitution.md`).

| # | Principle | How this plan complies | Status |
|---|---|---|---|
| I | Mandatory quality gates | Every implementation task in `tasks.md` ends with Pint → `clean-code-guard` → `test-guard` → narrow tests; delegated diffs get the same gates at L0 review. Both skills are installed. | PASS |
| II | Clean, conventional Laravel | Thin controllers (validate via Form Request, authorize via Policy, call one Action, return a Resource). Classes created with `php artisan make:* --no-interaction`. | PASS |
| III | Risk-driven testing | Test-first for money, auth, isolation, inventory, state machine, webhooks, refunds. PostgreSQL for all DB tests. IDOR suite for every vendor resource. Concurrency command for oversell and one-pending-order. Tests carry `US-*`/`FR-*` IDs. | PASS |
| IV | Invariants in one place | One action per rule (`ChangeStoreStatus`, `Store::canSell()`, inventory actions, order status enums + `TransitionOrder`, `ComputeOrderTotals`). DB constraints from schema v5 kept verbatim. Side effects after commit. Stripe outside transactions. | PASS |
| V | Maintainable by design | Domain modules per spec §14.3 with public Actions only; one error format with a stable `ErrorCode` enum; new dependencies approved by the owner on 2026-12-09. | PASS |
| VI | Spec and schema traceability | Migrations ported from schema v5 with a schema-parity test; every contract row and task cites `FR-*`/`US-*`. | PASS |

No violation needs a Complexity Tracking entry for the principles themselves; two structural
deviations from the spec are recorded below.

**Post-design re-check (after Phase 1)**: PASS. The data model adds no table or column beyond
schema v5; contracts cover every P0/P1 functional requirement; no Stripe call sits inside a
transaction in any flow in [data-model.md](data-model.md) §State machines.

## Project Structure

### Documentation (this feature)

```text
specs/001-commercehub-platform/
├── spec.md              # Feature spec (/speckit-specify)
├── plan.md              # This file
├── research.md          # Phase 0 decisions
├── data-model.md        # Phase 1 entities, invariants, state machines
├── quickstart.md        # Phase 1 run and validation guide
├── contracts/           # Phase 1 API contracts
│   ├── README.md        # Conventions: auth, BFF headers, errors, pagination, rate limits
│   ├── public.md        # Public catalog, search, storefront, cart preview, newsletter
│   ├── customer.md      # Auth, cart, checkout, orders
│   ├── vendor.md        # Store, balance, catalog, orders, coupons, page builder, subscribers, stats
│   ├── admin.md         # Store review, categories, featured, orders, alerts, stats
│   └── integrations.md  # Stripe webhooks, Next.js revalidation callback, scheduled jobs
├── checklists/
│   └── requirements.md  # Spec quality checklist
└── tasks.md             # Phase 2 (/speckit-tasks; not created here)
```

### Source Code (repository root: `backend/`)

```text
backend/
├── app/
│   ├── Domain/
│   │   ├── Identity/      # User, demo flags, token issuing, DemoRestrictions
│   │   ├── Stores/        # Store, StoreStatus, ChangeStoreStatus, canSell, logo
│   │   ├── StorePages/    # StorePage, section schemas (8 types), publish
│   │   ├── Catalog/       # Category, Product, ProductVariant, ProductImage, search, featured
│   │   ├── Inventory/     # Reserve/Commit/Release/Restock/AdjustStock, InventoryMovement
│   │   ├── Cart/          # CartItem, PreviewCart, MergeGuestCart, CartHash
│   │   ├── Checkout/      # ComputeOrderTotals, StartCheckout, AbandonPendingOrder
│   │   ├── Orders/        # Order, OrderItem, status enums, TransitionOrder, ExpireOrder, fulfillment, cancel
│   │   ├── Payments/      # PaymentEvent, webhook handlers, RefundOrder job, StripeGateway
│   │   ├── Coupons/       # Coupon, eligibility, consume/release
│   │   ├── Newsletter/    # Subscriber, subscribe/unsubscribe, CSV export
│   │   ├── Alerts/        # AdminAlert, RaiseAdminAlert, resolve
│   │   ├── Reporting/     # Vendor and platform stats queries
│   │   └── Demo/          # ResetDemoData action (command in Console/Commands), SandboxSession
│   │       # each module: Actions/ Models/ Enums/ Policies/ Data/ Exceptions/ (Jobs/ Events/ when needed)
│   ├── Http/
│   │   ├── Controllers/Api/{Public,Customer,Vendor,Admin,Webhooks}/
│   │   ├── Middleware/    # TrustBffClient, BlockDemoMutations, RestrictDemoAccount, EnsureStoreWritable, EnsureVendor, EnsurePlatformAdmin
│   │   ├── Requests/      # Form Requests per endpoint
│   │   └── Resources/     # API Resources per entity
│   ├── Support/           # ErrorCode enum, ApiException, Money (round_half_up), ImageProcessor, Jobs/RevalidateStorefront, Jobs/DeleteStoredObjects
│   └── Console/Commands/  # demo:reset, checkout:prove-concurrency
├── config/commerce.php    # tax/shipping/threshold/commission bps, cart max qty, rate limits, image sizes
├── database/
│   ├── migrations/        # schema v5 ported, grouped by table (see research R2)
│   ├── factories/         # one per model, with states (pending/active/suspended store, paid order, …)
│   └── seeders/           # Categories, DemoSeeder (3 demo accounts + demo store)
├── routes/api.php         # five route groups with middleware stacks
└── tests/
    ├── Unit/              # totals, cart hash, state machines, section schemas, money rounding
    ├── Feature/<Module>/  # endpoint and action tests per module, incl. IDOR suites
    └── Database/          # constraint and trigger tests against PostgreSQL (schema parity)

frontend/                  # Next.js 16 app (BFF, storefront, dashboards) — consumes contracts/
compose.yaml               # local stack (currently empty; filled in Phase 0)
```

**Structure Decision**: keep the existing `backend/` + `frontend/` layout (PRD OQ-13) instead of
the spec §14.2 `apps/api` + `apps/web` monorepo; see research R1. Inside `backend/`, use the
spec §14.3 domain layout under `app/Domain/*` with HTTP concerns in the standard `app/Http/*`
folders. The owner approved this layout on 2026-12-09; spec §14.2 should be updated to match.
The owner also approved (2026-12-09) the new folders `app/Domain/*`, `app/Support`, `docker/` and
`database/seeders/data/`, and moving `User` to `app/Domain/Identity/Models` (CLAUDE.md requires
approval for new base folders).

## Delivery Phases

Each phase lists modules in build order, the spec stories and PRD requirement IDs it closes, and
the delegation level from `CLAUDE.md` (L0 reviews and lands everything).

### Phase 0 — Foundation (spec: all stories depend on it)

| Step | Work | IDs | Level |
|---|---|---|---|
| 0.1 | Docker stack: `api` (PHP 8.5 + pdo_pgsql, redis, gd/imagick, intl), `queue`, `scheduler`, `postgres:16`, `redis:7`, `mailpit`; fill `compose.yaml`, fix the `mysql` Makefile target | OQ-13, NFR-OPS-4 | L0 |
| 0.2 | Install the approved dependencies; `install:api` for Sanctum; `.env.example` placeholders | §16.3 | L0 |
| 0.3 | Migrations from schema v5 + schema-parity tests (constraint and index names exist, trigger rejects illegal transitions, `verify-late-payment-refund.sql` scenario passes) | NFR-DATA-1..4, R9 | L2 |
| 0.4 | `config/commerce.php`, `ErrorCode` enum, exception renderer for the unified error format, `Money::roundHalfUp` | FR-API-1, NFR-DATA-4 | L2 |
| 0.5 | Models, enums and factories for all 19 tables (P2 tables: models only) | — | L4 |
| 0.6 | Middleware: `TrustBffClient`, rate limiters, role gates, demo middleware, `EnsureStoreWritable` | NFR-SEC-3, FR-ID-3 | L1 |
| 0.7 | Scramble OpenAPI setup and CI job (Pint, Pest on PostgreSQL service) | NFR-OPS-6 | L2 |

### Phase 1 — P0 core (spec P1 stories 1–7)

| Step | Module | Spec stories | PRD IDs | Level |
|---|---|---|---|---|
| 1.1 | Identity: register/login/logout/me, 7-day tokens, roles | US1 | FR-ID-1, FR-ID-2, US-AUTH-* | L1 |
| 1.2 | Stores: create, `ChangeStoreStatus`, review queue, resubmit limit, `canSell()`, suspension | US2, US6 | FR-ST-1..4, US-STORE-01..04 | L1 |
| 1.3 | Stores: logo pipeline; vendor balance reads (ledger) | US2 | FR-ST-5, FR-010 | L2 |
| 1.4 | Catalog: categories (admin), products, variants, images, archive, stock adjustment | US3 | FR-CA-1..3, FR-IN-1 (adjustment) | L2 |
| 1.5 | Catalog: search, directory, home featured read, storefront and product reads, availability | US4 | FR-CA-4, FR-SP-1 | L2 |
| 1.6 | Revalidation: `RevalidateStorefront` job + event wiring | US4 | FR-WEB-2, NFR-PERF-3 | L2 |
| 1.7 | Cart: preview, merge, DB cart CRUD grouped by store | US1 | FR-CT-1 | L2 |
| 1.8 | Checkout + Inventory: totals, `cart_hash`, one-pending rule, reserve, Stripe session, compensation, abandon | US1, US5 | FR-CO-1..3, FR-IN-1, FR-IN-2 | L1 |
| 1.9 | Payments: webhook endpoints, `payment_events` pipeline, completed/expired/async handlers, auto-refund path, refund job and refund webhooks | US1, US5 | FR-PA-1, FR-PA-2, FR-OR-2, FR-OR-5 | L1 |
| 1.10 | Orders: state machine, history, vendor fulfillment, vendor/admin/customer reads | US5 | FR-OR-1, FR-OR-3, US-ORD-01..02 | L1 |
| 1.11 | Alerts: raise after commit, dedupe, admin inbox, resolve | US6 | FR-AL-1 | L2 |
| 1.12 | Demo: seeders, restrictions, `demo:reset` scheduled nightly | US7 | FR-DM-1, FR-ID-3 | L2 |
| 1.13 | Proof: IDOR suite, concurrency command, full-suite run | all | NFR-TEN-4, NFR-DATA-1 | L0 |

### Phase 2 — P1 features (spec P2 stories 8–13)

| Step | Module | Spec stories | PRD IDs | Level |
|---|---|---|---|---|
| 2.1 | Cancellation after payment (all three roles, not a suspended vendor), reusing the Phase 1 refund job; ledger refund debit in the same transaction | US9 | FR-OR-4 | L1 |
| 2.2 | StorePages builder: draft CRUD, section schemas, publish, theme | US8 | FR-SP-2, FR-SP-3 | L2 |
| 2.3 | Coupons: CRUD, eligibility, consume/release wired into checkout and expiry | US10 | FR-CP-1 | L1 (touches checkout) |
| 2.4 | Featured: nominate, moderate, direct feature | US11 | FR-CA-5 | L2 |
| 2.5 | Emails: order confirmation, refund completed or delayed, store approval/rejection | US12 | FR-EM-1 | L3 |
| 2.6 | Reporting: customer order history, vendor stats, platform stats | US12 | FR-RE-1, US-ORD-04 | L3 |
| 2.7 | Newsletter: subscribe, signed unsubscribe, vendor list and CSV | US13 | FR-NL-1 | L3 |
| 2.8 | Account and store clean-up: password reset, email code, deleting an unused store | PRD OQ-24, OQ-26 | FR-ID-4, FR-ST-7 | L1 |

Note: coupons are P2 in the spec. Schema v5 already has the coupon columns and indexes; they stay
null until step 2.3. Phase 1 checkout takes no coupon input and `ExpireOrder` releases stock only.
Step 2.3 adds `coupon_code`, the discount step of `ComputeOrderTotals` and the consume/release
calls, each with its tests (constitution II: no placeholder code).

### Phase 3 — P3 (only if time remains)

Sandbox store, per-variant images, address book, trend charts, advanced filters, alert emails.
Their tables already exist from Phase 0.3; no schema change needed.

## What the Frontend Gets From This Plan

| Frontend need | Backend deliverable | Where |
|---|---|---|
| Typed client | OpenAPI from Scramble at `/docs/api.json`, consumed by `openapi-typescript` | research R14 |
| BFF auth | Token returned only to the BFF login/register handlers; `X-BFF-Secret` + `X-Client-IP` contract | [contracts/README.md](contracts/README.md) |
| Error UX | One error shape with stable codes for toasts and banners | [contracts/README.md](contracts/README.md) |
| ISR pages | Public store/product/home reads without auth; revalidation callback with tags | [contracts/public.md](contracts/public.md), [contracts/integrations.md](contracts/integrations.md) |
| Live stock | `GET /api/variants/availability` | [contracts/public.md](contracts/public.md) |
| Guest cart | `POST /api/cart/preview` and `/api/cart/merge` grouped by store with `adjustments` | [contracts/public.md](contracts/public.md), [contracts/customer.md](contracts/customer.md) |
| Images | Base object keys + `R2_PUBLIC_BASE_URL` in resources; sizes are fixed suffixes | [data-model.md](data-model.md) |
| Section registry | Section type names and prop schemas shared with Zod | [data-model.md](data-model.md) §StorePage |
| Demo UX | `DEMO_READ_ONLY` code and `user.demo_role` in `/api/me` | [contracts/customer.md](contracts/customer.md) |

## Risks Specific to the Plan

| Risk | Mitigation |
|---|---|
| ~~Stripe Accounts v2 event delivery unverified (OQ-10)~~ | Closed 2026-12-09: no Stripe Connect (research R6, R21) |
| SQLite in `.env.example` and in Laravel test defaults would silently skip constraints | Phase 0 switches `phpunit.xml` and `.env.example` to PostgreSQL; a smoke test fails if the driver is not `pgsql` |
| Migration drift from schema v5 (PRD R9) | Schema-parity tests in `tests/Database` list every named constraint, index and the trigger |
| Concurrency tests cannot run inside a wrapping transaction | Concurrency proof uses a separate command and database, not `RefreshDatabase` (research R4) |

## Complexity Tracking

| Violation | Why Needed | Simpler Alternative Rejected Because |
|-----------|------------|-------------------------------------|
| Repo layout differs from spec §14.2 (`backend/` + `frontend/` instead of `apps/api` + `apps/web`) | Both apps already exist with tooling (Boost, spec-kit, Next 16) in these folders | Moving them now costs setup work and breaks paths in `CLAUDE.md`, `.specify` and agent config for no product benefit; spec §14.2 gets updated instead (approved by the owner on 2026-12-09, closes OQ-13) |
| Product category level is an App rule only (active level-2 category), not enforced by the database (constitution IV) | Owner decision 2026-12-09: keep schema v5 unchanged | A DB check needs schema v6 and an ADR (constitution VI) for a rule that the product Form Requests and `tests/Feature/Catalog/VendorProductTest.php` already enforce; products are written only through `CreateProduct`/`UpdateProduct` |
| Raw SQL (`DB::statement`) inside migrations for CHECKs, partial/GIN indexes, generated columns, composite FKs with `SET NULL (col)` and the status trigger | Schema v5 is the source of truth and uses PostgreSQL features the schema builder does not express | Re-modelling with builder-only features would drop constraints that the constitution (IV) requires at DB level |
