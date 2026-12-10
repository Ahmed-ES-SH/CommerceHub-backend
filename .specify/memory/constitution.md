<!--
Sync Impact Report
- Version change: template (unversioned) → 1.0.0
- Modified principles: all template placeholders replaced (first ratification)
  - [PRINCIPLE_1_NAME] → I. Mandatory Quality Gates (clean-code-guard + test-guard)
  - [PRINCIPLE_2_NAME] → II. Clean, Conventional Laravel Code
  - [PRINCIPLE_3_NAME] → III. Risk-Driven Testing (NON-NEGOTIABLE)
  - [PRINCIPLE_4_NAME] → IV. Invariants Live in One Place
  - [PRINCIPLE_5_NAME] → V. Maintainable by Design
  - Added: VI. Spec and Schema Traceability
- Added sections: Engineering Constraints; Development Workflow & Quality Gates
- Removed sections: none
- Templates requiring updates: none modified by this command (templates read the constitution
  at runtime). ⚠ Review .specify/templates/plan-template.md "Constitution Check" when the next
  plan is generated, so its gates list Principles I–VI.
- Follow-up TODOs:
  - Resolved: `clean-code-guard` and `test-guard` are both installed in ~/.claude/skills
    (source: github.com/amElnagdy/guard-skills).
  - PRD OQ-13 (repo layout and DB engine) is still open; this constitution governs `backend/`
    and assumes PostgreSQL 15+ per spec and schema v5.
-->

# CommerceHub Backend Constitution

## Core Principles

### I. Mandatory Quality Gates (clean-code-guard + test-guard)

Every work session that creates or changes code MUST run both review skills before the work is
presented, committed or landed:

- **clean-code-guard** MUST review every changed production file (application code, migrations,
  config, routes) in the session's diff.
- **test-guard** MUST review every new or changed test file (`tests/**`, `*Test.php`) in the
  session's diff. When tests are written in the session, test-guard SHOULD also be loaded before
  writing so its rules are applied up front.
- Every violation reported by either guard MUST be fixed, or explicitly waived in the session
  summary with a one-line reason. Silent skips are not allowed.
- This applies equally to Claude Code (L0) and to diffs produced by delegated agents (L1–L4):
  the orchestrator runs both guards on the delegated diff during review, never trusting the
  agent's own report.
- Sessions that change only documentation or spec-kit artifacts are exempt.

Rationale: AI-generated code and tests drift toward bloat, duplication and implementation-detail
assertions. Two fixed gates make quality a step in every session, not a judgment call.

### II. Clean, Conventional Laravel Code

- Code MUST follow the Laravel Boost guidelines in `CLAUDE.md` and the conventions of sibling
  files. New classes are created with `php artisan make:* --no-interaction`.
- Every method MUST declare parameter and return types; constructor property promotion is used;
  control structures always use braces; array shapes are documented in PHPDoc.
- Names MUST describe intent (`isRegisteredForDiscounts`, not `discount()`); abbreviations and
  generic names (`data`, `handle2`, `Helper`) are not allowed for domain logic.
- Business rules live in single-purpose Actions/Services, Form Requests, Policies and Eloquent
  API Resources. Controllers only coordinate: validate, authorize, call one action, return a
  resource. No business logic in controllers, routes, Blade or migrations.
- `vendor/bin/pint --dirty --format agent` MUST pass before any change is landed.
- No dead code, commented-out code, or speculative abstraction (YAGNI). An abstraction is added
  only when a second real caller exists.

Rationale: a portfolio project is judged by readers; predictable structure and names make the
hard parts (payments, inventory, isolation) easy to find and review.

### III. Risk-Driven Testing (NON-NEGOTIABLE)

- All tests use Pest, created with `php artisan make:test --pest`. Feature tests are the default;
  unit tests are for pure logic (for example the totals calculation in spec §8.3).
- Every user-story acceptance criterion (`US-*` AC) and every rule in spec §20.1–§20.2 MUST have
  at least one test that fails if the rule is broken. Tests reference the ID in their name or
  `describe` block.
- High-risk code (money, auth/session, tenant isolation, inventory, the order state machine,
  webhooks, refunds) MUST be test-first: the failing test exists before the implementation.
- Tenant isolation MUST be proven by IDOR tests (vendor A vs vendor B returns `404`) for every
  vendor-scoped resource; concurrency guarantees (no oversell, one pending order) MUST be proven by
  the concurrency script, not asserted by reasoning.
- Tests mock only real system boundaries (Stripe, R2, mail, clock). Database behaviour, including
  constraints, triggers and CHECKs, is tested against PostgreSQL, never mocked.
- Each test MUST catch a bug no other test catches; duplicate or framework-verifying tests are
  removed during test-guard review. Existing tests are never deleted without approval.
- The narrowest affected tests MUST pass before landing; L1-risk changes MUST pass the full suite.

