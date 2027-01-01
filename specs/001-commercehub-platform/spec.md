# Feature Specification: CommerceHub Multi-Store Platform

**Feature Branch**: `001-commercehub-platform`

**Created**: 2026-12-09

**Status**: Draft

**Input**: User description: "CommerceHub as described in docs/CommerceHub-PRD.md, suited to the app vision in the PRD"

**Source documents**: `docs/CommerceHub-PRD.md` (what and why), `docs/CommerceHub-Project-Spec-v3.md`
(detailed rules; its §12 Connect parts are superseded by FR-010), `docs/CommerceHub-schema-v6.sql`
(data model). Story and requirement IDs from the PRD (`US-*`, `FR-*`, `NFR-*`) are kept in brackets
so tests and tasks can trace back to them.

**Priority mapping**: spec P1 = PRD P0 (MVP), spec P2 = PRD P1, spec P3 = PRD P2.

## Product Vision

CommerceHub is a multi-store marketplace in the style of a hosted shop platform. Any registered user
can open one store with its own branded storefront and seller dashboard. Shoppers use one account to
buy from any store, but every cart and every order belongs to exactly one store. A platform operator
approves stores, curates the home page and watches payment problems. Every payment goes to the
platform's single account: the platform keeps a 5% commission, and the seller's share is credited to
the store's balance, which an admin pays out and records.

The product is also a portfolio piece. A reviewer must be able to try every role in minutes and see
that the hard parts hold: no overselling, no duplicate charges, no cross-store data leaks, and paid
customers are never left without an order or a refund.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Shop across stores and pay for one store's cart (Priority: P1)

Mona searches the whole platform, sees which store sells each product, and adds items from several
stores to her cart as a guest. The cart page groups items by store, each with its own subtotal and
checkout button. When she checks out one store, she logs in, her guest cart is merged into her
account (with every change explained), she enters a shipping address, sees a total computed by the
platform, and pays. She returns to a page that confirms the order only once payment is really
received. Only that store's items leave her cart.
[US-CART-01..03, US-CHK-01..03, US-AUTH-01..03]

**Why this priority**: This is the core value for shoppers and the main demo journey. Without it
nothing is sold.

**Independent Test**: With one sellable demo store and stock, a guest adds items from two stores,
logs in, checks out one store with a test card and sees a confirmed order while the other store's
items stay in the cart.

**Acceptance Scenarios**:

1. **Given** a guest with items from Store A and Store B, **When** she opens the cart, **Then** she
   sees two groups, each with its own subtotal and checkout action, and a header badge counting all
   items.
2. **Given** a guest cart and an account cart both containing the same variant, **When** she logs in,
   **Then** quantities are summed, capped at available stock and at 10 per variant, unavailable items
   are dropped, and each adjustment is shown to her.
3. **Given** a logged-in shopper at checkout, **When** she submits an address (and optionally a coupon),
   **Then** the platform computes subtotal, discount, shipping, tax and total itself; prices sent by
   the shopper's device are never used.
4. **Given** a checkout in progress, **When** she clicks "pay" twice or opens checkout in two tabs with
   the same cart, **Then** exactly one pending order exists and both tabs reach the same payment page.
5. **Given** she changed her cart after starting checkout, **When** she checks out again, **Then** the
   old pending order ends and a new one is created for the new cart.
6. **Given** stock for a variant is lower than her quantity, **When** she checks out, **Then** checkout
   fails with an "insufficient stock" message and nothing is held.
7. **Given** payment completed at the provider, **When** confirmation arrives, **Then** the order is
   confirmed and paid, stock is committed, and only that store's ordered items leave her cart; a
   repeated confirmation changes nothing.
8. **Given** she returns from the payment page before confirmation arrives, **When** the page loads,
   **Then** it shows a waiting state and never confirms the order by itself.
9. **Given** a login redirect target that is not a relative path on the platform, **When** login
   completes, **Then** she lands on the home page instead.

---

### User Story 2 - Open a store, get approved and get paid (Priority: P1)

Karim registers, creates a store and sees a "pending review" banner. If an admin rejects it, he sees
the reason, edits the store and resubmits. Once approved, his store can sell. Shoppers pay the
platform; each paid order adds his share (total minus the platform fee) to his balance, which becomes
available after a hold period and is paid out by an admin. He uploads a logo so the store looks like
his. [US-STORE-01, US-STORE-03, US-STORE-05, US-STORE-06]

**Why this priority**: Without sellers there are no products. This is the vendor half of the core
journey.

**Independent Test**: A new user creates a store, an admin rejects then approves it, and the store
appears in the directory only after approval; its balance panel shows zero pending and available.

**Acceptance Scenarios**:

