# Public API (no authentication)

Called by Next.js Server Components (ISR pages) and the BFF. Only sellable stores
(`Store::canSell()`) and `active` products appear; anything else returns `404 NOT_FOUND`
(or the store-unavailable shape below).

## Catalog and storefront

| Method & path | Purpose | Response `data` | Errors | IDs |
|---|---|---|---|---|
| `GET /api/home` | Platform home payload | `{ featured: ProductCard[] (≤12, by featured_at then id, newest first), stores: StoreCard[] (≤12), windows: { [storeSlug]: ProductCard[] (≤3, featured first by newest featured_at, then newest) }, street_open: string|null (first store slug) }` (`windows` is `{}` when there are no stores; an empty store maps to `[]`) | — | US-DISC-02 |
| `GET /api/stores?category=&page=` | Store directory, 24 a page (below) | `StoreCard[]`: `id, slug, name, description, logo (urls or null), initials, theme (object, `{}` when empty), product_count (publicly listed products)`, with `meta.all_total` | `422` badly written `category` | US-DISC-02 |
| `GET /api/stores/{slug}` | Store landing page | `{ store: StoreCard, page: { sections: published_sections, published_at } }` | `404 STORE_UNAVAILABLE` with `{ store: { slug, name } }` when suspended/unsellable (frontend shows "Store unavailable") | FR-SP-1, FR-ST-4 |
| `GET /api/stores/{slug}/page-data` | What the published page's sections show | `{ products, categories, photos }` (below) | `404 NOT_FOUND`, `404 STORE_UNAVAILABLE`, as `GET /api/stores/{slug}` | US-PAGE-01 |
| `GET /api/stores/{slug}/products` | Store product list, paginated, `?category=` | `ProductCard[]` | as above | US-DISC-03 |
| `GET /api/stores/{slug}/products/{productSlug}` | Product page (no stock) | `{ id, slug, name, description, category: { id, slug, name, name_ar } \| null, images: [{ id, urls, width, height, alt_text, sort_order }], variants: [{ id, sku, attributes (object), price_cents, compare_at_price_cents, position }], store: StoreCard }` | `404` | US-DISC-03 |
| `GET /api/categories` | Category tree (2 levels, active) | `[{ id, slug, name, name_ar, children: [{ id, slug, name, name_ar }] }]` | — | FR-CA-3 |
| `GET /api/search?q=&store=&sort=&page=` | Global search, 20 a page, throttle `search` (below) | `ProductCard[]` each with `store: { slug, name, theme }`, with `meta.all_total`, `meta.open_stores` and `meta.stores` | `422` (`q`, `store`, `sort`, `page`) | US-DISC-01, FR-I18N-5 |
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

**The store directory.** `category` is a category's web address, written as
`^[a-z0-9]+(?:-[a-z0-9]+)*$`. With it, the list holds only the open (sellable) stores that sell an
`active` product in that category or, for a root category, in one of its subcategories. An unknown
category gives an empty list; a badly written one answers `422 VALIDATION_FAILED`. An empty
`category` counts as not sent. Stores come by name, then `id`. `product_count` still counts all of a
store's listed products, whatever `category`. `page` starts at 1, and any other value counts as 1.

`meta` is the usual paginator's (`current_page`, `from`, `last_page`, `links`, `path`, `per_page`,
`to`, `total`), where `total` (integer) counts the filtered list, and `all_total` (integer) counts
every sellable store, whatever `category`.

**Search.**

| Parameter | Values | Default |
|---|---|---|
| `q` | text, 2 to 100 characters once trimmed | required |
| `store` | a store's web address, written as `^[a-z0-9]+(?:-[a-z0-9]+)*$` | none: every store |
| `sort` | `price_asc`, `price_desc` | none: the closest name first |
| `page` | integer ≥ 1 | `1` |

An empty `store` or `sort` counts as not sent. A missing `q`, and any other value, answers
`422 VALIDATION_FAILED` on that field. A `store` that is unknown or has no match gives an empty list.