Rationale: E1–E4 in the PRD are claims that only tests can prove. Risk decides depth, so effort
goes where a bug costs money or leaks data.

### IV. Invariants Live in One Place

- Each business rule has exactly one code path. Examples: `ChangeStoreStatus` is the only writer
  of `stores.status`; `Store::canSell()` is the only sellability rule; inventory moves only
  through the reserve/commit/release/restock/adjustment operations.
- Invariants that the database can enforce (composite FKs on `(store_id, id)`, CHECKs, unique
  and partial unique indexes, the order-status trigger) MUST be enforced there as well as in the
  app. Application checks never replace database constraints.
- State changes that need history write the history row in the same transaction. Side effects
  (alerts, revalidation, refund jobs, file deletes, emails) run after commit. Stripe calls never
  run inside a database transaction and always carry an idempotency key.
- Duplicating a rule in a second place is a clean-code-guard violation.

Rationale: most production failures listed in the PRD (oversell, duplicate webhooks, stale state)
come from the same rule implemented twice and drifting apart.

### V. Maintainable by Design

- Code is organized by the domain modules in spec §14.3 (Identity, Stores, StorePages, Catalog,
  Cart, Checkout, Inventory, Orders, Payments, Coupons, Newsletter, Alerts, Reporting, Demo).
  A module depends on another only through its public actions, never its internals.
- Errors use the unified API error format with stable codes (`INSUFFICIENT_STOCK`,
  `DEMO_READ_ONLY`, …); new codes are added to the contract, never invented ad hoc.
- Money is integer cents everywhere; no floats for amounts.
- Logs and alerts never contain secrets, tokens or card data.
- Dependencies are not added, upgraded or removed without approval; the installed version's API
  is confirmed (`composer show`, `search-docs`) before relying on it.
- A class or method that needs an inline comment to be understood is refactored first;
  PHPDoc explains *why*, not *what*.

Rationale: the project is built in phases by several agents; clear module boundaries and stable
contracts let one part change without breaking the others.

### VI. Spec and Schema Traceability

- `docs/CommerceHub-schema-v5.sql` is the source of truth for the data model; migrations MUST
  match it. A schema change requires a new schema version and an ADR, not a silent migration.
- The spec (`CommerceHub-Project-Spec-v3.md`) defines *how*, the PRD defines *what*; where they
  disagree the spec and schema win until the PRD is updated.
- Every change traces to a user story or functional requirement ID (`US-*`, `FR-*`, `NFR-*`) in
  its spec-kit artifacts, tests or commit message. Work without a traceable ID is out of scope.

Rationale: PRD risk R9 (spec, schema and migrations drifting apart) is prevented only by making
traceability a rule.

## Engineering Constraints

- Stack: Laravel on PHP `^8.3` (per `composer.json`; the local runtime is 8.5), Pest, PostgreSQL 15+ with `pg_trgm`, Redis for
  queues and cache, Stripe Connect in test mode only, Scramble for OpenAPI.
- Security baseline is spec §19 and PRD §8.1: server-computed totals only, verified webhooks as
  the only payment truth, vendor store resolved from the authenticated user, cross-store access
  returns `404`, uploads verified by content and re-encoded.
- No real secrets, `.env` files, deployment credentials or Stripe keys are read, written or
  committed by any agent; `.env.example` holds placeholders only.

## Development Workflow & Quality Gates

1. **Plan:** non-trivial work goes through spec-kit (`/speckit-specify` → `/speckit-plan` →
   `/speckit-tasks`). Every plan's Constitution Check lists Principles I–VI.
2. **Delegate (optional):** pick the level from the delegation table in `CLAUDE.md`; spec-kit
   artifacts, final review and landing stay with L0.
3. **Build:** follow Principles II–V; write tests first for high-risk code.
4. **Gate:** before landing, in this order:
   - `vendor/bin/pint --dirty --format agent`
   - clean-code-guard on changed production code
   - test-guard on changed tests
   - `php artisan test --compact` on affected tests (full suite for L1-risk work)
5. **Land:** findings fixed or waived with a reason in the session summary; commits reference
   the story or requirement ID.

A session that skips any gate in step 4 is not done.

## Governance

- This constitution supersedes other practice documents for the backend. `CLAUDE.md` holds the
  runtime guidance (Laravel Boost rules, delegation levels) and MUST stay consistent with it.
- Amendments are made with `/speckit-constitution`, recorded with a Sync Impact Report and
  approved by the project owner before commit.
- Versioning: MAJOR for removing or redefining a principle or gate; MINOR for a new principle,
  section or materially expanded rule; PATCH for wording and clarifications.
- Compliance: every plan's Constitution Check and every L0 review verifies Principles I–VI.
  A deviation needs a written justification in the plan's Complexity Tracking table.

**Version**: 1.0.0 | **Ratified**: 2026-12-09 | **Last Amended**: 2026-12-09