1. **Given** a user without a store, **When** he creates one, **Then** it is pending, its submission
   time is recorded, and a status history entry records the change by the vendor.
2. **Given** a user who already owns a store, **When** he tries to create another, **Then** he gets a
   validation error.
3. **Given** a rejected store, **When** the vendor opens the dashboard, **Then** he sees the latest
   rejection reason and can edit and resubmit; resubmitting returns the store to pending.
4. **Given** a vendor who resubmitted 3 times in 24 hours, **When** he resubmits again, **Then** he is
   told to wait (too many requests).
5. **Given** an approved store, **When** a shopper's payment confirms an order, **Then** the vendor's
   pending balance grows by the order total minus the platform fee, that amount becomes available
   after the hold period, a refund takes it back, and an admin payout can never exceed the available
   balance. A refund after that share was paid out takes the available balance below zero; later
   sales net it off, and no payout is possible until it is positive again.
6. **Given** a vendor uploads a logo that is the wrong type, over 2 MB or a disguised file, **When** he
   submits, **Then** it is rejected; a valid logo is shown in two sizes, and a store with no logo shows
   its initials.

---

### User Story 3 - Manage products, variants and stock (Priority: P1)

Karim adds products with options (size, color), each combination a variant with its own SKU, price
and stock. He uploads product images, adjusts stock with a recorded reason, and archives products
that have past orders instead of deleting them. Products sit in one platform-wide sub-category (second level).
[US-CAT-01..04]

**Why this priority**: A store needs a catalog before it can sell.

**Independent Test**: A vendor creates a product with three variants and images, adjusts stock, and
archives a variant; the product page and carts reflect the changes and past orders are unchanged.

**Acceptance Scenarios**:

1. **Given** a new product, **When** it is saved, **Then** it has at least one variant; a simple
   product has exactly one variant with no options.
2. **Given** two variants with the same option combination, or a SKU already used in the store,
   **When** saved, **Then** the save is rejected.
3. **Given** a compare-at price not greater than the price, **When** saved, **Then** it is rejected;
   prices are whole cents and never negative.
4. **Given** an image over 4 MB, of the wrong type, or with a spoofed extension, **When** uploaded,
   **Then** it is rejected; a valid image is stored in three sizes with location data removed.
5. **Given** a stock adjustment, **When** saved, **Then** an inventory movement records it.
6. **Given** a product referenced by past orders, **When** the vendor deletes it, **Then** it is
   refused and he can only archive it; archiving leaves its variants as they are, and the archived
   product disappears from public pages and from carts on the next refresh.
7. **Given** an admin managing categories, **When** she creates a third nesting level, **Then** it is
   rejected; vendors cannot create categories.

---

### User Story 4 - Discover products and browse branded storefronts (Priority: P1)

Shoppers land on a platform home page with a hero, featured products and a directory of stores. A
global search covers every sellable store and shows the store name on each result. Each store has a
public landing page built from sections and a standard product page. Pages load fast, but stock is
always live and checkout always charges the current price.
[US-DISC-01..03, US-PAGE-01 render]

**Why this priority**: Shoppers must find products before they can buy them.

**Independent Test**: Search for "hoodie" returns results from two stores with store names; a
suspended or non-sellable store's products do not appear; a price change shows on the product page
within a minute and is the price charged at checkout.

**Acceptance Scenarios**:

1. **Given** products in several stores, **When** a shopper searches, **Then** results include only
   active products from sellable stores, and each result shows its store name.
2. **Given** the home page, **When** it loads, **Then** the directory lists sellable stores with logo
   (or initials) and description, and featured shows only approved featured products, newest first.
3. **Given** a store landing page and product page, **When** a vendor changes a price, **Then** the
   pages update within 60 seconds, and checkout always charges the current price even if a page was
   briefly stale.
4. **Given** any product page, **When** it loads, **Then** stock availability is fetched live, and
   prices show an "excl. tax" label.

---

### User Story 5 - Orders end cleanly and late payments are refunded (Priority: P1)

Every unpaid order ends as "expired" and frees its stock and coupon: when the payment session times
out (31 minutes), when payment fails, when the shopper abandons it, or when the store is suspended.
If a payment arrives after the order already expired, or for the wrong amount, the shopper is
refunded automatically and the admin is alerted. Vendors move paid orders through fulfillment.
[US-CHK-04, US-CHK-05, US-ORD-01, US-ORD-02]

**Why this priority**: Money and stock correctness is the project's central promise; a paid shopper
must never be stranded.

**Independent Test**: Let a pending order time out and confirm stock and coupon are released; then
deliver a payment for that expired order and confirm a full refund and one admin alert, even when the
payment notice is delivered three times.

**Acceptance Scenarios**:

