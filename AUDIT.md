# Backend audit: phases 1–3

**Date:** 2026-12-10
**Scope:** `backend/` after Phase 1 (Setup), Phase 2 (Foundational) and Phase 3 (US2: open a store, get approved, get paid): `app/`, `routes/`, `bootstrap/`, `config/`, `database/migrations/`, `tests/`.
**Passes run:** `/code-review` (high), `/clean-code-guard` (review mode), `/test-guard`, plus a manual security pass (see the note on `/security-review` below).
**Test suite:** `docker compose exec api php artisan test --compact` → **451 passed (946 assertions)**. On the Windows host the suite fails because the host PHP has no `pdo_pgsql` driver and can't reach the `postgres` hostname, so run it in the container.

> `/security-review` did not run: it needs a git repository, and neither `backend/` nor `CommerceHub/` is one. The security section below comes from a manual pass over the same code. Run `git init` (or work from the real clone) and re-run `/security-review` to get the tool's own report.

## Verdict

The code is in good shape. Layering is clean, every state change goes through one action with a lock and a history row, tenant isolation is enforced twice (bound store plus policy), and the tests cover the risky parts against a real PostgreSQL database. **No over-engineering problem** was found. Phase 2 built the inventory actions, `TransitionOrder`, `StripeGateway` and `ImageProcessor::storeProductImage` ahead of their callers, but `tasks.md` schedules them for phases 4–7, so they are not speculative. The one real YAGNI item is a leftover from the dropped Stripe Connect work (CC-1).

Fix before Phase 4: **CR-1, CR-2, CR-3** and **TG-1**. The rest can be picked up as you go.

> **Update 2026-12-10:** CR-1, CR-2, CR-3 (SEC-1) and TG-1 are **fixed**, each with a regression test. The full suite passes in the container: 457 tests, 958 assertions. Details are under each item. The image memory budget (CR-3) is set: 256M and 12 MP.

| Area | Must fix | Should fix | Nice to have |
|---|---|---|---|
| Correctness (code review) | 3 | 3 | — |
| Security | 1 (shared with CR-3) | 3 | 3 |
| Clean code / YAGNI | — | 3 | 3 |
| Tests | 1 | 4 | 3 |

---

## 1. Correctness (`/code-review`)

### CR-1 — Stripe event can be stored and then never processed · **Must fix**
`app/Http/Controllers/Api/Webhooks/StripeWebhookController.php:32`
The controller inserts the event first (`RecordPaymentEvent`) and then dispatches `ProcessPaymentEvent`. If the Redis push fails (`QUEUE_CONNECTION=redis`) or the process dies between those two steps, Stripe sees a 500 and retries. On the retry `insertOrIgnore` returns 0, `handle()` returns `null` and nothing is dispatched. The event sits with `outcome = null` forever. Today that is harmless because `webhook_handlers` is empty, but once checkout handlers are registered a `checkout.session.completed` can be lost and the order stays `pending_payment`.
**Fix:** on a duplicate, load the existing row and re-dispatch it when `outcome IS NULL`. Alternatively, add a scheduled sweep that re-queues unprocessed events older than a few minutes. Add a test that a duplicate delivery of an unprocessed event queues it again.
**✅ Fixed.** `RecordPaymentEvent::handle()` now always returns the stored row, and the controller queues it whenever its `outcome` is still null. Because a redelivery can now queue a second job for the same event, `ProcessPaymentEvent` locks the event row inside its transaction and checks the outcome again before running the handler, so the handler runs at most once. Tests: `WebhookIngestTest` (an unprocessed event is re-queued on redelivery; a processed one is not) and `ProcessPaymentEventTest` (a duplicate job holding a stale model does not run the handler).

### CR-2 — `AdjustStock` changes stock outside a transaction · **Must fix**
`app/Domain/Inventory/Actions/AdjustStock.php:37`
Reserve, Commit, Release and Restock wrap `StockLedger` in `DB::transaction`. `AdjustStock` calls `StockLedger::apply()` directly, which runs an `UPDATE product_variants` and then an `INSERT inventory_movements` in autocommit mode. If the insert fails (a constraint, the FK on `actor_id`, a dropped connection), `on_hand` stays changed and no movement row exists. That breaks the FR-026 rule that every stock change is recorded.
**Fix:** `DB::transaction(fn () => $this->stockLedger->apply($move))`. Add a test that a failing movement insert leaves `on_hand` unchanged.
**✅ Fixed** as suggested. Test: `InventoryActionsTest` › "leaves on_hand unchanged when the movement row cannot be written".

