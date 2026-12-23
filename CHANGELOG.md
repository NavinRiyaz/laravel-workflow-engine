# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package
uses [Semantic Versioning](https://semver.org/). Before 1.0, minor versions
may contain breaking changes.

## [Unreleased]

### Added

- Roles from your own tables (ADR-088): the `roles` config names a roles
  table (id and label columns) and an optional members table.
  `GET /roles` lists them for the designer, publishing refuses unknown
  role ids, and with a members table role tasks are assigned to the role's
  users. `workflow:install` asks for these tables.
- Decision node (ADR-089): `core.decision` chooses the next step by
  condition, e.g. by water spread area right after a human task. It needs
  at least one condition and exactly one fallback. The designer offers it
  in the palette.
- Designer (editor 0.7.0): assignees are rows of a type and a role chosen
  by name, or a typed id, instead of a JSON box; the specific assignee for
  resubmission uses the same fields.

## [0.12.0] - 2026-12-23

### Added

- PostgreSQL schema support (ADR-087): `database_schema`
  (`WORKFLOW_DB_SCHEMA`) puts every table in its own schema, e.g.
  `workflow.instances`; the prefix may then be empty
  (`WORKFLOW_TABLE_PREFIX`). A new first migration creates the schema.
- `php artisan workflow:install` asks for the schema and prefix, writes them
  to `.env` and runs the migrations.

## [0.11.0] - 2026-12-23

### Added

- Task deadlines (ADR-086): a human task can set `deadline: {"due",
  "remind"}` as ISO 8601 durations. `workflow:check-deadlines` records
  `human_task.reminder_due` and `human_task.overdue` once each. `due_at` is
  returned by the task inbox and instance responses and shown by the
  React (editor and runtime 0.6.0) and Blade screens; the designer has
  deadline fields. New migration on node executions.
- `workflow:prune-outbox` deletes delivered outbox messages older than
  `outbox.prune_after_days` (default 30).

## [0.10.0] - 2026-12-23

### Added

- Blade components (ADR-085): `<x-workflow::task-inbox />` and
  `<x-workflow::instance id="…" />`, with plain HTML forms to decide,
  return, resubmit and cancel. The forms post to new web routes (config
  `web`) that check the same gates as the REST API and redirect back.
- A stylesheet (`laravel-workflow-assets`) and publishable views
  (`laravel-workflow-views`).

## [0.9.0] - 2026-12-23

### Added

- Parallel branches and joins (ADR-084): `core.parallel` starts every
  outgoing branch at once and `core.join` continues after all, any or a
  threshold of them. Publication checks that splits form structured
  blocks; remaining branches are cancelled when a join completes
  (`parallel.joined`), and a failing branch fails the workflow.
- Task actions (`completeHumanTask`, `returnForClarification`,
  `reassignTask`, `delegateTask`, `revokeDelegation`, `addAssignee`) take an
  optional task node ID, required when several tasks wait
  (`HumanTaskNotSpecified`).
- Branch tokens link to their split (`split_node_execution_id`, new
  migration).
- Every task route accepts an optional `node_id` (`422
  task_not_specified` when several tasks wait).
- Designer (editor 0.5.0): Parallel split and Join nodes, a join policy
  panel, and parallel connections from a split. Workflow screen (runtime
  0.5.0): one card per waiting task, and history wording for joins.

### Changed

- **Breaking:** instance responses replace `waiting_task` with
  `waiting_tasks`, a list that is empty while the workflow is not waiting.
  `WorkflowInstanceView` returns `waitingTasks()` (`WaitingTaskView`)
  instead of the single-task getters. The runtime client's task methods
  take the task's node ID.

## [0.8.0] - 2026-12-23

### Added

- Separation of duties (ADR-083): a human task can exclude whoever started
  the workflow and whoever decided earlier tasks. Excluded people are left
  out of the assignment (`human_task.assignee_excluded`) and refused when a
  task is moved to them or when they decide (`403 separation_of_duties`).
- Workflow instances record who started them (`started_by`, new
  migration). The API uses the logged-in user; `start()` and
  `StartWorkflow::execute()` accept an optional `startedBy`, which is also
  the actor of `workflow.started`.

## [0.7.0] - 2026-12-23

### Added

- Reassignment and delegation of human tasks (ADR-082): administrators
  reassign a task or add an assignee, and assignees delegate their task and
  take it back, through four new routes. Moves never add a vote. Each move
  records an event with its actor and reason; a delegate's decisions
  record `on_behalf_of`.
- Instance responses include `waiting_task.on_behalf_of` and
  `delegated_by_me`; task inbox entries include `on_behalf_of`.
- A migration adds the `on_behalf_of` column to `workflow_task_assignments`.

## [0.6.0] - 2026-12-23

### Added

- Approval strategies (ADR-081): a human task can require every assignee
  (`all`) or a number of them (`threshold`) to approve. Each vote is
  recorded as `human_task.voted`; any other outcome is decided by one
  assignee. Instance responses include `waiting_task.approvals`.
- `human_task.approval_unreachable` is recorded when a threshold exceeds
  the number of assignees.
- A migration adds the `outcome` column to `workflow_task_assignments`.

## [0.5.0] - 2026-12-23

### Added

- Human tasks may configure an optional `title` (ADR-080), returned by
  `/tasks` and `/instances/{id}`.
- An instance's waiting task includes `assigned_to_me`, so runtime screens
  show the decision buttons only to assigned users (ADR-080).

## [0.4.0] - 2026-12-22

### Added

- Runtime REST API (ADR-078): start a workflow for a record, list your own
  tasks, complete, return, resubmit and cancel, and read an instance and
  its history. Runtime gates receive the record as a `WorkflowSubject`.
- `StartWorkflow` use case, which starts a workflow by key on its latest
  published version.
- `WorkflowInstanceReader` contract for reading instances and history.
- Editor layout storage (ADR-079): `GET` and `PUT /versions/{id}/layout`
  save node positions and the viewport apart from the graph, on any
  version, and new drafts copy the previous layout. Adds the
  `workflow_version_layouts` table.

### Changed

- A missing workflow instance throws `WorkflowExecutionNotFound`, and
  cancelling a completed or failed workflow throws `WorkflowFinished`.
  Both keep their former base classes (`LogicException` and
  `DomainException`).

## [0.3.0] - 2026-12-22

### Added

- REST API for building and publishing workflows: list and create
  workflows, create drafts, save a draft graph, validate and publish
  (ADR-077). Routes are configurable, every route checks a host-defined
  Gate, and errors are RFC 9457 Problem Details.
- Workflow keys and names, and version numbers (1, 2, 3…) per workflow.
- Use cases `CreateWorkflowDefinition`, `CreateDraftVersion`,
  `SaveDraftGraph` and `ValidateWorkflowVersion`, and the
  `WorkflowCatalog` contract for listing workflows and versions.

### Changed

- **Breaking:** `WorkflowDefinition` requires a key and a name, and a
  workflow has at most one draft version at a time.
- **Breaking:** `PublishWorkflowVersion` takes a `ValidateWorkflowVersion`
  instead of a `GraphValidator` and an `ActionHandlerRegistry`.
- An invalid graph now throws `InvalidWorkflowGraph`, and publishing a
  version that is not a draft throws `WorkflowVersionNotDraft`. Both extend
  `DomainException`, as before.
- A workflow version loads its nodes and transitions in the order they
  were saved.

### Security

- Update development dependencies to releases that fix published security
  advisories. This affects only the package's own development environment.

## [0.2.0] - 2026-12-22

### Added

- README with installation, configuration and a complete example.

### Changed

- The package now lives at the repository root, so it can be installed
  with `composer require` (ADR-076).

### Fixed

- Declare the `illuminate/console` dependency used by
  `workflow:dispatch-outbox`.

## [0.1.0] - 2026-12-22

First alpha release of the core engine.

### Added

- Workflow definitions with immutable, versioned graphs; graph validation,
  fingerprinting and publishing.
- Core node types `core.start`, `core.human_task`, `core.action` and
  `core.end`, with a registry of action handlers (ADR-061, ADR-065).
- Human-task outcomes, each selecting its own transition (ADR-068).
- Conditional routing with condition language v1 and fallback transitions
  (ADR-067, ADR-069).
- Return for clarification and resubmission (ADR-070).
- Controlled loops with per-transition iteration limits (ADR-071).
- Durable execution: worker claims, heartbeats, recovery after crashes and
  cancellation, with optimistic concurrency.
- Append-only history and a transactional outbox (ADR-072), delivered as
  Laravel events by `workflow:dispatch-outbox` (ADR-073).
- Task assignment resolved through `AssigneeResolver`, with resubmission
  policies (ADR-074), and a task inbox per actor (ADR-075).
- Continuous integration on SQLite (Laravel 12 and 13), PostgreSQL 18 and
  MySQL 8.4.

[Unreleased]: https://github.com/NavinRiyaz/laravel-workflow-engine/compare/v0.12.0...HEAD
[0.12.0]: https://github.com/NavinRiyaz/laravel-workflow-engine/compare/v0.11.0...v0.12.0
[0.11.0]: https://github.com/NavinRiyaz/laravel-workflow-engine/compare/v0.10.0...v0.11.0
[0.10.0]: https://github.com/NavinRiyaz/laravel-workflow-engine/compare/v0.9.0...v0.10.0
[0.9.0]: https://github.com/NavinRiyaz/laravel-workflow-engine/compare/v0.8.0...v0.9.0
[0.8.0]: https://github.com/NavinRiyaz/laravel-workflow-engine/compare/v0.7.0...v0.8.0
[0.7.0]: https://github.com/NavinRiyaz/laravel-workflow-engine/compare/v0.6.0...v0.7.0
[0.6.0]: https://github.com/NavinRiyaz/laravel-workflow-engine/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/NavinRiyaz/laravel-workflow-engine/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/NavinRiyaz/laravel-workflow-engine/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/NavinRiyaz/laravel-workflow-engine/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/NavinRiyaz/laravel-workflow-engine/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/NavinRiyaz/laravel-workflow-engine/releases/tag/v0.1.0