1. **Given** a pending order, **When** its payment session expires, payment fails, the shopper
   abandons it, or the store is suspended, **Then** the order becomes expired with the matching
   reason, its stock is released once and its coupon can be used again.
2. **Given** an order whose payment already succeeded, **When** the shopper tries to abandon it,
   **Then** she is told it is already paid and the payment wins.
3. **Given** an expired order, **When** a payment for it arrives, **Then** the order stays expired, the
   payment is refunded in full, and one admin alert is raised.
4. **Given** a pending order, **When** a payment arrives with the wrong amount, **Then** the order is
   cancelled for amount mismatch, stock is released, the payment is refunded, and one alert is raised.
5. **Given** a shopper whose first order expired and who used the same coupon on a second order,
   **When** the first order's late payment arrives, **Then** the second order is untouched and the
   first payment is refunded.
6. **Given** a confirmed order, **When** the vendor updates fulfillment, **Then** it moves only
   forward through processing, shipped, delivered, and each step records who and when.
7. **Given** vendor B, **When** he opens an order or product of vendor A, **Then** he gets "not found",
   never "forbidden".
8. **Given** an admin, **When** she opens any order, **Then** she sees its full timeline including the
   payment event that caused each change.

---

### User Story 6 - Platform admin keeps control (Priority: P1)

Sara reviews pending stores oldest first and approves or rejects them with a reason. She can suspend
a store without hurting customers who already paid, and reactivate it. An alerts inbox shows payment
problems (failed refunds, automatic refunds, failed payment notifications) with one alert per problem,
and she resolves each with an optional note.
[US-STORE-02, US-STORE-04, US-ALERT-01]

**Why this priority**: The platform cannot operate safely without review, suspension and visibility
of money problems.

**Independent Test**: An admin approves one store, rejects another with a reason, suspends a store
with a pending and a paid order, and resolves an alert; each outcome is visible to the affected users.

**Acceptance Scenarios**:

1. **Given** pending stores, **When** the admin opens the queue, **Then** they are listed oldest
   submission first.
2. **Given** a pending store, **When** the admin rejects it without a reason, **Then** the action is
   refused; with a reason, the store becomes rejected and exactly one history entry is written.
3. **Given** a rejected store, **When** anyone tries to make it active directly, **Then** the change is
   refused.
4. **Given** an active store with a pending order and a paid unfulfilled order, **When** the admin
   suspends it, **Then** the storefront shows "Store unavailable", its products leave search, featured
   and the directory, the pending order expires, carts are kept but checkout is blocked, and the paid
   order can still be fulfilled by the vendor, or cancelled by the shopper or an admin.
5. **Given** a suspended vendor, **When** he uses the dashboard, **Then** everything is read-only except
   fulfillment updates on existing orders.
6. **Given** the same payment problem reported several times, **When** alerts are raised, **Then** only
   one open alert exists for that problem and order; alert text never contains secrets or card data.
7. **Given** an open alert, **When** the admin resolves it with a note, **Then** it stays in the inbox
   history as resolved and the open count in the navigation drops.
8. **Given** a store that its vendor changed after the admin opened it, **When** the admin approves or
   rejects it, **Then** the action is refused and nothing changes until she reads the new version.

---

### User Story 7 - Reviewer tries every role safely (Priority: P1)

A recruiter or engineer opens the login page, sees credentials for a demo shopper, demo vendor and
demo admin, and tries each in minutes. The demo admin sees every button, but every change is refused
with a clear message and a persistent banner. The demo store can take a test-card payment. Everything
resets to seed data every night.
[US-DEMO-01..03]

**Why this priority**: The project's audience is reviewers; if the demo is hard to try or easy to
break, the portfolio fails.

**Independent Test**: Log in as each demo role, complete a purchase as the demo shopper, attempt a
mutation as the demo admin, and confirm the next morning that data is back to seed.

**Acceptance Scenarios**:

1. **Given** the login page, **When** it loads, **Then** it lists exactly one account per demo role.
2. **Given** the demo admin, **When** she performs any change, **Then** it is refused as "not allowed in
   the demo environment", a toast explains it and a banner stays visible.
3. **Given** the demo vendor or shopper, **When** they try to change email or password, open or
   delete a store, add or remove the logo or product photos, or request featuring, **Then** the action
   is refused; everything else works.
4. **Given** the nightly reset, **When** it runs, **Then** open payment pages are closed first, the
   demo data is restored in one step without pausing background work, and public pages refresh.
5. **Given** the demo admin or demo vendor, **When** they open users, stores, orders, alerts or
   subscribers, **Then** names, emails and addresses of real people are hidden, and people from the
   seed data stay visible.

---

### User Story 8 - Build and publish a branded landing page (Priority: P2)

