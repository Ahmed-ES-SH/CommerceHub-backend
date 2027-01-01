# Integrations: Stripe webhooks, emails, Next.js revalidation, scheduled jobs

## Stripe webhooks (inbound, not through the BFF)

| Endpoint | Secret | Receives |
|---|---|---|
| `POST /api/webhooks/stripe` | `STRIPE_WEBHOOK_SECRET` | Platform account events: the types in the handlers table below |

There is one Stripe account and no Stripe Connect (owner decision 2026-12-09, research R6).

**Request handling** (FR-PA-1):

1. Verify `Stripe-Signature` → invalid: `400` (nothing stored).
2. `livemode = true` → `400`, logged, not stored (DB CHECK also forbids it).
3. Insert `payment_events` (`type`, refs, `payload`) with
   `ON CONFLICT (stripe_event_id) DO NOTHING`.
4. Dispatch `ProcessPaymentEvent` (only when the row is new), respond `200 {"received": true}`.
   A duplicate delivery also gets `200` and changes nothing.

**Handlers** (each a state-machine transition). A handler reads the order's state first; an event that
does not fit it gets `outcome = ignored`. Expected ones are logged as info: repeats, such as an ending for an
order that has already ended or is confirmed, a completed session that is not paid, a refund event that
arrives after a later one, and an event with the demo reset mark whose order is gone. Any other event
that a handler ignores is logged as an error.