- **Match.** `q` matches any part of the name of a publicly listed product. Both are compared after
  `normalize_search_text` (data-model.md §Product), so Arabic spellings that differ only in what it
  removes or maps find each other. Letter case is ignored, and `%`, `_` and `\` are ordinary
  characters.
- **Nothing left.** A `q` with fewer than 2 characters left after normalization (only diacritics, for
  example) answers `200` with an empty `data` and `meta.stores`, and `total` and `all_total` 0.
- **Order.** Without `sort`, the closest name comes first (trigram similarity of the normalized
  texts). `price_asc` and `price_desc` sort by the card's `price_from_cents`; products without one
  come last in both. Ties go by `id`, lowest first.

`meta` is the usual paginator's, as above, plus these (`total` is the paginator's own):

| `meta` field | Type | Holds |
|---|---|---|
| `total` | integer | The matches in the filtered list, over all its pages |
| `all_total` | integer | Every match, whatever `store` |
| `open_stores` | integer | Every sellable store, with a match or without |
| `stores` | `{ slug, name, theme (object), matches (integer) }[]` | Every store with a match, whatever `store`, not paginated: most matches first, ties by name, then `slug`. `[]` when nothing matches |

A page past the last one has an empty `data`.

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

A shopper joins one store's list. The seller exports it with an unsubscribe link for each person
([vendor.md](vendor.md) §Newsletter subscribers). CommerceHub never sends to subscribers.

| Method & path | Purpose | Request | Response | Errors | IDs |
|---|---|---|---|---|---|
| `POST /api/stores/{slug}/newsletter` | Sign up; throttle `newsletter`; a bearer token is optional | `{ email, consent: true, website }` | `202 { "data": { "status": "accepted" } }` | `404 NOT_FOUND`, `404 STORE_UNAVAILABLE`, `422` (`email`, `consent`), `429` | US-NEWS-01 |
| `GET /api/newsletter/unsubscribe?store=&email=&signature=` | What the unsubscribe page shows; changes nothing; throttle `unsubscribe-page` | — | `200 { data: { email, store: { name, card } \| null } }` | `403 FORBIDDEN`, `429` | US-NEWS-02 |
| `POST /api/newsletter/unsubscribe` | Unsubscribe; throttle `unsubscribe` | `{ store, email, signature }` | `200 { data: { status: "unsubscribed" } }` | `403 FORBIDDEN`, `429` | US-NEWS-02 |

**Signing up.**

- The `202` is the same for a new, a repeated and a returning address. Nothing changes for someone
  already on the list, `user_id` included; someone who unsubscribed and comes back gets a new date and
  the `user_id` of whoever signs up now (none for a guest).
- The checks run in this order: the form (`422`), then the store (`404`), then `website`.
- `email` is trimmed and lower-cased, must pass `email:rfc` and has at most 255 characters. One with a
  space, a line break or a control character answers `422` on `email`. Without `consent`, `422` on
  `consent`.
- `website` is a hidden field that only bots fill in, and it may be left out. When it is filled, the
  answer is the same `202` and nothing is saved. No value of it answers `422`.
- A valid bearer token sets `user_id`; the saved address is still the one typed. A token whose session
  has ended counts as a guest, never `401`.
- A store that can't sell answers `404 STORE_UNAVAILABLE`, as `GET /api/stores/{slug}`; an unknown one
  answers `404 NOT_FOUND`.

**The unsubscribe link.** `store` is the store's id, not its web address, because a deleted store frees
its address. `signature` is an HMAC with the app key over a fixed label, the store's id and the
lower-cased email. It never expires, and the keys in `APP_PREVIOUS_KEYS` are accepted too.

On both unsubscribe endpoints all three values are strings. A missing, wrong or badly formed one (a
list or a number, or an id such as `03`) answers `403 FORBIDDEN`, never `422`. No answer says whether
the address was on the list.

**What the page shows.** `email` is the address, lower-cased. `card` is the store's `StoreCard`, with `product_count`, or `null` when the
store can't sell; the answer doesn't say why it is closed. `store` is `null` when the store was deleted.

**Unsubscribing.** The three values go in the body, not in the address. The answer is the same `200`
for an unknown or already unsubscribed address and for a suspended or deleted store. Only this call
counts towards the `unsubscribe` limit: opening the page has its own.