Karim builds his landing page from ready-made sections (Hero, Featured Products, All Products,
Categories Grid, Banner, Text + Image, FAQ, Newsletter CTA). He adds, removes, reorders and edits sections in a draft,
previews it, and publishes. He sets a primary color and font. There is no way to enter custom HTML.
[US-PAGE-01 builder, US-PAGE-02]

**Why this priority**: Branding is a key differentiator, but a default page is enough to sell.

**Independent Test**: Edit a draft, confirm the public page is unchanged, publish, and confirm only
this store's pages update.

**Acceptance Scenarios**:

1. **Given** a draft edit, **When** saved, **Then** only the draft changes; the public page is unchanged
   until publish.
2. **Given** publish, **When** it completes, **Then** the public page shows the draft and only this
   store's pages refresh.
3. **Given** section content that breaks the section's rules (for example a missing required field),
   **When** saved by any means, **Then** the platform rejects it, not only the form.
4. **Given** text containing markup, **When** rendered, **Then** it appears as plain text.
5. **Given** a theme color not in `#RRGGBB` form or a font not on the allowed list, **When** saved,
   **Then** it is rejected.

---

### User Story 9 - Cancel a paid order with a full refund (Priority: P2)

A shopper, the vendor or an admin can cancel a paid order that has not started fulfillment; a
suspended vendor cannot. The order is cancelled, stock returns once, the seller's share is taken back,
and a full refund (including the platform's commission) is issued. If the refund fails, an admin is
alerted. The coupon used is not restored.
[US-ORD-03]

**Why this priority**: Important for trust, but the MVP survives with the automatic-refund path alone.

**Independent Test**: Cancel a paid unfulfilled order as each role and confirm refund, restock and
history reason; confirm a shipped order cannot be cancelled.

**Acceptance Scenarios**:

1. **Given** a paid, unfulfilled order, **When** an allowed role cancels it, **Then** it is cancelled,
   refund pending, stock restored exactly once, the seller's share debited from the store's ledger
   exactly once, and the history records the role-specific reason.
2. **Given** an order already in processing, **When** anyone tries to cancel, **Then** it is refused.
3. **Given** the refund succeeds or fails at the provider, **When** the result arrives, **Then** the
   order shows refunded, or refund failed with an admin alert; the ledger does not change again.
4. **Given** a suspended store, **When** its vendor tries to cancel, **Then** it is refused; the shopper
   and an admin can still cancel.

---

### User Story 10 - Store coupons (Priority: P2)

Karim creates fixed-amount or percentage coupons for his store with optional minimum subtotal, date
window, usage limit and active flag. A shopper can use a coupon once; if her order expires unpaid she
can use it again. The checkout explains when a coupon drops the order below free shipping.
[US-CPN-01, US-CPN-02, US-CHK-01 AC5]

**Why this priority**: Valuable for sellers, not required to sell.

**Independent Test**: Create a coupon with usage limit 1, have two shoppers race to use it, and
confirm only one succeeds; let one order expire and confirm the coupon is usable again.

**Acceptance Scenarios**:

1. **Given** a coupon code entered in any case, **When** saved, **Then** it is stored upper-case and
   must be unique in that store.
2. **Given** a coupon from Store A, **When** used at Store B's checkout, **Then** it never applies.
3. **Given** a shopper with a paid or cancelled order using a coupon, **When** she uses it again,
   **Then** it is refused. Her own unpaid order in that store doesn't count when she checks out there
   again.
4. **Given** a usage limit, **When** many shoppers use it at once, **Then** uses never exceed the limit.

---

### User Story 11 - Featured products on the home page (Priority: P2)

Vendors nominate products for the platform home page. Admins approve or reject nominations, feature
products directly and remove featured ones. Only a product on sale (active, in an active store) can
be nominated, approved or featured. A store's own "Featured Products" landing section is separate and
chosen freely.
[US-FEAT-01]

**Why this priority**: Improves discovery; the home page works without it.

**Independent Test**: Nominate a product, approve it as admin, and see it on the home page within a
minute; reject another and confirm it never appears.

**Acceptance Scenarios**:

1. **Given** a nominated product, **When** the admin approves it, **Then** it appears in home featured;
   rejected or nominated products never appear.
2. **Given** an approval, a direct featuring or a removal, **When** saved, **Then** the home featured
   section refreshes; a rejection changes no public page and refreshes nothing.
3. **Given** a product that is not on sale, **When** its vendor nominates it or an admin approves or
   features it, **Then** it is refused.

---

### User Story 12 - Order history, stats and emails (Priority: P2)

Shoppers see their orders across all stores, newest first, with store name, order number
(`CH-000123`), totals and all three statuses. Vendors see revenue, orders by status, best sellers and
low stock. Admins see sales volume, top stores and commission earned, labelled as gross. Emails go out
for order confirmation, a completed or delayed refund, and store approval/rejection.
[US-ORD-04, US-STAT-01, US-STAT-02, US-STORE-02 AC4]

**Why this priority**: Expected polish, not needed for the first sale.

**Independent Test**: After two orders in two stores, the shopper's history lists both; the vendor's
and admin's stats reflect them; a confirmation email is received.

**Acceptance Scenarios**:

1. **Given** orders in several stores, **When** the shopper opens history, **Then** all are listed
   newest first with store name, number, totals and the three statuses.
2. **Given** cancelled orders, **When** the admin views sales volume and commission, **Then** both
   leave them out whatever their refund status, and commission is labelled gross (before payment fees).
3. **Given** a cancelled order, **When** its refund succeeds or fails, **Then** the shopper gets one
   email: refunded, or delayed.

---

### User Story 13 - Store newsletter signup (Priority: P2, scope open)

A shopper subscribes to a store's newsletter from its landing page with a consent checkbox and can
unsubscribe from a signed link. The vendor lists and exports his own subscribers. CommerceHub never
sends newsletters itself.
[US-NEWS-01..03]

**Why this priority**: First P2 item to cut (PRD R3); scope is still an open question (PRD OQ-1).

**Independent Test**: Subscribe, subscribe again with the same email, unsubscribe via the link, and
export the list as the vendor; another vendor cannot see the list.

**Acceptance Scenarios**:

1. **Given** a new, duplicate or returning email, **When** submitted, **Then** the response is always
   the same "accepted" message, so no one can learn whether an email is subscribed.
2. **Given** an unsubscribe link with a tampered signature, **When** opened, **Then** it is rejected.
3. **Given** a vendor export, **When** downloaded, **Then** it contains only his active subscribers with
   an unsubscribe link per row.
4. **Given** a suspended or deleted store, **When** a subscriber opens her unsubscribe link, **Then**
   unsubscribing still succeeds.

---

### Edge Cases

- Twenty shoppers race for the last 5 units of a variant: exactly 5 orders succeed, never more.
- One shopper starts checkout for the same store from two devices at once: exactly one pending order.
- The payment provider is unreachable when checkout starts: stock and coupon are released, the order
  ends expired, and the shopper sees a "payment provider unavailable" message.
- The same payment notification is delivered many times or out of order: state changes at most once;
  notifications that no longer match the order's state are recorded as ignored, not retried forever.
- A payment notification fails processing after all retries: an admin alert is raised.
- A live (real-money) payment event reaches the test platform: it is rejected.
- A store is suspended while a shopper is on its checkout page: checkout is refused with
  "store unavailable"; her cart is kept.
- A variant in the cart is archived or its store stops being sellable: it is dropped on the next cart
  refresh or merge and the change is explained.
- A guest cart contains more than 10 of a variant, or more than available stock: capped on merge.
- A coupon pushes the order below the free-shipping threshold: shipping is added and the checkout says
  why.
- A refund fails at the provider: the order shows refund failed and one admin alert is raised.
- An order is cancelled after its seller share was paid out: the store's available balance goes
  negative, the vendor sees an amount owed, and payouts are refused until later sales cover it.
- A vendor replaces a logo or image: old files are removed only after the change is saved.
- A shopper or vendor tries to use another store's IDs in any request: "not found".

## Requirements *(mandatory)*

### Functional Requirements

**Accounts and roles**

- **FR-001**: Users MUST be able to register, log in and log out; the session credential MUST never be
  readable by page scripts, and logout MUST invalidate it on the server. Sessions expire after 7 days.
  [FR-ID-1, US-AUTH-01]
- **FR-002**: One account MUST act as shopper always, as vendor when it owns a store, and as admin when
  granted; a user without a role MUST be refused and redirected away. [FR-ID-2, US-AUTH-02]
- **FR-003**: Post-login redirects MUST accept only relative platform paths. [US-AUTH-03, NFR-SEC-8]
- **FR-004**: Email verification MUST NOT be required to purchase or sell. The platform MUST email a
  6-digit code (valid 15 minutes) after registration and after an email change, so that the address
  can be confirmed. [US-AUTH-01, PRD OQ-26]
- **FR-046**: Users MUST be able to reset a forgotten password through an emailed single-use link valid
  for 30 minutes; the response MUST NOT reveal whether an account exists. Demo accounts get no link.
  [US-AUTH-04, FR-ID-4] (P2)
- **FR-047**: Changing the email or password MUST require the current password. A new email works at
  once and counts as unconfirmed. A password change MUST end every other session, and a reset every
  session. [US-AUTH-05, FR-ID-4] (P2; the endpoint ships with P1 for the demo restrictions)

**Stores**

- **FR-005**: A user MUST be able to own at most one store; new stores start pending. The name has at
  most 20 characters, the description is required, and the slug MUST NOT change after creation.
  [FR-ST-1, PRD OQ-25]
- **FR-006**: Store status changes (pending, active, rejected, suspended) MUST follow only the allowed
  transitions, each recorded with actor, time and reason in one step. Rejection and suspension require
  a reason. Approval and rejection MUST be refused when the store changed after the admin read it.
  [FR-ST-2, PRD OQ-25]
- **FR-007**: A store MUST be sellable only when it is active; this single rule MUST govern search,
  storefront, cart, checkout and newsletter. [FR-ST-3]
- **FR-008**: Suspension MUST hide the store from discovery, show "Store unavailable", expire pending
  orders, block checkout, keep carts, and keep paid orders fulfillable by the vendor and cancellable by
  the shopper or an admin, not by the vendor. The store can still be paid out. [FR-ST-4]
- **FR-009**: Vendors MUST be able to upload a store logo (max 2 MB, content-verified, metadata
  stripped, two sizes); stores without a logo show initials. [FR-ST-5]
- **FR-048**: Vendors MUST be able to delete their store only when it has no orders, payouts or ledger
  entries. [US-STORE-08, FR-ST-7] (P2)
- **FR-010**: Every payment MUST go to the platform's single payment account. Each store MUST have a
  balance kept as an append-only ledger: a sale credit (order total minus platform fee) when payment
  confirms an order, available after a configurable hold period; a refund debit that reverses it when
  the paid order is cancelled, in the same step and whatever the refund's result; a payout debit when
  an admin records a payout, which MUST NOT exceed the available balance. No order is credited or
  debited twice. A refund debit MUST become available at the later of the cancellation time and its
  credit's available time. The available balance MAY go negative when a refund debit reverses a
  credit that was already paid out; later credits net it off, and no payout is possible while it is
  zero or negative. Vendors see pending and available balance (a negative one as an amount owed) and
  their ledger, with each payout's reference and note; admins record and list payouts. [FR-ST-6, owner
  decisions 2026-12-09, 2026-12-10 (PRD OQ-15) and 2026-12-12 (PRD OQ-21)]