### CR-3 — No pixel limit before decoding an image · **Must fix (also a security issue)**
`app/Support/ImageProcessor.php:110`
`decode()` checks the byte size and the MIME type, then hands the bytes to GD or Imagick. A 1–2 MB PNG can declare 20 000 × 20 000 pixels and make the worker allocate gigabytes, so any vendor can crash workers by uploading a logo, and later product images.
**Fix:** run `getimagesizefromstring($bytes)` first and reject anything above a set limit (for example 6000 px per side or 40 MP) with the same 422 validation error.
**✅ Fixed.** `ImageProcessor` now reads the declared dimensions before decoding and rejects anything over `config('commerce.image.max_pixels')` with a 422. Test: `ImageProcessorTest` › "accepts an image at the pixel limit and rejects one just over it".
**✅ Memory budget decided (2026-12-10).** GD needs about 14 MB per source megapixel, and a 12 MP phone photo ran out of memory at the old 128M. `memory_limit` is now **256M** for the api, queue and scheduler containers (`docker/php/commercehub.ini`, copied in by the Dockerfile), and `max_pixels` is **12 MP**. Measured: a 12 MP image peaks at 206 MB. **Deployment:** set `memory_limit = 256M` on every production PHP worker too, or lower `max_pixels` to match.

### CR-4 — Slug race returns 500 · Should fix
`app/Domain/Stores/Actions/CreateStore.php:46`
`unique:stores,slug` validates before the insert, and the catch block only maps `stores_owner_id_key`. Two users who register the same slug at the same moment cause a `stores_slug_key` violation, which surfaces as a 500.
**Fix:** also map `stores_slug_key` to a 422 `VALIDATION_FAILED` on `slug`.

### CR-5 — Some errors leave the unified error format · Should fix
`app/Support/ApiErrorResponse.php:52`
Only validation errors, 401, 403, 404 and 429 are mapped. A 405, 413, 419, 500 or 503, and any uncaught exception, fall back to Laravel's `{message}` body without a `code`, plus a stack trace while `APP_DEBUG=true`. The BFF's error-code switch then has nothing to match.
**Fix:** map the remaining HTTP statuses and add a generic fallback code. Add that code to `contracts/README.md` first, as the `ErrorCode` docblock requires.

### CR-6 — The revalidation debounce can drop a needed revalidation · Should fix
`app/Support/Jobs/RevalidateStorefront.php:37`
`ShouldBeUnique` takes its lock when the job is dispatched, before `afterCommit` delays the push, and holds it until the job finishes. After a rollback the lock blocks the target for 10 s with no job queued. A change committed while a job is running is dropped, so the storefront stays stale until the next change.
**Fix:** use `ShouldBeUniqueUntilProcessing` so the lock is released when the job starts.

---

## 2. Security (manual pass)

| ID | Severity | Where | Issue | Fix |
|---|---|---|---|---|
| SEC-1 | High · ✅ fixed | `ImageProcessor.php:110` | Decompression bomb, see **CR-3** | Pixel limit before decode |
| SEC-2 | Medium | `LoginRequest.php:34` | Login timing reveals registered emails: an unknown email skips bcrypt and answers in ~2 ms, a known one in ~100 ms, though both get the same message | Run `Hash::check` against a dummy hash when the user is missing |
| SEC-3 | Medium | `AppServiceProvider.php:58`, `routes/api.php:26` | Login is throttled only per IP (10/min). With IPs taken from the BFF, an attacker with many IPs can brute-force one account | Add a second limit keyed on the normalized email (for example 5/min per email) to the `auth` limiter |
| SEC-4 | Medium | `TrustBffClient.php:32` | If `BFF_SHARED_SECRET` is missing in production, every shopper shares the BFF's IP, so the whole site gets 10 logins/min (self-inflicted DoS), and it fails silently | Fail at boot in production when the secret is empty, or log a critical warning |
| SEC-5 | Low | `config/sanctum.php:53` | Global `expiration` is `null`. Tokens from `IssueApiToken` expire after 7 days, but a token created anywhere else (demo or sandbox flows later) would never expire | Set `expiration` to `10080` as a backstop |
| SEC-6 | Low | `RegisterRequest.php:20` | `Password::defaults()` is never configured, so the only rule is min 8 | Call `Password::defaults(fn () => Password::min(10)->uncompromised())` (or the policy you choose) in `AppServiceProvider::boot()` |
| SEC-7 | Low | `RaiseAdminAlert.php:37` | Alert `context` is stored without going through `SecretRedactor` (the message is redacted). Constitution V says alerts never carry secrets | Redact the encoded context too |