| Event | Effect | IDs |
|---|---|---|
| `checkout.session.completed` (`payment_status = paid`) | Locked order: `pending_payment` with the right amount → commit stock, `confirmed/paid`, clear cart rows, history, `sale_credit` ledger entry; `pending_payment` with amount ≠ `grand_total_cents`, or not in USD → `AMOUNT_MISMATCH` path; `expired` with payment `unpaid` or `failed` → `ORDER_NOT_PAYABLE` path; any other state (already confirmed, or its refund has started) → ignored, never refunded | US-CHK-03, US-CHK-05, FR-010 |
| `checkout.session.completed` (any other `payment_status`) | Ignored: no money has arrived | US-CHK-03 |
| `checkout.session.async_payment_succeeded` | Same as completed (defensive) | §12.2 |
| `checkout.session.async_payment_failed` | Release, `expired/failed`, `ASYNC_PAYMENT_FAILED` | US-CHK-04 |
| `checkout.session.expired` | Release, release coupon, `expired/unpaid`; reason `STORE_SUSPENDED` when the order's store is suspended (read without a lock), otherwise `SESSION_EXPIRED` (no-op if already expired) | US-CHK-04, US-STORE-04 |
| `refund.created`, `refund.updated` (`pending` or `requires_action`) | The refund id is saved; the state stays `refund_pending` | US-ORD-03 AC3 |
| `refund.created`, `refund.updated` (`succeeded`) | `refund_pending → refunded`, `refunded_at`; `OrderRefunded` email ([Emails](#emails)). No ledger entry: `CancelPaidOrder` already wrote it | US-ORD-03 AC3, FR-010 |
| `refund.created`, `refund.updated`, `refund.failed` (`failed` or `canceled`) | `refund_pending → refund_failed`, or `refunded → refund_failed` when the refund fails after it succeeded; final. Stripe's reason stored, or the refund's status when Stripe gives none; alert `refund_failed`, `OrderRefundDelayed` email ([Emails](#emails)). The ledger does not change | US-ORD-03 AC3 |

- **`ORDER_NOT_PAYABLE` path:** the order stays `expired`, its payment goes `paid → refund_pending`.
- **`AMOUNT_MISMATCH` path:** the order is `cancelled`, its stock is released, its payment goes
  `paid → refund_pending`.
- Both save the payment intent id, raise one alert and send one `RefundOrder` job after the commit. The
  store gets no `sale_credit`.

Order lookup: Checkout Session `metadata.order_id` (set at creation) and
`client_reference_id = order number`; refunds by `metadata.order_id`, then by payment intent.

- **Orders the demo reset may delete** (the demo store's, and those placed by a demo login): the Checkout
  Session, its PaymentIntent and the refund request carry `metadata.demo_reset = "1"` next to `order_id`.
  Other orders send `order_id` alone. An event with the mark whose order is gone is ignored as expected:
  logged as info, no alert, no retry, also when it reports a payment. While the order exists, the mark
  changes nothing. A refund made by hand in Stripe carries no mark. An event that arrives while the
  reset is deleting its order is stored once the order is gone, with no order and no store, and that same
  delivery is answered `200`.
- A Checkout Session event of another session than the order's own `stripe_checkout_session_id` (also when
  the order has none saved), or of no known order, is ignored. If that session was paid, it also raises a
  `webhook_processing_failed` alert, with the order when it is known (not for a marked event without an
  order, see above).
- A refund counts only for the order's own `stripe_payment_intent_id`. The first one that counts is saved as
  `stripe_refund_id`; from then on only its events change the order. Before that, the order must be in
  `refund_pending`, and the refund must be ours (`metadata.order_id`) or made by hand in Stripe.
- A refund made by hand counts only when it is for the full amount that was paid and has not failed or been
  canceled. That amount comes from the paid session event, because an order that was paid a wrong amount has
  another `grand_total_cents`.
- Any other refund is ignored and logged as an error, without an alert.

**Retries**: the job retries 5 times with backoff on unexpected errors. After the last failure:
`outcome = failed`, `error` stored (no secrets), alert `webhook_processing_failed`. `payments:reconcile`
runs unfinished and failed events again; an event that fails again raises no second alert. A late failure
never overwrites an event that another try has already finished (`processed` or `ignored`).

## Outbound: Stripe API calls (`Payments\StripeGateway`)

| Call | Idempotency key | Called from | Never inside a transaction |
|---|---|---|---|
| Create Checkout Session | `checkout-order-{id}` | `StartCheckout` after commit | ✓ |
| Expire Checkout Session | `expire-session-{order id}-{random}`, new for each attempt | abandon, replace, suspend, `orders:expire-stale`, `demo:reset` | ✓ |
| Create refund (full amount) | `refund-order-{id}` | `RefundOrder` queued job; `demo:reset` for a refund still waiting | ✓ |

- **Keys:** Stripe repeats the saved answer of a key, errors included, for at least 24 hours. Opening a
  session and refunding keep one fixed key per order, so a retry can never charge or refund twice.
  Closing a session is safe to repeat, so each attempt gets a new key and is not answered with an old
  error.
- **Time limit:** each call stops after 10 seconds, 5 of them to connect, and `stripe-php` does not
  retry it. Replacing a pending order makes at most three calls, so 30 seconds.
- **Create Checkout Session** sends `expires_at` 31 minutes ahead (Stripe's minimum is 30, measured when
  Stripe receives the request), `success_url` and `cancel_url`
  ([customer.md](customer.md) §Checkout and orders). `FRONTEND_URL` and `STRIPE_PMC_ID` are checked before
  any stock is reserved.
- **The new session's id** is saved under the order's lock, also when the order ended while Stripe was
  answering, because a late payment is only refunded when the id is known. The address of an ended
  order's page is not given out ([customer.md](customer.md) §Checkout and orders).
- **Ending an unpaid order** closes its page, then locks the order. The order ends only if it still has
  the page that was closed, or still none; a page saved in between is closed first. An order only ever
  gets one page.
- **`ExpireSuspendedStoreOrder`** is sent after the commit of a suspension, one per order that waits for
  payment. It closes the page and ends the order with `STORE_SUSPENDED`; 5 tries with the waits of
  `RefundOrder`, and only a Stripe failure is tried again. Closing the page makes Stripe send
  `checkout.session.expired`, which can arrive before the job ends the order. After a quick
  reactivation that event can still record `SESSION_EXPIRED`.
- **`RefundOrder`** is sent after the commit and first checks that the order still needs a refund. When
  the request keeps failing, it raises a `refund_failed` alert and the order stays `refund_pending`,
  because Stripe may have made the refund. An order of the demo store without a payment (sample data) is
  marked `refunded` without a call to Stripe, by the system and without an email.
- **A queued job whose order is gone** (`ExpireSuspendedStoreOrder`, `RefundOrder`, the order emails) is
  dropped without a failed job.

## Emails

Order and store emails (FR-EM-1). The account emails (reset link, code) are in
[customer.md](customer.md) §Auth.

| Email | Sent when | To | Not sent |
|---|---|---|---|
| `OrderConfirmed` | `CheckoutSessionCompleted` confirms the order | the order's customer | when the payment is ignored or refunded instead |
| `OrderRefunded` | `RefundUpdated` moves the payment to `refunded` | the order's customer | at the cancellation itself (it waits for Stripe), or for a repeated event |
| `OrderRefundDelayed` | `RefundUpdated` moves the payment to `refund_failed` | the order's customer | when the refund request keeps failing: the order stays `refund_pending` and only the admin is alerted |
| `StoreApproved` | an admin approves a `pending` store | the store's owner | for a reactivation, or a status set by the system or a seeder |
| `StoreRejected` | an admin rejects a `pending` store | the store's owner | for a suspension, or a status set by the system or a seeder |

- **The demo store** (`stores.is_demo`): its `OrderConfirmed` also says "This is the demo store. Its
  orders are deleted every night.", in the recipient's language, in both parts. No other email changes.
- **Versions of `OrderRefunded`**, by the reason in the order's history: `CUSTOMER_CANCELLED`,
  `VENDOR_CANCELLED`, `ADMIN_CANCELLED`, `ORDER_NOT_PAYABLE` and `AMOUNT_MISMATCH`. After a wrong amount,
  the refunded amount is what was paid, not the order's total.
- **A refund that fails after it succeeded** sends both: `OrderRefunded`, later `OrderRefundDelayed`.
- **A late payment's order** (`ORDER_NOT_PAYABLE`) is `expired`, not cancelled, so its
  `OrderRefundDelayed` says so.
- **All five:**
  - Queued after the commit.
  - Written in the recipient's `users.locale`, with an HTML and a plain-text part. No pictures in this
    release.
  - In production not sent to `is_demo` people; checked when the email is sent.
  - When its order or store is gone by then, the email ends quietly.
  - No Stripe id, reason code, card number or admin's name.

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
| daily 03:07 UTC; again at 04:07 and 05:07 while no run has succeeded since 03:00 | `demo:reset` | Put the demo data back ([data-model.md](../data-model.md) §Demo reset, research R17). Closes the open Stripe pages and asks for waiting refunds first; never two runs at once; does not pause the queue; not scheduled while `DEMO_ENABLED` is off or locally | US-DEMO-03 |
| daily | `sanctum:prune-expired --hours=24` | Remove expired tokens | US-AUTH-01 AC3 |
| daily | `model:prune` for `CartMerge` | Remove merge ids older than 30 days | US-CART-02 |
| every 5 min | `orders:expire-stale` (safety net) | For pending orders past `reserved_until + 5 min`, oldest first, 100 at most: expire the Stripe session first, then release (no-op when the webhook already did). Never two runs at once (the lock ends after 15 min); one failure doesn't stop the rest. A session that is already complete while the order still waits leaves the order as it is and raises a `webhook_processing_failed` alert with the order | FR-IN-2 |
| every 15 min | `payments:reconcile` | Looks at the last 3 days without the newest 10 minutes, never two runs at once (the lock ends after 30 min). `RetryUnfinishedPaymentEvents` runs unfinished and failed events again, by `received_at`; `ResendMissingRefunds` sends `RefundOrder` again for orders in `refund_pending` without a refund id, by `refund_requested_at`. An error in one doesn't stop the other | US-CHK-05 |
| daily | `uploads:prune-orphans` (optional) | Remove R2 objects with no DB row older than 1 day | NFR-DATA-6 |