- **FR-011**: Resubmission of a rejected store MUST be limited to 3 per 24 hours.

**Catalog and discovery**

- **FR-012**: Vendors MUST be able to create, edit and archive products and variants; products with
  order history MUST NOT be deletable. A product has at most 3 kinds of options and 50 variants, and
  can go on sale without an image. [FR-CA-1, PRD OQ-28]
- **FR-013**: Product images MUST be content-verified, max 4 MB, metadata stripped, stored in three
  sizes under random names, at most 8 per product. [FR-CA-2, PRD OQ-28]
- **FR-014**: Admins MUST manage platform-wide categories with at most two levels; every product MUST
  belong to an active second-level category. Unused categories can be deleted, used ones only hidden.
  [FR-CA-3]
- **FR-015**: Global search MUST cover all sellable stores and show the store name per result; stock
  availability MUST be served live. [FR-CA-4]
- **FR-016**: Public store and product pages MUST refresh within 60 seconds of a vendor change, and a
  change in one store MUST refresh only that store's pages. [NFR-PERF-1..6, NFR-TEN-5]

**Landing pages**

- **FR-017**: Each store MUST have a published landing page rendered from sections. A new store starts
  with a Hero and an All Products section. [FR-SP-1, PRD OQ-27]
- **FR-018**: Vendors MUST be able to edit a draft, reorder sections, preview and publish; section
  content MUST be validated per section type (eight types) by the platform; custom HTML/CSS MUST be
  impossible. [FR-SP-2] (P2)
