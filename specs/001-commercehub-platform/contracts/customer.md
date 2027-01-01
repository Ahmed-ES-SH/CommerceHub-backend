# Customer API (authentication and any logged-in user)

## Auth (called only by Next.js route handlers; throttle `auth`)

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `POST /api/auth/register` | `{ name, email, password, password_confirmation }` | `201 { data: { token, expires_at, user: Me } }` — the BFF stores `token` in the httpOnly cookie and **never forwards it to the browser** | `422` | US-AUTH-01 |
| `POST /api/auth/login` | `{ email, password }` | `200` same shape | `422 VALIDATION_FAILED` (generic "credentials invalid"), also for a demo login while the demo is switched off ([README.md](README.md) §Demo logins) | US-AUTH-01 |
| `POST /api/auth/logout` | — | `204`; current token deleted | `401` | US-AUTH-01 AC2 |
| `GET /api/me` | — | `Me` | `401` | US-AUTH-02 |
| `PATCH /api/me` | `{ name?, email?, password?, password_confirmation?, current_password?, locale? }` (`current_password` required for a new email or password, not for `locale`) | `Me`. All fields save or none. A new email is unconfirmed and gets a code; a new password deletes the user's other tokens; both delete an open reset link | `422` by field, `403 DEMO_RESTRICTED` for email/password on demo users, `403 DEMO_READ_ONLY` for any change by the demo admin | US-AUTH-05, US-DEMO-03 |
| `POST /api/auth/forgot-password` (P1) | `{ email }` | always `202 { data: { status: "accepted" } }`; sends a link only when an account exists and is not a demo account | `422` invalid email only | US-AUTH-04 |
| `POST /api/auth/reset-password` (P1) | `{ email, token, password, password_confirmation }` | `204`; deletes all tokens of the user | `422` on `password`; `422` on `token` for a link that is expired, used or wrong, with the same answer for unknown and demo addresses | US-AUTH-04 |
| `POST /api/auth/email/code` (P1) | — (logged in) | `202 { data: { status: "accepted" } }`; sends a new 6-digit code, or nothing to a confirmed address or a demo user. Also sent after registration and an email change | `401`, `429` | US-AUTH-01 AC6 |
| `POST /api/auth/email/confirm` (P1) | `{ code }` (logged in) | `Me` | `422 CODE_INVALID` wrong code, `422 CODE_EXPIRED` old, used up (5 wrong tries) or none | US-AUTH-01 AC6 |

`Me` = `{ id, name, email, email_verified_at, locale, is_platform_admin, is_demo, demo_role, store: { id, slug, name,
status, can_sell, rejection_reason, status_reason } | null }`. `status_reason` is why the store is rejected or
suspended, otherwise `null` (see [vendor.md](vendor.md)).

**Language** (US-I18N-06): `Me.locale` is `en` or `ar`, the language of the user's order and store emails
([integrations.md](integrations.md) §Emails).

- Registering saves the language of the request: its `Accept-Language` (`ar` or `en`, otherwise `en`).
- `PATCH /api/me` changes it, alone or with other fields, without a password. Any other value is `422`
  on `locale`.
- Reading `Me` never changes it, and Laravel doesn't change it at sign-in: the frontend saves it with
  the `PATCH`.

Account emails (the reset link and the code) don't use it. They are written in the `Accept-Language` of
the request that asks for them (`ar` or `en`, otherwise `en`) and link to `FRONTEND_URL`.

Tokens expire after 7 days. A confirmed email is never required to buy or sell (FR-004). The redirect-target rule (US-AUTH-03) is enforced in the frontend;
the API has no redirect parameter.

