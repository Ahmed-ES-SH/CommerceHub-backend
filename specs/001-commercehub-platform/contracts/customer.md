# Customer API (authentication and any logged-in user)

## Auth (called only by Next.js route handlers; throttle `auth`)

| Method & path | Request | Response | Errors | IDs |
|---|---|---|---|---|
| `POST /api/auth/register` | `{ name, email, password, password_confirmation }` | `201 { data: { token, expires_at, user: Me } }` — the BFF stores `token` in the httpOnly cookie and **never forwards it to the browser** | `422` | US-AUTH-01 |
| `POST /api/auth/login` | `{ email, password }` | `200` same shape | `422 VALIDATION_FAILED` (generic "credentials invalid") | US-AUTH-01 |
| `POST /api/auth/logout` | — | `204`; current token deleted | `401` | US-AUTH-01 AC2 |
| `GET /api/me` | — | `Me` | `401` | US-AUTH-02 |
| `PATCH /api/me` | `{ name?, email?, password?, password_confirmation?, current_password? }` (`current_password` required for a new email or password) | `Me`. All fields save or none. A new email is unconfirmed and gets a code; a new password deletes the user's other tokens; both delete an open reset link | `422` by field, `403 DEMO_RESTRICTED` for email/password on demo users | US-AUTH-05, US-DEMO-03 |
| `POST /api/auth/forgot-password` (P1) | `{ email }` | always `202 { data: { status: "accepted" } }`; sends a link only when an account exists and is not a demo account | `422` invalid email only | US-AUTH-04 |
| `POST /api/auth/reset-password` (P1) | `{ email, token, password, password_confirmation }` | `204`; deletes all tokens of the user | `422` on `password`; `422` on `token` for a link that is expired, used or wrong, with the same answer for unknown and demo addresses | US-AUTH-04 |
| `POST /api/auth/email/code` (P1) | — (logged in) | `202 { data: { status: "accepted" } }`; sends a new 6-digit code, or nothing to a confirmed address or a demo user. Also sent after registration and an email change | `401`, `429` | US-AUTH-01 AC6 |
| `POST /api/auth/email/confirm` (P1) | `{ code }` (logged in) | `Me` | `422 CODE_INVALID` wrong code, `422 CODE_EXPIRED` old, used up (5 wrong tries) or none | US-AUTH-01 AC6 |

`Me` = `{ id, name, email, email_verified_at, is_platform_admin, is_demo, demo_role, store: { id, slug, name,
status, can_sell, rejection_reason, status_reason } | null }`. `status_reason` is why the store is rejected or
suspended, otherwise `null` (see [vendor.md](vendor.md)).

Account emails are written in the request's `Accept-Language` (`ar` or `en`, otherwise `en`) and link
to `FRONTEND_URL`.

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
| `GET /api/checkout/{storeSlug}/quote?coupon=` | — | `{ store, items, totals: { subtotal_cents, discount_cents, shipping_cents, tax_cents, grand_total_cents }, coupon: { code, applied, below_free_shipping_notice } \| null }` | `404 STORE_UNAVAILABLE`, `422 CART_EMPTY`, `422 COUPON_*`, `429` | US-CHK-01 AC5 |
| `POST /api/checkout/{storeSlug}` | `{ shipping_address: { recipient_name, line1, line2?, city, state?, postal_code, country (ISO-2), phone? }, coupon_code? }` | `201` (new) or `200` (reused) `{ data: { order_id, number, checkout_url, reserved_until, reused: bool } }` | `404 STORE_UNAVAILABLE`, `422 CART_EMPTY`, `422 INSUFFICIENT_STOCK` (`details.variant_ids`), `422 COUPON_*`, `409 ORDER_ALREADY_PAID` (`details.order_number`), `429`, `502 PAYMENT_PROVIDER_UNAVAILABLE` | US-CHK-01, US-CHK-02, FR-CO-1..3 |
| `GET /api/orders/{number}/status` | — | `{ number, status, payment_status, fulfillment_status }` (return page polls this; never confirms anything) | `404` (other user's order) | US-CHK-03 AC1 |
| `POST /api/orders/{number}/abandon` | — | `200 OrderDetail` (`expired`) | `404` (other user's order), `409 ORDER_ALREADY_PAID` (`details.order_number`), `409 ILLEGAL_TRANSITION`, `429`, `502 PAYMENT_PROVIDER_UNAVAILABLE` | US-CHK-04 AC2 |
| `GET /api/orders` (P1) | `?page=` | `OrderSummary[]` newest first across stores | — | US-ORD-04 |
| `GET /api/orders/{number}` | — | `OrderDetail` | `404` | US-ORD-04 |
| `POST /api/orders/{number}/cancel` (P1) | — | `200 OrderDetail` (`cancelled` / `refund_pending`) | `409 ORDER_NOT_CANCELLABLE` | US-ORD-03 |

The quote's `items` are cart lines as in [public.md](public.md) §Cart preview, with `product_slug` and
`compare_at_price_cents`; its `store` is `{ id, slug, name, can_sell }`, without `theme`. Its totals
price the whole saved quantity, also when less is available, so its `subtotal_cents` can be higher
than the cart's.

Starting a checkout:

- **Reuse:** the shopper's pending order for that store is returned (`200`, `reused: true`) while the
  cart and the grand total are still the same and 5 minutes of its time are left. Otherwise its
  payment page is closed, the order expires and a new one is made (`201`).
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

`OrderSummary` = `{ number, store: { slug, name }, created_at, grand_total_cents, status,
payment_status, fulfillment_status }`. `OrderDetail` adds:

| Field | Content |
|---|---|
| `store` | Also `id` and `theme`: `{ id, slug, name, theme }` |
| `subtotal_cents`, `discount_cents`, `shipping_cents`, `tax_cents` | With `grand_total_cents`, all the totals |
| `coupon_code` | The code, or `null` |
| `items[]` | `{ variant_id, product_name, product_slug, variant_label, sku, unit_price_cents, quantity, line_total_cents, image }`. Names, SKU and prices are copies made at checkout. `product_slug` and `image` (`{ urls }`, or `null` without a photo) are the product's current ones |
| `shipping_address` | `{ recipient_name, line1, line2, city, state, postal_code, country, phone }`; a part that was not given is `null` |
| `history[]` | `{ axis, from, to, actor_type, reason, at }`, oldest first |
| `reserved_until` | When the time to pay ends, or `null` |
| `checkout_url` | The payment page while the order can still be paid: `pending_payment`, with a page, and `reserved_until` in the future. Otherwise `null` |

For the demo logins, `recipient_name` is hidden (`O••• K•••`), and of the rest of the address only
`city` and `country` are sent; the other parts are `null` (data-model.md §Hidden personal data).

Order lookups use the order `number` and are scoped to the authenticated user; another user's
number returns `404`.
