# Quickstart: Run and Validate the CommerceHub Backend

This guide proves the plan works end to end once it is implemented. It references the
[contracts](contracts/README.md) and [data model](data-model.md) instead of repeating them.
Commands assume the Phase 0 Docker stack (research R1, R4); the local PHP has no `pdo_pgsql`, so
run PHP commands inside the `api` container.

## Prerequisites

- Docker Desktop; the repo root `compose.yaml` filled in Phase 0 with `api`, `queue`, `scheduler`,
  `postgres` (16), `redis` (7), `mailpit`.
- Stripe test-mode account (one platform account, no Connect), a restricted key, a Payment Method
  Configuration with immediate methods only, and the Stripe CLI for local webhook forwarding.
- `backend/.env` from `.env.example` with placeholders replaced locally (never committed):
  `DB_CONNECTION=pgsql`, `QUEUE_CONNECTION=redis`, `CACHE_STORE=redis`, `STRIPE_KEY`,
  `STRIPE_WEBHOOK_SECRET`, `STRIPE_PMC_ID`, `BFF_SHARED_SECRET`, `FRONTEND_URL`,
  `REVALIDATE_SECRET`, `NEXT_REVALIDATE_URL`, R2 credentials and `R2_PUBLIC_BASE_URL`.

## Setup

```powershell
docker compose build
```

`vendor/` is a named Docker volume, so install dependencies inside the container before the
first start (and after every `composer.lock` change):

```powershell
docker compose run --rm --no-deps api composer install --no-interaction
```

```powershell
docker compose up -d
```

```powershell
docker compose exec api php artisan migrate:fresh --seed
```

```powershell
docker compose exec api php artisan db:seed --class=DemoAccountsSeeder
```

```powershell
stripe listen --forward-to localhost:8000/api/webhooks/stripe
```

Expected: migrations create all schema v6 objects; `--seed` creates the categories and the sample
stores; `DemoAccountsSeeder` writes the three demo accounts and the demo store with its sample data
([data-model.md](data-model.md) §Demo reset). It needs the categories, and running it again replaces
what the demo store holds. It refuses to run outside local and testing, because the passwords are
public; online, `demo:reset` does the first fill. The three logins work while `DEMO_ENABLED` is on,
which is the default when `APP_ENV` is `local`.

## Automated checks (run before landing any change)

```powershell
docker compose exec api vendor/bin/pint --dirty --format agent
```

```powershell
docker compose exec api php artisan test --compact
```

```powershell
docker compose exec api php artisan checkout:prove-concurrency --clients=20 --stock=5
```

```powershell
docker compose exec api php artisan checkout:prove-concurrency --same-user --clients=10
```

Expected: Pint clean; all tests green, including `tests/Database` (schema parity, trigger, late
payment) and `tests/Feature/Isolation`; concurrency run 1 reports exactly 5 successful orders and
`reserved <= on_hand` throughout; run 2 reports exactly 1 pending order.

Plus the constitution gates for each session: `clean-code-guard` on changed production code and
`test-guard` on changed tests.

## Validation scenarios (map to spec user stories)

Call through the BFF in the full app, or directly with the `X-BFF-Secret` header when testing the
API alone. Endpoints are in [contracts/](contracts/README.md).

| # | Story | Steps | Expected |
|---|---|---|---|
| 1 | US1 shop and pay | Preview a guest cart with variants from two stores → register → merge → quote and checkout store A with an address → pay in the returned `checkout_url` with `4242 4242 4242 4242` → poll order status | Merge returns `adjustments`; checkout returns `checkout_url`; after the webhook the order is `confirmed/paid/unfulfilled`, stock committed, only store A's cart rows gone |
| 2 | US1 double submit | Repeat the checkout call twice with the same cart, then change a quantity and call again | Same `order_id` and `reused: true`; after the change the old order is `expired` (`CUSTOMER_ABANDONED`) and a new order exists |
| 3 | US2 vendor lifecycle | Create a store → admin reject with reason → vendor resubmit → admin approve → `GET /api/vendor/balance` | History rows `null→pending→rejected→pending→active`; after approval `can_sell: true`, the store appears in `GET /api/stores`, and the balance is `0` available and `0` pending |
| 4 | US3 catalog | Create a product with 3 variants and an image; try a duplicate SKU and a 6 MB image; adjust stock | Duplicate and oversize rejected `422`; movements show `adjustment`; image has three URLs |
| 5 | US4 discovery | Search `hoodie`; change a price; watch the revalidation call (log or Next.js) | Results show store names; one revalidation call with `store:{id}` within ~10 s |
| 6 | US5 unpaid endings | Start checkout, then `stripe trigger checkout.session.expired` style expiry (or abandon) | Order `expired`, reservation released once, coupon usable again |
| 7 | US5 late payment | Run `tests/Database/LatePaymentRefundTest` scenario via a feature test that replays `checkout.session.completed` for an expired order 3 times | Order stays `expired`, payment `refund_pending`, one refund job, one open alert |
| 8 | US6 suspension | Admin suspends a store with a pending and a paid order | Storefront `404 STORE_UNAVAILABLE`; pending order `expired`/`STORE_SUSPENDED`; vendor product edit and order cancel `403 STORE_NOT_WRITABLE`; fulfillment update still works |
| 9 | US6 alerts | Resolve the alert from scenario 7 with a note | Alert resolved, count drops |
| 10 | US7 demo | Log in as demo admin and approve any store; as demo vendor change password, then add a product photo; register a normal user and open the users list as demo admin; run `php artisan demo:reset`; set `DEMO_ENABLED=false` and sign in as a demo account | `403 DEMO_READ_ONLY`; `403 DEMO_RESTRICTED` twice; the new user's name and email are hidden; demo data back to seed; the same answer as a wrong password |
| 11 | IDOR | As vendor B request vendor A's product, order, coupon and page draft ids, then export subscribers | Every id request `404 NOT_FOUND`; the file holds only vendor B's subscribers |
| 12 | US9–13 (Phase 2) | Cancel a paid order as customer; create and race a coupon with limit 1; publish a draft page; nominate and approve a featured product; subscribe twice and unsubscribe | One `refund_debit` at once, refund flow `refund_pending → refunded`, restock once; exactly one coupon use; only that store revalidated; featured on home; both subscribes `202`; unsubscribe succeeds |
| 13 | Language and emails (US-I18N-06, FR-EM-1) | With the `queue` service up: register with `Accept-Language: ar`; change `locale` with `PATCH /api/me`; pay an order, cancel it and let Stripe confirm the refund; as admin approve one waiting store and reject another | `users.locale` follows; Mailpit (<http://localhost:8025>) has one email for the payment, the refund, the approval and the rejection, each in the recipient's language with an HTML and a text part; the cancellation itself sends none |

## Frontend hand-off check

- `GET /docs/api.json` (non-production) returns the OpenAPI document; `frontend/` generates types
  from it.
- Error bodies match [contracts/README.md](contracts/README.md) for every code listed there.
