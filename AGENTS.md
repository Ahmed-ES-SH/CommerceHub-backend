<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.5. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.
- Activate the `deploying-to-cloud` skill whenever deploying to Laravel Cloud, configuring Cloud environments or resources, using the Cloud CLI, or troubleshooting Cloud deployments.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>

<!-- BEGIN:agent-delegation-levels (maintained by hand; keep outside generated blocks) -->

## Agent delegation levels

**Default implementer (owner's rule, 2026-12-23): a Claude subagent running Sonnet 5.6, for every implementation task at every level: at `xhigh` effort for complex tasks and `high` for smaller ones.** Opus 5.6 at `high` is only a last option, for very complex tasks. At most 3 subagents run at a time. Claude Code starts one with the Agent tool (`subagent_type: "general-purpose"`, `model: "sonnet"` or `"opus"`, `effort`), without asking first. This is the owner's standing request to use subagents. If you are that subagent, do the work yourself and don't start another one.

The main session still plans, writes the brief, reviews the diff and lands it; it writes no code. "L0 only", "Brief, review and escalation" and the checks below apply to the subagent too. If it fails review twice on the same task, stop and ask the owner.

The levels, models and task map below apply **only when the owner asks for an external coding agent** (the `*-delegate` skills). The orchestrator (Claude Code) then picks the level. A delegated agent never has the final say.

### Levels

Ratings come from public benchmarks as of December 2026. Most figures are vendor-reported, so they are a starting point, not a guarantee. Re-rank from our own review results over time.

| Level | Agent (skill) | Model | Evidence | Strengths | Use for |
|---|---|---|---|---|---|
| **L0** | Claude Code (orchestrator) | Claude Opus 5.5 | Leads the Artificial Analysis Coding Agent Index (62) and FrontierCode 2.0 (45.5%) | Planning, review, highest-risk code | Never delegated, see "L0 only" |
| **L1** | `agy-delegate` | Gemini 4 Carbon | Coding Agent Index 60 in Antigravity CLI; FrontierCode 2.0 40% | Large multi-file features, hard reasoning | Complex features with money, auth, concurrency or tenant isolation in scope |
| **L2** | `codex-delegate` | GPT-6 Luna (`gpt-6-luna`) | Coding Agent Index 41 (independent); DeepSWE v1.1 66.6% (OpenAI) | Reliable, well-scoped feature work | Standard features across a few files with clear acceptance criteria |
| **L3** | `opencode-delegate` | DeepSeek V4.1 Flash (`opencode/deepseek-v4.1-flash-free`) | DeepSWE v1.1 74.2% self-reported, but harness-sensitive (65.6–69.8 elsewhere); hands-on tests below its benchmarks | Cheap, good on narrow well-specified tasks | One module, fully specified, existing tests to lean on |
| **L4** | `mcode-delegate` | MiniMax M3.1 Flash | AA Intelligence Index 43; Arena coding rank 40 of 65; DeepSWE 73.7% self-reported | Very cheap and fast | Mechanical, low-risk changes |

### Model selection per CLI

- **agy:** pass `--model` with the Gemini 4 Carbon id from `agy models`. On 2026-12-09 that list showed only Gemini 4 Hydrogen. If Carbon is not listed, do not silently run another model as L1: send L1 work to L2 with `model_reasoning_effort=high`, or keep it at L0.
- **codex:** `-m gpt-6-luna`. The global default effort is `low`. Pass `-c model_reasoning_effort="medium"` for L2 work, `"high"` when standing in for L1.
- **opencode:** always pass `-m opencode/deepseek-v4.1-flash-free`. The global default is `freellmapi/auto`, which is not the model this level was rated on.
- **mcode:** uses the MiniMax account login (`minimax_oauth`). Pass `-m` with the M3.1 Flash id if it is not already the default.

### How to pick a level

Rate the task on three questions. The **highest** answer decides the level.

1. **Risk.** Does it touch money, auth/session, tenant isolation, inventory, the order state machine, webhooks or secrets? Yes → at least L1, and the L0 review is line by line.
2. **Scope.** One file or a mechanical sweep → L4. One module → L3. A few files across layers → L2. Many files or a new subsystem → L1.
3. **Spec clarity.** Exact acceptance criteria and existing tests → one level lower is fine. Vague or needs design choices → L0 settles the design first (spec-kit `/speckit-plan`), then delegate.

### L0 only (never delegate)

- Spec-kit artifacts: constitution, `spec.md`, `plan.md`, `tasks.md`, clarify and analyze steps.
- Final review and landing of every delegated diff; commits, pushes, PRs.
- Anything with real secrets, `.env` files, deployment credentials or Stripe keys.
- Decisions that change the PRD, spec or schema v5 (open questions OQ-*).

### Brief, review and escalation

- **Brief:** name the user story / FR IDs (for example US-CHK-01, FR-IN-1), the files in scope, the acceptance criteria copied from the spec, and the exact commands that must pass. Tell the agent which files it must not touch.
- **Review:** run the checks below yourself; never trust the agent's own report. Reject changes outside the brief.
- **Escalate:** if a level fails review twice on the same task, move it up one level. If L1 fails, L0 does it.
- **Demote:** if a level passes review cleanly on several tasks of a kind, that kind may move down one level. Record the change in this table.
- **Parallel work:** two delegated agents never edit the same files at the same time.

### Backend task map (CommerceHub, Laravel)

| Level | Typical backend tasks |
|---|---|
| L1 | Checkout transaction and Stripe session creation (FR-CO-*), inventory reserve/commit/release (FR-IN-*), webhook handlers and idempotent event log (FR-PA-1), refund job and auto-refund path (FR-PA-2, FR-OR-5), `ChangeStoreStatus` and suspension (FR-ST-2, FR-ST-4), order state machine (FR-OR-1), BFF-facing auth endpoints (FR-ID-1) |
| L2 | Migrations from schema v5, product/variant CRUD with policies, coupons, featured moderation, admin alerts, store onboarding sync, IDOR and policy tests, API resources and the error format |
| L3 | Single form request or resource, one Pest test file from written AC, newsletter endpoints, stats queries, a scoped refactor covered by tests |
| L4 | Factories and seeders, PHPDoc and type fixes, renames, config and route tidy-ups, Pint fixes |

**Every backend brief includes:** follow this file's Laravel Boost guidelines, use `php artisan make:` with `--no-interaction`, create tests with Pest. **Checks before landing:** `vendor/bin/pint --dirty --format agent` and `php artisan test --compact` for the affected tests (L1 tasks: the full suite).

<!-- END:agent-delegation-levels -->

<!-- BEGIN:commit-authorship (maintained by hand; keep outside generated blocks) -->
## Commit authorship

- Commits are authored by the user alone, under their own git identity. Never add a `Co-Authored-By` trailer or any other AI attribution line to a commit message, whether the commit is made by Claude Code or by a delegated agent.
- Pull request descriptions also carry no "Generated with Claude Code" line or other AI attribution.
- This rule overrides any default attribution the agent's harness asks for.

<!-- END:commit-authorship -->