**Checked and fine:** vendor routes never take a store id (the store is bound from the user), and admin routes are guarded by middleware plus a policy, so no IDOR. The ledger test proves cross-store isolation. Webhooks are verified with signature and timestamp tolerance, and live-mode events are rejected. Stripe errors are never shown to clients. Uploads are type-checked by content and re-encoded, which strips EXIF/GPS. Queries are parameterized. `UpdateStoreDetails` whitelists `name`/`description` even though `Store`'s `$fillable` is broad. Scramble docs are off in production. `.env` is git-ignored. Make sure `APP_DEBUG=false` in every deployed environment, because CR-5 leaks traces otherwise.

---

## 3. Clean code and over-engineering (`/clean-code-guard`)

**Verdict: no over-engineering.** Actions are small and single-purpose, comments explain *why* and cite spec IDs, no catch-all handler swallows errors (`UpdateStoreLogo` catches `Throwable` only to clean up, then rethrows), and the one interface (`PaymentEventHandler`) backs a registry that Phase 6/7 fill.

### Should fix
- **CC-1 — Dead Stripe Connect leftover.** `app/Domain/Stores/Policies/StorePolicy.php:31` `startStripeOnboarding()` has no caller: T084 was dropped on 2026-12-09 along with Connect. **Fix:** delete it and its row in `tests/Unit/Policies/StorePolicyTest.php`.
- **CC-2 — The "store's public face changed" rule is written four times.** The pair `dispatch(RevalidateStorefront::forStore($store)); dispatch(RevalidateStorefront::forPlatformHome());` appears in `ChangeStoreStatus.php:138`, `RemoveStoreLogo.php:36`, `UpdateStoreLogo.php:49` and `UpdateStoreDetails.php:22`. Product and page changes in Phase 4/12 would add more copies. **Fix:** add one `RevalidateStorefront::dispatchForStoreChange(Store $store)` and call it from all four.
- **CC-3 — Duplicated pagination contract.** `LedgerIndexRequest` and `PayoutIndexRequest` both repeat `DEFAULT_PER_PAGE = 20`, the `page`/`per_page` rules and `perPage()`. Every list endpoint in Phase 4+ will need the same. **Fix:** move it into a shared trait (for example `App\Http\Requests\Concerns\PaginatesIndex`) before the next list endpoint copies it again.

### Nice to have
- **CC-4 — `User::isVendor()` is unused** (`User.php:107`) and would lazy-load `store`. Delete it, or use it in `EnsureVendor`.
- **CC-5 — `RecordPaymentEvent::createdAt()`** (`RecordPaymentEvent.php:57`) is a one-line wrapper around `Carbon::createFromTimestamp()`. Inline it.
- **CC-6 — `ChangeStoreStatus::handle()` takes 5 parameters.** Orders use an `OrderTransition` DTO for the same job. Leave it as is unless Phase 8 (suspension) adds more arguments, then add a `StoreTransition` DTO.

**Built ahead of callers, but planned (not findings):** the inventory actions, `TransitionOrder`, `StripeGateway`'s checkout, expire and refund methods, `ImageProcessor::storeProductImage`, `Money`, and the rate limiters `checkout`, `search`, `cart-preview`, `availability` and `newsletter`. All are scheduled in `tasks.md` for phases 4–7. If any is still unused after Phase 7, remove it.