- **FR-019**: Vendors MUST be able to set a primary color and a font from an allowed list. [FR-SP-3] (P2)

**Cart and checkout**

- **FR-020**: Guests MUST be able to hold a cart that stores only items and quantities; prices and
  availability MUST always come from the platform. [FR-CT-1]
- **FR-021**: On login the guest cart MUST merge into the account cart with the rules in Story 1 and
  report every adjustment. [FR-CT-1]
- **FR-022**: Checkout MUST cover one store at a time and compute all amounts on the platform with
  rounding once per order; order amounts, items and addresses MUST be snapshotted. [FR-CO-1, NFR-SEC-1]
- **FR-023**: A shopper MUST have at most one pending order per store; an unchanged cart reuses the
  existing payment page, a changed cart replaces the old order. [FR-CO-2]
- **FR-024**: Stock MUST be reserved when the order is created and nothing reserved if any item is
  short; calls to the payment provider MUST happen after that step and failures MUST release
  everything. [FR-CO-3, FR-IN-1]
- **FR-025**: The cart MUST be cleared only after payment, and only for the ordered store's variants.
  [FR-CT-2]

**Inventory, payments and orders**

- **FR-026**: Reserve, release, commit and restock MUST each happen exactly once per order and variant,
  every movement recorded; reserved stock MUST never exceed stock on hand. [FR-IN-1, NFR-DATA-1..2]