## Cart (database cart)

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/cart` | — | `CartGroups` (see [public.md](public.md)) | — | US-CART-03 |
| `POST /api/cart/merge` | `{ items: [{ variant_id, quantity }], merge_id? (UUID) }` (guest `localStorage`) | `CartGroups` with `adjustments` | `422` | US-CART-02 |
| `PUT /api/cart/items/{variantId}` | `{ quantity }` (1–10; capped at availability) | `CartGroups` | `404`, `422` | US-CART-03 |
| `DELETE /api/cart/items/{variantId}` | — | `CartGroups` | — | US-CART-03 |

`merge_id` makes a merge safe to retry when its answer was lost. Ids belong to one user and are kept
for 30 days. A repeated id changes nothing and answers `200` with the current cart; the adjustments
of the first merge are not repeated. Without a `merge_id`, every request adds its quantities.
Only this endpoint reads `merge_id`; the guest preview ignores it.

## Checkout and orders

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `GET /api/checkout/{storeSlug}/quote?coupon=` | — | `{ store, items, totals: { subtotal_cents, discount_cents, shipping_cents, tax_cents, grand_total_cents }, coupon }` ([Coupons at checkout](#coupons-at-checkout)) | `404 STORE_UNAVAILABLE`, `422 CART_EMPTY`, `429` | US-CHK-01 AC5 |
| `POST /api/checkout/{storeSlug}` | `{ shipping_address: { recipient_name, line1, line2?, city, state?, postal_code, country (ISO-2), phone? }, coupon_code? }` | `201` (new) or `200` (reused) `{ data: { order_id, number, checkout_url, reserved_until, reused: bool } }` | `403 DEMO_READ_ONLY` (demo admin), `404 STORE_UNAVAILABLE`, `422 CART_EMPTY`, `422 INSUFFICIENT_STOCK` (`details.variant_ids`), `422 COUPON_INVALID`, `422 COUPON_ALREADY_USED` (both with `details`, [Coupons at checkout](#coupons-at-checkout)), `409 ORDER_ALREADY_PAID` (`details.order_number`), `429`, `502 PAYMENT_PROVIDER_UNAVAILABLE` | US-CHK-01, US-CHK-02, FR-CO-1..3 |
| `GET /api/orders/{number}/status` | — | `{ number, status, payment_status, fulfillment_status }` (return page polls this; never confirms anything) | `404` (other user's order) | US-CHK-03 AC1 |
| `POST /api/orders/{number}/abandon` | — | `200 OrderDetail` (`expired`) | `404` (other user's order), `409 ORDER_ALREADY_PAID` (`details.order_number`), `409 ILLEGAL_TRANSITION`, `429`, `502 PAYMENT_PROVIDER_UNAVAILABLE` | US-CHK-04 AC2 |
| `GET /api/orders` (P1) | `?group=&q=&page=&per_page=` (below) | `OrderSummary[]` across stores, paginated, with `meta.counts`, `meta.orders_count` and `meta.stores_count` | `422` | US-ORD-04 |
| `GET /api/orders/{number}` | — | `OrderDetail` | `404` | US-ORD-04 |
| `POST /api/orders/{number}/cancel` (P1) | — | `200 OrderDetail` (`cancelled` / `refund_pending`) | `404`, `409 ORDER_NOT_CANCELLABLE`, `429` ([Cancelling a paid order](#cancelling-a-paid-order)) | US-ORD-03 |

The quote's `items` are cart lines as in [public.md](public.md) §Cart preview, with `product_slug` and
`compare_at_price_cents`; its `store` is `{ id, slug, name, can_sell, is_demo }`, without `theme`.
`is_demo` is `true` for the demo store, whose orders are deleted every night, so checkout says so. Its
totals price the whole saved quantity, also when less is available, so its `subtotal_cents` can be
higher than the cart's.

Starting a checkout:

- **Reuse:** the shopper's pending order for that store is returned (`200`, `reused: true`) while the
  cart, the coupon code and the grand total are still the same and 5 minutes of its time are left.
  Otherwise its payment page is closed, the order expires and a new one is made (`201`).
- **Way back from Stripe:** `{FRONTEND_URL}/{locale}/checkout/{storeSlug}/return?order={number}`. Leaving
  the payment page without paying adds `&canceled=1`. The locale is the request's `Accept-Language`
  (`ar` or `en`, otherwise `en`). A reused order keeps the addresses it was made with.
- **Time to pay:** 31 minutes, sent as `reserved_until`. Stripe's minimum is 30 minutes, measured when
  Stripe receives the request, so exactly 30 could be refused.
- **`ORDER_ALREADY_PAID`:** the older pending order was just paid. `details.order_number` is that order,
  always the shopper's own.
- **Order ended while its page was being opened** (the store was suspended, or the order was ended
  meanwhile): the page's address is not given out. The page's id is still saved, so a payment on it is
  refunded. The answer is `404 STORE_UNAVAILABLE` when the store can no longer sell, otherwise `429`
  with `Retry-After: 5`; trying again then makes a new order.
- **`429`:** the limit was reached, another request is still preparing this checkout, or the case
  above. All send `Retry-After`, the last two always `5`. After the second one, trying again returns
  that request's order.

Abandoning an order closes its payment page first, then ends the order and frees its stock:

- A page that was still being opened when the order was read is closed too, before the order ends.
- An order that has already expired is returned as it is (`200`), so asking twice is safe.
- `ORDER_ALREADY_PAID`: the shopper paid before the page could be closed. The payment wins and the order
  keeps its state.
- `ILLEGAL_TRANSITION`: the order was cancelled.
- `PAYMENT_PROVIDER_UNAVAILABLE`: Stripe didn't answer. The order still waits for payment.

### Coupons at checkout

**Reading the code** (the quote's `coupon` and checkout's `coupon_code`). Outer spaces are removed and
letter case is ignored. A code that isn't sent, or is `null` or empty once trimmed, means no coupon. A
badly written code (not 3 to 40 of `A`–`Z`, `0`–`9`, `-` and `_`) is refused as `not_valid`, never as
`VALIDATION_FAILED`. A quote's `coupon` that isn't text, such as `coupon[]=`, counts as none;
checkout's `coupon_code` that isn't a string or `null` answers `422 VALIDATION_FAILED` on
`coupon_code`.

**Reasons for refusing.** Checked in this order; the first that fits is the answer. Dates are compared
with the server's time cut to whole seconds, and `starts_at` and `expires_at` both still work.

| `reason` | When |
|---|---|
| `not_valid` | A badly written code, no such code in this store, a coupon that is turned off, or one that hasn't started |
| `expired` | `expires_at` has passed |
| `used` | The shopper already has a confirmed or cancelled order with this coupon |
| `limit` | The coupon's uses have reached `usage_limit` |
| `minimum` | The subtotal, before the discount, is below `min_subtotal_cents` |

**The shopper's own unpaid order** in this store is not a use, in the quote and at checkout, because
checkout reuses or replaces it. When it holds this same coupon, `limit` also counts one use fewer. A
paid or cancelled order still counts, and an expired one never does.

**The discount.** A percentage is `subtotal_cents × percent_bps / 10000`, rounded half up once; a
fixed coupon takes its `amount_cents`. It is never more than the subtotal. Shipping (and whether it is
free), tax and the platform's fee are counted from the items after the discount (spec §8.2).

**`coupon` in the quote** is `null` when no code was sent. Otherwise:

| Field | Type | Content |
|---|---|---|
| `code` | string | The code as read: trimmed, in capitals |
| `applied` | boolean | Whether `totals` include the discount |
| `reason` | `not_valid` \| `expired` \| `used` \| `limit` \| `minimum` \| null | Why it was refused; `null` when applied |
| `type` | `fixed` \| `percentage` | |
| `percent_bps` | integer \| null | `null` for a fixed coupon |
| `amount_cents` | integer \| null | The coupon's fixed amount, `null` for a percentage. What was taken off is `totals.discount_cents` |
| `min_subtotal_cents` | integer \| null | |
| `below_free_shipping_notice` | boolean | `true` when the discount is applied and the items reach the free shipping limit before it and not after it |

A refused code never fails the quote: it answers `200` with `discount_cents` `0` and the totals
without the discount. With `not_valid`, `coupon` holds only `code`, `applied: false` and `reason`, so
nothing about a hidden or scheduled coupon is told. The other four reasons send every field.

```json
{
  "totals": { "subtotal_cents": 32200, "discount_cents": 3220, "shipping_cents": 1500, "tax_cents": 4057,
    "grand_total_cents": 34537 },
  "coupon": { "code": "KILN10", "applied": true, "reason": null, "type": "percentage", "percent_bps": 1000,
    "amount_cents": null, "min_subtotal_cents": 5000, "below_free_shipping_notice": true }
}
```

```json
{ "coupon": { "code": "NEWYEAR15", "applied": false, "reason": "not_valid" } }
```

**Paying with a refused code** answers `422`. No order is made, and the shopper's pending order for
this store is left as it is, with its payment page open.

| Code | `details` |
|---|---|
| `COUPON_INVALID` | `{ reason }`, one of `not_valid`, `expired`, `limit`; or `{ reason: "minimum", min_subtotal_cents }` |
| `COUPON_ALREADY_USED` | `{ reason: "used" }` |

```json
{
  "code": "COUPON_INVALID",
  "message": "This coupon needs a larger subtotal.",
  "errors": null,
  "details": { "reason": "minimum", "min_subtotal_cents": 5000 }
}
```

**Using the coupon.** The new order takes one use in the transaction that reserves its stock, and keeps
the code (`coupon_code`) and the discount. An order that ends unpaid (`expired`) gives the use back,
once. A paid order never does, also when it is cancelled; neither does an order cancelled for a wrong
amount. A late payment releases nothing.

- **The coupon changes or runs out while the order is being made:** the same `422` answers and nothing
  of the new order is saved. An older pending order that was being replaced has already ended. When
  the coupon can be used again by the time it is read for the reason, the answer is `429` with
  `Retry-After: 5` instead, and trying again works.
- **An unpaid order keeps its discount** when the seller changes or turns off the coupon meanwhile, if
  it is paid with "Continue payment" (its `checkout_url`). Starting a checkout again checks the coupon
  as it is then: a refused code answers `422`, and a new total replaces the order.

### Order shapes

The shopper's answers here, the seller's ([vendor.md](vendor.md) §Orders) and the admin's
([admin.md](admin.md) §Orders) are built from these shapes. Ids and money are integers, times
ISO-8601 UTC strings. Every field named is always sent; `null` is written where it can be.

**The order** (every order answer, rows of a list too):

| Field | Type | Content |
|---|---|---|
| `number` | string | `CH-000123` |
| `created_at` | string | When the order was placed |
| `status` | `pending_payment` \| `confirmed` \| `expired` \| `cancelled` | |
| `payment_status` | `unpaid` \| `paid` \| `failed` \| `refund_pending` \| `refunded` \| `refund_failed` | |
| `fulfillment_status` | `unfulfilled` \| `processing` \| `shipped` \| `delivered` | |

**One order in full.** `OrderDetail`, `VendorOrder` and `AdminOrder` also send:

| Field | Type | Content |
|---|---|---|
| `subtotal_cents`, `discount_cents`, `shipping_cents`, `tax_cents`, `grand_total_cents` | integer | The totals, as computed at checkout |
| `coupon_code` | string \| null | |
| `paid_at` | string \| null | When the payment was recorded, also a late one or one of a wrong amount; `null` if nothing was ever paid |
| `refunded_at` | string \| null | When Stripe reported the refund as done, `null` before that. A refund the bank returns later (`refund_failed`) keeps it, so show it only while `payment_status` is `refunded` |
| `shipped_at`, `delivered_at` | string \| null | When delivery reached that step |
| `items` | `OrderItem[]` | At least one, in the order of the lines (line id, lowest first) |
| `shipping_address` | `OrderAddress` | |
| `history` | `OrderHistoryEntry[]` | Oldest first, by `id` |

**`OrderItem`**

| Field | Type | Content |
|---|---|---|
| `product_id` | integer | The same for two variants of one product |
| `variant_id` | integer | Unique within an order |
| `product_name`, `variant_label`, `sku` | string | Copies made at checkout. `variant_label` is `""` for a product without options |
| `unit_price_cents`, `quantity`, `line_total_cents` | integer | Copies made at checkout; `quantity` is 1 to 10 |
| `product_slug` | string | The product's current one |
| `image` | `{ urls: { "400": string, "800": string, "1600": string }, alt_text: string \| null }` \| null | The product's current first photo (lowest `sort_order`, then `id`); `null` without one |

**`OrderAddress`.** Which parts are hidden, and from whom: data-model.md §Hidden personal data.

| Field | Type | Content |
|---|---|---|
| `recipient_name` | string | |
| `city` | string | |
| `country` | string | ISO-2 |
| `line1`, `postal_code` | string \| null | `null` only when hidden |
| `line2`, `state`, `phone` | string \| null | `null` when not given or hidden |

**`OrderHistoryEntry`**: one change of one status. It names the kind of actor, never the person;
the admin's entries also carry the person ([admin.md](admin.md) §Orders).

| Field | Type | Content |
|---|---|---|
| `id` | integer | |
| `save_id` | integer | The same for the entries that one change wrote: the lowest `id` among them (data-model.md §OrderStatusChange) |
| `axis` | `status` \| `payment_status` \| `fulfillment_status` | Which status changed |
| `from` | string \| null | A value of that status; `null` when the order was placed |
| `to` | string | A value of that status |
| `actor_type` | `customer` \| `vendor` \| `admin` \| `system` \| `stripe` | |
| `reason` | string \| null | `SESSION_EXPIRED`, `ASYNC_PAYMENT_FAILED`, `CUSTOMER_ABANDONED`, `STORE_SUSPENDED`, `CUSTOMER_CANCELLED`, `VENDOR_CANCELLED`, `ADMIN_CANCELLED`, `AMOUNT_MISMATCH` or `ORDER_NOT_PAYABLE` |
| `at` | string | |

### The shopper's answers

**`OrderStore`**

| Field | Type | Content |
|---|---|---|
| `id` | integer | |
| `slug`, `name` | string | |
| `theme` | object | As on `StoreCard` ([public.md](public.md)); `{}` without one |
| `logo` | `{ urls: { "128": string, "512": string } }` \| null | As on `StoreCard`; `null` without a logo |
| `is_available` | boolean | Whether the store can sell now: `Store::canSell()`, `true` only for an active store. The shopper is never told why it is `false`: no status and no reason is sent |

**`OrderSummary`**, one row of the list: the fields of **The order**, and

| Field | Type | Content |
|---|---|---|
| `store` | `OrderStore` | |
| `grand_total_cents` | integer | |
| `items` | `OrderItem[]` | All of them, in the order of the lines |
| `reserved_until` | string \| null | As on `OrderDetail` |
| `checkout_url` | string \| null | As on `OrderDetail` |

**`OrderDetail`** (also the answer of abandoning and cancelling): the fields of **The order** and of
**One order in full**, and

| Field | Type | Content |
|---|---|---|
| `store` | `OrderStore` | |
| `reserved_until` | string \| null | When the time to pay ends or ended. It stays after the order is paid or over, so show it only while `status` is `pending_payment` |
| `checkout_url` | string \| null | The order's own payment page while it can still be paid: `pending_payment`, with a page, and `reserved_until` in the future. Otherwise `null` |

Order lookups use the order `number` and are scoped to the authenticated user; another user's
number returns `404 NOT_FOUND`. Neither answer carries the platform's fee, the seller's share, a
person's name from the history or a Stripe id. For the demo logins the address is partly hidden
(data-model.md §Hidden personal data).

### Order list

The signed-in user's own orders, whatever their status. An empty parameter counts as not sent.

| Parameter | Values | Default |
|---|---|---|
| `group` | `waiting`, `on_the_way`, `delivered`, `closed` | none: every order |
| `q` | text, at most 100 characters once trimmed | none: no search |
| `page` | integer ≥ 1 | `1` |
| `per_page` | integer 1 to 50 | `20` |

Any other value answers `422 VALIDATION_FAILED` on that field.

**Groups.** Every order is in exactly one.

| `group` | Orders |
|---|---|
| `waiting` | `status` `pending_payment` |
| `on_the_way` | `confirmed`, and not yet `delivered` |
| `delivered` | `confirmed` and `delivered` |
| `closed` | `expired` or `cancelled`, whatever their payment |

**Order.** Newest first: `created_at`, then `id`, highest first.

**Search.** `q` matches any part of the order number, of the store's name or of a product name saved
with the order, ignoring case. `%`, `_` and `\` are ordinary characters.

**Answer.** `{ data: OrderSummary[], links, meta }`, the usual paginator. A page past the last one
has an empty `data`. It also has:

| Field | Type | Content |
|---|---|---|
| `meta.counts` | `{ all, waiting, on_the_way, delivered, closed }` (integers) | The orders that match `q`, by group, and `all` their sum. `group`, `page` and `per_page` don't change them |
| `meta.orders_count` | integer | All of the user's orders, whatever `q` and `group` |
| `meta.stores_count` | integer | The different stores among them |

The number of queries doesn't grow with the number of orders.

### Cancelling a paid order

The same for the three who can ask (US-ORD-03); each route records its own reason.

| Route | Reason | Answer |
|---|---|---|
| `POST /api/orders/{number}/cancel` | `CUSTOMER_CANCELLED` | `200 OrderDetail` |
| `POST /api/vendor/orders/{number}/cancel` | `VENDOR_CANCELLED` | `200 VendorOrder` |
| `POST /api/admin/orders/{number}/cancel` | `ADMIN_CANCELLED` | `200 AdminOrder` |

No body is read. Only an order that is `confirmed`, `paid` and `unfulfilled` can be cancelled. In one
transaction it becomes `cancelled` and `refund_pending`, its items go back into stock once and the
store's share is taken back (data-model.md §Cancelling a paid order). After the commit the full
refund is queued and the store's public pages are refreshed. The coupon stays used, and no email is
sent yet. The answer is the order as it is then, so it still says `refund_pending`.

**Asking twice.** An order already cancelled with the reason of the route that asks answers `200`
with the order as it is now, and nothing changes; two admins count as the same side. In every other
case that isn't allowed the answer is `409 ORDER_NOT_CANCELLABLE`: another side cancelled it, it was
cancelled for a wrong amount, it isn't paid (abandon it instead), it expired, or delivery has
started.

A refused request changes nothing. Besides `409`:

| Error | When |
|---|---|
| `401 UNAUTHENTICATED`, `429 TOO_MANY_REQUESTS` | No valid token; the default limit |
| `404 NOT_FOUND` | No such order: an unknown number, another shopper's (shopper's route) or another store's (seller's route) |
| `403 FORBIDDEN` | The seller's route by a user without a store; the admin's route by anyone who isn't a platform admin |
| `403 STORE_NOT_WRITABLE` | The seller of a suspended store. Checked before the order, so also on a repeat. The customer and the admin can still cancel |
| `403 DEMO_READ_ONLY` | The demo admin, before the order is looked up. The demo customer and the demo seller can cancel |