---

## 4. Tests (`/test-guard`)

The suite is strong. It runs against real PostgreSQL (triggers and CHECKs are tested in `tests/Database`), mocks only at boundaries (Stripe at its HTTP client, `Http::fake`, `Queue::fake`, `Storage::fake`, `Log::spy`), uses datasets for state machines, and has a query-count test and a cross-tenant test. Most of the 451 tests are dataset rows of `SchemaParityTest` and the transition matrices. Those protect the schema-v6 contract and are **not** bloat.

### Must fix
- **TG-1 — A window test that can't fail.** `tests/Feature/Stores/ResubmitStoreTest.php`, `it('does not count attempts older than the window')` seeds **one** attempt 25 h ago against a limit of **3**. It still passes if the `created_at >= windowStart` filter is deleted. **Fix:** seed **3** attempts just outside the window (24 h + 1 min) and assert the resubmit is allowed. Add the boundary pair: 2 attempts inside the window are allowed, and 3 are blocked (the 3-blocked case exists already).
**✅ Fixed.** The test is now a dataset: "two attempts inside the window" and "three attempts just outside the window" are allowed. The existing test still covers three inside being blocked.

### Should fix
- **TG-2 — Boilerplate tests.** Delete `tests/Unit/ExampleTest.php` (`true is true`) and `tests/Feature/ExampleTest.php` (GET `/` returns 200 on Laravel's welcome view), plus the unused `toBeOne` expectation in `tests/Pest.php`.
- **TG-3 — The same middleware check is copied across files.** "Suspended store mutation → 403 `STORE_NOT_WRITABLE`" is tested in `RoleMiddlewareTest`, `ResubmitStoreTest`, `StoreLogoTest` and `VendorStoreTest`. "User without a store → 403" is tested in `RoleMiddlewareTest`, `StoreLogoTest`, `VendorStoreTest` and `VendorBalanceTest`. The only extra bug the copies catch is a route left out of the vendor group. **Fix:** keep the middleware tests and replace the copies with one dataset test over every vendor mutation route (`PATCH store`, `POST/DELETE store/logo`, `POST store/resubmit`). That catches a route escaping the group, and the dataset grows with Phase 4.
- **TG-4 — Duplicate scenario.** `ChangeStoreStatusTest`, `it('stores the trimmed rejection reason and writes one history row')`, repeats the `'rejection stamps review and reason'` dataset row of `it('writes the required review and submission columns')`, which already trims `'  decision  '`. Merge the history-row assertion into the dataset test and delete the duplicate.
- **TG-5 — Missing regression tests for the findings above:** a duplicate unprocessed webhook is re-queued (CR-1), a failing adjustment leaves `on_hand` unchanged (CR-2), an over-sized pixel count is rejected (CR-3), a slug race returns 422 (CR-4), and a 405 or 500 keeps the error shape (CR-5).

### Nice to have
- **TG-6 — Config-constant tests.** `ProcessPaymentEventTest` `'is queued with 5 tries and a backoff'` and `RevalidateStorefrontTest` `'is queued after commit with 3 tries'` assert attribute values against their literals. Keep the `afterCommit` assertion, which is behavior, and drop the tries/backoff checks.
- **TG-7 — Single-row dataset.** `StripeGatewayTest` `'rejects a bad signature'` has one dataset row. Add `'tampered payload'` and `'stale timestamp'` rows, or make it a plain test.
- **TG-8 — Redundant `count()` before `sole()`.** `CreateStoreTest` and `ResubmitStoreTest` assert `count() === 1` and then call `sole()`, which already fails on anything other than one row. Drop the `count()` lines.

---

## Suggested order

1. ~~CR-2, CR-3 / SEC-1, CR-1, TG-1, image memory budget~~ (done 2026-12-10).
2. TG-2, CC-1 (quick deletions).
3. Note: `pint --dirty` needs a git repository. Until the project is in one, run Pint on explicit paths.
4. CC-2 and CC-3 before Phase 4 adds more callers.
5. SEC-2 … SEC-7, CR-4 … CR-6 and the remaining nits.
