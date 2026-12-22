# Agent Rules — Laravel Workflow Engine

Read this file before every implementation step. These rules apply to every
change in this repository.

## 1. Core principles

1. **Follow the existing architecture.** Match the structure, naming and
   style of the code that already exists. Do not invent a new pattern when
   an existing one fits.
2. **Do not over-engineer.** Build only what the current step needs. No
   speculative abstractions, interfaces with one hypothetical use, generic
   frameworks, config options nobody asked for, or "future-proofing".
3. **Keep code simple and readable.** Prefer plain, explicit code that a new
   developer understands on first read. Small methods, clear names, early
   returns. Comment *why*, not *what*.
4. **The docs are the source of truth.** `docs/ARCHITECTURE.md`,
   `docs/DECISIONS.md` (ADRs) and `docs/DOMAIN_MODEL.md` define behavior.
   If a step needs a decision that is not recorded (see DECISIONS.md §12),
   stop and propose an ADR first. Never silently assume.
5. **One step at a time.** Implement only the agreed step. Note unrelated
   problems you find; do not fix them in the same change.

## 2. Workflow for every step

1. Read this file.
2. Read the ADRs and doc sections relevant to the step.
3. Read the existing code you will touch and its tests.
4. State a short plan (files to add/change, behavior, tests). Wait for
   approval when the step involves a design choice.
5. Implement with tests.
6. Run all checks (section 7). All must pass.
7. Summarize what changed and any doc updates needed.
8. Do not commit or push unless the user asks.

## 3. Repository layout

```text
docs/                         Architecture, ADRs, domain model
packages/laravel-workflow/    The Laravel core package
  config/                     laravel-workflow.php
  database/migrations/        Package migrations
  src/
    Domain/                   Business rules; no Laravel, no Eloquent
      Shared/ Workflow/ Execution/
        Aggregates/ Entities/ ValueObjects/ Enums/ Services/
    Application/              Use cases and orchestration
      Contracts/ Services/ UseCases/ DTOs/ Enums/ Exceptions/
    Infrastructure/           Eloquent, database, identifiers, time
      Database/ Repositories/ Identifiers/ Time/
    LaravelWorkflowServiceProvider.php
  tests/
    Unit/                     Mirrors src/ structure
    Feature/                  Database, container and end-to-end tests
```

Future packages (`workflow-editor-react/`, `workflow-react/`,
`workflow-blade/`) are created only when a step requires them.

## 4. PHP and Laravel rules

### Layers
- **Domain** must not use Laravel facades, helpers (`config()`, `now()`),
  Eloquent or HTTP. Throw `DomainException` for broken invariants.
- **Application** depends on Domain and on `Application/Contracts`
  interfaces only. Do not use Eloquent or facades here. New config values
  should be passed in, not read with `config()` (the existing calls are
  known debt; do not add more).
- **Infrastructure** implements the contracts (Eloquent repositories,
  `SymfonyUuidV7Generator`, `SystemClock`).
- Bind contracts in `LaravelWorkflowServiceProvider`.

### Code style
- Every file starts with `declare(strict_types=1);`.
- Classes are `final`; use `final readonly` for value objects, DTOs and
  stateless services.
- Constructor property promotion, typed properties, explicit return types.
- Use named arguments for calls with several parameters, as existing code does.
- Backed enums for statuses.
- Entities: private constructor state, a `create()` factory for new objects
  and `reconstitute()` for loading from storage; state changes go through
  methods that check the allowed current status.
- Exceptions: specific exception classes with static named constructors,
  e.g. `WorkflowVersionNotFound::withId($id)`. Do not add new generic
  `LogicException` throws for conditions callers need to handle.
- Use PHPDoc only for array shapes and generics PHPStan needs
  (`@param array<string, mixed>`).
- No unused code, no commented-out code, no `.bak` files.

### Laravel best practices (Laravel 12/13, PHP 8.5)
- Use the framework's features before adding packages; do not add
  dependencies without approval.
- Short `DB::transaction()` blocks; never call external services or user
  handlers inside a transaction.
- Use `lockForUpdate()` and revision checks for concurrent writes, as the
  existing repositories do.
- Eloquent models live only in `Infrastructure/Database/Eloquent/Models`
  and never leave the repository; map them to domain objects.
- Avoid N+1 queries; load relations explicitly.
- Config keys go in `config/laravel-workflow.php` with a short comment.

## 5. Database rules (PostgreSQL first; MySQL and SQLite supported)

- Write portable migrations with the Schema builder. Test on PostgreSQL.
- Table names always use `TablePrefix` from config (`workflow_` default).
- Internal keys: `$table->id()` (BIGINT). Public keys:
  `$table->uuid('public_id')->unique()` with UUIDv7 generated in PHP.
- Foreign keys are explicit, with `restrictOnDelete()` for history tables.
  Workflow history is never cascade-deleted.
- Add indexes for columns used in `WHERE`, `JOIN` and `ORDER BY`; use
  composite indexes in query order; avoid duplicate indexes.
- Use `json` for node configuration and context only; core relationships
  stay relational.
- Use timestamp columns for time values and store them in UTC.
- Add constraints (unique, not null) to enforce invariants at the database level.
- The package is unreleased: a step may adjust an existing migration only
  with approval; otherwise add a new migration.
- Never modify host application tables.

## 6. React rules (for future frontend packages)

- React with TypeScript (`strict` mode), function components and hooks only.
- React Flow (`@xyflow/react`) for the workflow canvas (ADR-046).
- Keep components small; lift state only as far as needed; derive values
  instead of duplicating state.
- Fetch data through a small typed API client; no business rules in the
  frontend. The backend decides all workflow behavior (ADR-045).
- Keep editor layout data separate from runtime definitions (ADR-047).
- No new UI or state-management library without approval.
- Test with Vitest and React Testing Library.

## 7. Testing and checks

- Use Pest. Unit tests mirror `src/`; persistence, container and
  end-to-end behavior go in `tests/Feature`.
- Every behavior change has tests for the success path and the main
  failure paths.
- Test names describe behavior: `it('rejects cancellation of a completed workflow')`.
- Concurrency behavior must be tested on PostgreSQL
  (`WORKFLOW_TEST_DB_CONNECTION=pgsql`).

Run from the repository root before finishing a step:

```bash
composer test           # Pest
composer analyse        # PHPStan level 8 + Larastan
composer format:check   # Pint (use `composer format` to fix)
```

## 8. Security rules

- Never execute PHP from workflow JSON, never instantiate class names
  from workflow data; use registered identifiers only (ADR-016, ADR-065).
- No `eval` or unrestricted expression evaluation (ADR-015).
- Host authorization is always authoritative; fail closed.
- Public IDs are not authorization credentials.

## 9. Documentation

- When a step changes a recorded decision, add a new ADR or mark the old
  one as amended; never silently rewrite history (DECISIONS.md §13).
- Keep `ARCHITECTURE.md` and `DOMAIN_MODEL.md` consistent with the code
  you build.
