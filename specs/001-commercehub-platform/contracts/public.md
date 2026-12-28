# Public API (no authentication)

Called by Next.js Server Components (ISR pages) and the BFF. Only sellable stores
(`Store::canSell()`) and `active` products appear; anything else returns `404 NOT_FOUND`
(or the store-unavailable shape below).

## Catalog and storefront

| Method & path | Purpose | Response `data` | Errors | IDs |
|---|---|---|---|---|
| `GET /api/home` | Platform home payload | `{ featured: ProductCard[] (≤12, by featured_at then id, newest first), stores: StoreCard[] (≤12), windows: { [storeSlug]: ProductCard[] (≤3, featured first by newest featured_at, then newest) }, street_open: string|null (first store slug) }` (`windows` is `{}` when there are no stores; an empty store maps to `[]`) | — | US-DISC-02 |
| `GET /api/stores` | Store directory, paginated | `StoreCard[]`: `id, slug, name, description, logo (urls or null), initials, theme (object, `{}` when empty), product_count (publicly listed products)` | — | US-DISC-02 |
| `GET /api/stores/{slug}` | Store landing page | `{ store: StoreCard, page: { sections: published_sections, published_at } }` | `404 STORE_UNAVAILABLE` with `{ store: { slug, name } }` when suspended/unsellable (frontend shows "Store unavailable") | FR-SP-1, FR-ST-4 |
| `GET /api/stores/{slug}/page-data` | What the published page's sections show | `{ products, categories, photos }` (below) | `404 NOT_FOUND`, `404 STORE_UNAVAILABLE`, as `GET /api/stores/{slug}` | US-PAGE-01 |
| `GET /api/stores/{slug}/products` | Store product list, paginated, `?category=` | `ProductCard[]` | as above | US-DISC-03 |
| `GET /api/stores/{slug}/products/{productSlug}` | Product page (no stock) | `{ id, slug, name, description, category: { id, slug, name, name_ar } \| null, images: [{ id, urls, width, height, alt_text, sort_order }], variants: [{ id, sku, attributes (object), price_cents, compare_at_price_cents, position }], store: StoreCard }` | `404` | US-DISC-03 |
| `GET /api/categories` | Category tree (2 levels, active) | `[{ id, slug, name, name_ar, children: [{ id, slug, name, name_ar }] }]` | — | FR-CA-3 |
| `GET /api/search?q=&page=` | Global search, `q` ≥ 2 chars, throttle `search` | `ProductCard[]` each with `store: { slug, name, theme }` | `422` short query | US-DISC-01 |
| `GET /api/variants/availability?ids=1,2,3` | Live stock (≤ 50 ids), throttle `availability` | `[{ variant_id, available, purchasable }]` (`available = on_hand − reserved`; `purchasable` false if archived or store unsellable) | `422` | NFR-PERF-2 |

`ProductCard` = `{ id, slug, name, price_from_cents, compare_at_from_cents,
image ({ urls, width, height, alt_text } | null), store: { slug, name, theme (object) },
default_variant_id (int|null), has_options (bool) }`. `default_variant_id` is the first
purchasable variant (active with stock available, lowest `position` then id), or `null` when there
is none. `has_options` is true when the product has more than one non-archived variant. Prices
exclude tax; the frontend shows "excl. tax".

`published_sections` in `GET /api/stores/{slug}` is in the stored form (data-model.md §StorePage):
texts trimmed, an empty optional field left out of `props`, `show_filter` always present and ids as
integers.

**`page-data`.** `products`, `categories` and `photos` have the shapes and the order of the `goods` of
`GET /api/vendor/page` ([vendor.md](vendor.md) §The goods), with two differences: only the picks of
the published page count, and `photos` holds only the photos that the published page uses. A photo
shows as long as it exists, so such a photo is sent, with its `product_id`, also when its product
isn't `active`. Its `product_name` is then `null`: shoppers don't learn the name of a hidden product.
The store itself and checkout don't need these goods, so they aren't part of `GET /api/stores/{slug}`.

Known limit: a store's page gets at most its newest 200 active products, plus the picked ones.

## Cart preview (guest)

| Method & path | Purpose | Request | Response | IDs |
|---|---|---|---|---|
| `POST /api/cart/preview` | Price and group a guest cart; throttle `cart-preview` | `{ items: [{ variant_id, quantity }] }` (≤ 50 lines, quantity 1–10) | `CartGroups` (below) | US-CART-01 |

```json
{
  "data": {
    "stores": [
      {
        "store": { "id": 1, "slug": "acme", "name": "Acme", "can_sell": true, "theme": {} },
        "items": [
          { "variant_id": 10, "product_name": "Hoodie", "product_slug": "hoodie",
            "variant_label": "Red / M", "quantity": 2, "unit_price_cents": 2500,
            "compare_at_price_cents": 3000, "available": 8, "image": { "urls": {} } }
        ],
        "subtotal_cents": 5000
      }
    ],
    "adjustments": [
      { "variant_id": 11, "product_name": "Mug", "type": "removed_unavailable", "from": 1, "to": 0 }
    ],
    "item_count": 2
  }
}
```

Unknown or archived variants appear only in `adjustments` (`removed_unavailable`); groups for
stores that cannot sell are returned with `can_sell: false` so the cart page can show
"store unavailable".

- `compare_at_price_cents` is `null` when the variant has no compare-at price. `theme` is an object,
  `{}` when empty, as in `StoreCard`.
- `subtotal_cents` counts only the units the shopper could buy now: a sold-out line adds 0, and a
  line of 5 with 3 available adds 3. `quantity` and `item_count` still count every unit in the cart.
- `adjustments[].product_name` is the name while the product is `active`, also for an archived
  variant of it. Otherwise it is `null` (draft or archived product, unknown variant): this endpoint
  is public and must not reveal unpublished products.

## Newsletter (P1)

| Method & path | Purpose | Request | Response | Errors | IDs |
|---|---|---|---|---|---|
| `POST /api/stores/{slug}/newsletter` | Subscribe; throttle `newsletter`; optional auth sets `user_id` | `{ email, consent: true, website: "" }` (`website` = honeypot) | Always `202 { "data": { "status": "accepted" } }` (also for duplicates and honeypot hits) | `404 STORE_UNAVAILABLE`, `422` (consent/email) | US-NEWS-01 |
| `GET /api/newsletter/unsubscribe?store=&email=&signature=` | Validate signed link for the confirmation page | — | `200 { data: { store: { name } \| null, email } }`; also for a suspended store, and `store: null` for a deleted one. Throttle `unsubscribe` | `403 FORBIDDEN` invalid signature | US-NEWS-02 |
| `POST /api/newsletter/unsubscribe?store=&email=&signature=` | Unsubscribe | — | `200 { data: { status: "unsubscribed" } }` (also for unknown/already unsubscribed, and for a suspended or deleted store) | `403` invalid signature | US-NEWS-02 |