- **FR-027**: The payment session's 31-minute expiry MUST be the primary trigger for releasing unpaid
  stock; any local safety net MUST end the provider session first. (The provider's minimum is 30
  minutes, measured when it receives the request, so exactly 30 could be refused.) [FR-IN-2]
- **FR-028**: Only verified payment notifications MUST change payment state; each notification MUST be
  processed at most once and its outcome recorded; live-mode events MUST be rejected. [FR-PA-1]
- **FR-029**: Orders MUST track three separate statuses (order, payment, fulfillment) with only allowed
  transitions, each recorded with actor and reason. [FR-OR-1]
- **FR-030**: Every unpaid ending MUST result in an expired order with stock and coupon released.
  [FR-OR-2]
- **FR-031**: Vendors MUST be able to move fulfillment forward on confirmed orders only. [FR-OR-3]
- **FR-032**: Late payments and amount mismatches MUST be refunded automatically in full, including the
  platform commission. [FR-OR-5, FR-PA-2]
- **FR-033**: Paid, unfulfilled orders MUST be cancellable by shopper, vendor (unless the store is
  suspended) or admin with a full refund, exactly-once restock and exactly one refund debit; the
  coupon is not restored. A failed refund stays failed: the admin repays the shopper outside the
  platform and resolves the alert. [FR-OR-4, PRD OQ-21, OQ-22] (P2)
- **FR-034**: Each payment MUST go to the platform's single account, which keeps a 5% platform
  commission; the seller's share (order total minus the commission) MUST be credited to the store's
  ledger (FR-010). A full refund MUST return the whole amount to the shopper, commission included. The
  seller's share is debited from the ledger when the order is cancelled. [E3]

**Coupons, featured, newsletter, alerts, reporting, email**

- **FR-035**: Vendors MUST be able to create per-store coupons usable once per shopper, released only
  when an order expires; the shopper's own unpaid order in that store doesn't count as a use when she
  checks out there again. Validity times are stored in UTC; the vendor's browser sends the end of the
  chosen last day. [FR-CP-1, PRD OQ-30] (P2)
- **FR-036**: Vendors MUST be able to nominate products for home featured; admins approve, reject or
  feature directly. [FR-CA-5] (P2)
- **FR-037**: Shoppers MUST be able to subscribe and unsubscribe from a store newsletter; vendors list
  and export only their own subscribers; the platform never sends newsletters. Unsubscribing MUST also
  work for suspended and deleted stores. [FR-NL-1, PRD OQ-31] (P2)
- **FR-038**: The platform MUST keep a deduplicated admin alert inbox for refund failures, automatic
  refunds and failed payment notifications, raised only after the triggering change is saved, and
  resolvable with a note. [FR-AL-1]
- **FR-039**: The platform MUST provide vendor stats and platform stats with gross commission. Sales
  volume (with shipping and tax), revenue and commission MUST leave out cancelled orders, whatever
  their refund status. [FR-RE-1, PRD OQ-32] (P2)
- **FR-040**: The platform MUST email order confirmation, a completed refund, a failed (delayed) refund
  and store approval/rejection. A cancelled order sends one refund email, not two. Suspension and
  reactivation send none. In production nothing is sent to demo accounts or seeded people.
  [FR-EM-1, PRD OQ-33] (P2)

**Isolation, security and demo**

- **FR-041**: A vendor's store MUST always be determined from the logged-in user, never from request
  input; any access to another store's data MUST answer "not found". [NFR-TEN-1..4]
- **FR-042**: Login, cart preview, availability, checkout, store registration and resubmission, search
  and newsletter MUST be rate-limited. [NFR-SEC-9]
- **FR-043**: Errors MUST use one consistent format with stable codes (for example
  `INSUFFICIENT_STOCK`, `STORE_UNAVAILABLE`, `ORDER_ALREADY_PAID`, `PAYMENT_PROVIDER_UNAVAILABLE`,
  `DEMO_READ_ONLY`). [FR-API-1]
- **FR-044**: The platform MUST provide one demo account per role, a read-only demo admin, restrictions
  for demo vendor and shopper, and a nightly reset. [FR-ID-3, FR-DM-1]
