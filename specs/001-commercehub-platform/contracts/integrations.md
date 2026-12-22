# Integrations: Stripe webhooks, Next.js revalidation, scheduled jobs

## Stripe webhooks (inbound, not through the BFF)

| Endpoint | Secret | Receives |
|---|---|---|
| `POST /api/webhooks/stripe` | `STRIPE_WEBHOOK_SECRET` | Platform account events: Checkout Sessions, charges, refunds |

There is one Stripe account and no Stripe Connect (owner decision 2026-12-09, research R6).

**Request handling** (FR-PA-1):

1. Verify `Stripe-Signature` → invalid: `400` (nothing stored).
2. `livemode = true` → `400`, logged, not stored (DB CHECK also forbids it).
3. Insert `payment_events` (`type`, refs, `payload`) with
   `ON CONFLICT (stripe_event_id) DO NOTHING`.
4. Dispatch `ProcessPaymentEvent` (only when the row is new), respond `200 {"received": true}`.
   A duplicate delivery also gets `200` and changes nothing.

**Handlers** (each a state-machine transition; mismatched state → `outcome = ignored`):

| Event | Effect | IDs |
|---|---|---|
| `checkout.session.completed` (`payment_status = paid`) | Locked order: not `pending_payment` → `ORDER_NOT_PAYABLE` path; amount ≠ `grand_total_cents` → `AMOUNT_MISMATCH` path; else commit stock, `confirmed/paid`, clear cart rows, history, `sale_credit` ledger entry | US-CHK-03, US-CHK-05, FR-010 |
| `checkout.session.async_payment_succeeded` | Same as completed (defensive) | §12.2 |
| `checkout.session.async_payment_failed` | Release, `expired/failed`, `ASYNC_PAYMENT_FAILED` | US-CHK-04 |
| `checkout.session.expired` | Release, release coupon, `expired/unpaid`, `SESSION_EXPIRED` (no-op if already expired) | US-CHK-04 |
| `charge.refunded`, `refund.updated` (succeeded) | `refund_pending → refunded`, `refunded_at`; refund email. No ledger entry: `CancelPaidOrder` already wrote it | US-ORD-03 AC3, FR-010 |
| `refund.updated` / `refund.failed` (failed) | `refund_pending → refund_failed`, reason stored, alert `refund_failed`, "refund delayed" email. The ledger does not change | US-ORD-03 AC3 |

Refund event type names are confirmed against the installed `stripe-php` version and the Stripe API
version when the refund handler is built (T143).

Order lookup: Checkout Session `metadata.order_id` (set at creation) and
`client_reference_id = order number`; refunds by `stripe_refund_id` / payment intent.

**Retries**: the job retries 5 times with backoff on unexpected errors. After the last failure:
`outcome = failed`, `error` stored (no secrets), alert `webhook_processing_failed`.

## Outbound: Stripe API calls (`Payments\StripeGateway`)

| Call | Idempotency key | Called from | Never inside a transaction |
|---|---|---|---|
| Create Checkout Session | `checkout-order-{id}` | `StartCheckout` after commit | ✓ |
| Expire Checkout Session | `expire-session-{order id}` | abandon, replace, suspend | ✓ |
| Create refund (full amount) | `refund-order-{id}` | `RefundOrder` queued job | ✓ |

## Outbound: Next.js revalidation callback

`POST {NEXT_REVALIDATE_URL}` (e.g. `https://<app>.vercel.app/api/revalidate`)

```http
Authorization: Bearer ${REVALIDATE_SECRET}
Content-Type: application/json

{ "tags": ["store:12"] }
```

Expected `200`. Sent by `RevalidateStorefront` (unique per store for 10 s, after commit; research
R12). Tags: `store:{id}`, `product:{id}`, `featured`, `store-directory` (spec §14.5). Failure is
retried 3 times, then logged; pages still refresh by the hourly fallback.

## Scheduled jobs (`routes/console.php`)

| Schedule | Command / job | Purpose | IDs |
|---|---|---|---|
| daily 03:00 UTC | `demo:reset` | Restore demo data (research R17) | US-DEMO-03 |
| daily | `sanctum:prune-expired --hours=24` | Remove expired tokens | US-AUTH-01 AC3 |
| daily | `model:prune` for `CartMerge` | Remove merge ids older than 30 days | US-CART-02 |
| every 5 min | `orders:expire-stale` (safety net) | For pending orders past `reserved_until + 5 min`: expire the Stripe session first, then release (no-op when the webhook already did) | FR-IN-2 |
| daily | `uploads:prune-orphans` (optional) | Remove R2 objects with no DB row older than 1 day | NFR-DATA-6 |