- **FR-049**: Responses to the demo admin and the demo vendor MUST hide names, emails and addresses of
  real people (search and the subscriber export included). Seeded people stay visible. All three demo
  logins, the demo customer included, MUST see only a hidden name, the city and the country on orders
  placed with a demo login.
  [US-DEMO-02 AC2, FR-DM-2, PRD OQ-23]
- **FR-045**: Every blocked action MUST explain itself to the user (demo notice, suspended banner, merge
  adjustments, store unavailable, coupon below free shipping).

### Key Entities

- **User**: one platform account; may own one store; may be a platform admin; may be a demo account.
- **Store**: a seller's shop with slug, status, logo, description and theme; has a status history
  and a balance.
- **Vendor Ledger Entry / Vendor Payout**: a store's money movements (sale credit, refund debit, payout
  debit) with the time each becomes available; a payout is an admin's record of money paid to the
  vendor outside the platform.
- **Store Page**: a store's landing page with draft and published section lists.
- **Category**: platform-wide, at most two levels.
- **Product / Variant**: a product in one store and one category; variants carry options, SKU, price,
  compare-at price, stock on hand and reserved stock; can be archived; may be nominated for featured.
- **Product Image**: processed image of a product in fixed sizes.
- **Inventory Movement**: a recorded reserve, release, commit, restock or adjustment.
- **Cart Item**: a shopper's quantity of one variant, belonging to one store.
- **Order / Order Item**: one store's order with snapshot amounts, address and items; three statuses
  and a status history with actor and reason; at most one pending per shopper per store.
- **Payment Event**: a received payment notification, processed at most once, with its outcome.
- **Coupon / Coupon Use**: per-store discount and its per-shopper uses.
- **Admin Alert**: a payment problem needing attention, one open per type and order.
- **Newsletter Subscriber**: an email subscribed to one store with consent.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: A first-time reviewer completes a demo purchase in under 3 minutes and reaches each role
  from the login page in under 30 seconds.
- **SC-002**: When 20 shoppers race for 5 units, exactly 5 orders succeed on every run.
- **SC-003**: When one shopper starts checkout for one store concurrently, exactly 1 pending order
  exists on every run.
- **SC-004**: Repeated payment notifications change order state 0 times after the first.
- **SC-005**: 0 paid orders are left neither confirmed nor refunding.
- **SC-006**: 100% of unpaid orders end expired with stock and coupon released.
- **SC-007**: 0 cross-store reads or writes succeed in isolation tests across products, orders, coupons,
  subscribers and alerts.
- **SC-008**: Every charged amount equals the total shown at checkout.
- **SC-009**: A vendor's published change appears on the public page within 60 seconds.
- **SC-010**: Every business rule in spec §20.1–§20.2 and every acceptance scenario above has at least
  one automated check.
- **SC-011**: The nightly demo reset succeeds every night over a 2-week observation, and the public demo
  is up at least 99% of each month.
- **SC-012**: A new vendor goes from registration to first sale (after approval) without contacting
  anyone.
- **SC-013**: For every store, pending plus available balance equals sale credits minus refund debits
  minus payouts, and no payout ever exceeds the available balance at the time it is recorded.

## Assumptions

- The screen decisions of 2026-12-12 (PRD OQ-21 to OQ-35) are applied in this spec.
- Defaults from PRD §12 apply until confirmed: newsletter collects emails only with single opt-in and
  is P2 (OQ-1..3); store status history and the admin alert inbox are P1 (OQ-4, OQ-5); logo limits are
  2 MB and two sizes (OQ-6); admins see newsletter counts only (OQ-8); rate limits as in OQ-9.
- The refund capability ships with P1 because the automatic-refund path needs it; only the cancel
  buttons are P2 (OQ-14).
- Payments run in test mode only, through one platform Stripe account; there is no split payment
  or connected seller account (owner decision 2026-12-09: CommerceHub is a portfolio project, so
  vendor payouts are recorded, not sent; this closes OQ-10).
- USD only, prices in whole cents, prices shown excluding tax until checkout.
- No guest checkout, no cross-store cart checkout, no order splitting, no staff accounts, no custom
  domains, no per-store tax or shipping, no partial refunds, no delayed payment methods, no reviews or
  messaging (PRD §2.4).
- Store pages live under a path on the platform domain; no subdomains.
- Supported browsers: latest two versions of Chrome, Firefox, Safari and Edge, down to 360 px wide.
- Core flows aim for WCAG 2.1 AA.
- P3 items (ephemeral sandbox store, sales trend charts, per-variant images, saved addresses, advanced
  filters, email to admins on alerts) are out of scope for this spec.
- This spec covers the whole platform; `/speckit-plan` is expected to split it into delivery phases
  (PRD §4.4) and per-module tasks.
