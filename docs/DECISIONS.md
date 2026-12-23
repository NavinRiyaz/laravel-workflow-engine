# Laravel Workflow Engine — Architecture Decision Records

**Project:** Laravel Workflow Engine
**Visual product:** Laravel Workflow Studio
**Status:** Initial decision baseline
**Document version:** 0.2.0
**Last updated:** 2026-12-22

---

## 1. Purpose

This document records significant architectural and product decisions made during the design of Laravel Workflow Engine.

It complements `ARCHITECTURE.md`.

Each decision records:
- The decision.
- Its rationale.
- Important consequences.
- Whether the decision is confirmed or deferred.

A decision may be superseded through a new documented decision. Historical decisions must not be silently rewritten.

## 2. Decision status definitions

| Status | Meaning |
|---|---|
| Accepted | Confirmed and approved for implementation |
| Deferred | Deliberately postponed; not an implementation commitment |
| Proposed | Under consideration; not yet approved |
| Superseded | Replaced by a later decision |

## 3. Repository and distribution

### ADR-001 — Monorepo architecture

**Status:** Accepted; layout amended by ADR-076

Use a monorepo containing independently maintainable packages and demonstration applications.

The Laravel engine, React workflow designer, React runtime components and Blade integrations have separate package boundaries.

**Rationale:** Shared schemas, documentation and coordinated development are easier to maintain in one repository while preserving independent package releases.

### ADR-002 — Open-source license

**Status:** Accepted

Use the MIT License.

Copyright holder: Navin Prakash.
Copyright year: 2026.

### ADR-003 — Package distribution

**Status:** Accepted

Distribute the Laravel package through Composer and Packagist.

Distribute React packages through npm.

Each distributable package must maintain its own versioning and release compatibility.

## 4. Database and persistence

### ADR-004 — Host application database

**Status:** Accepted

Use the host Laravel application's configured default database connection.

The package owns its workflow tables but does not create or modify host business tables.

**Rationale:** Workflow transitions and host business operations can participate in the same database transaction.

### ADR-005 — Subject integration

**Status:** Accepted

Represent host business records through a polymorphic subject reference using `subject_type` and `subject_id`.

Do not require conventional foreign keys from workflow tables to arbitrary host business tables.

The host application remains the source of truth for its business data.

### ADR-006 — Supported database engines

**Status:** Accepted

Support PostgreSQL, MySQL and SQLite as production database engines.

Use portable Laravel database abstractions and test migrations and behavior against all supported engines.

Document engine-specific concurrency limitations.

### ADR-007 — Concurrency strategy

**Status:** Accepted

Use a hybrid concurrency strategy:

- Pessimistic row locking where supported.
- Optimistic version checks.
- Database uniqueness constraints.
- Idempotency keys.
- Short transactions and safe retries.

SQLite requires an appropriate portable strategy because its locking behavior differs from PostgreSQL and MySQL.

### ADR-008 — Internal and public identifiers

**Status:** Accepted

Use BIGINT primary keys internally.

Use UUIDv7 for public identifiers, following RFC 9562. Public identifiers
must not be treated as authorization credentials.

### ADR-009 — Database table prefix

**Status:** Accepted (amended by ADR-087: optional PostgreSQL schema)

Use `workflow_` as the default package table prefix.

Allow a custom prefix through configuration before migrations are run. Changing an established prefix requires an explicit migration strategy.

### ADR-010 — Database migration strategy

**Status:** Accepted

Support automatic migration loading and publishable migrations.

Both approaches must use the same migration source and migration history.

Package migrations must never modify host business tables.

## 5. Workflow definition and execution

### ADR-011 — Graph-based workflow model

**Status:** Accepted

Use a graph-based workflow model rather than a strictly sequential list of stages.

Represent workflow structure through nodes and edges.

Support sequential execution first, then progressively introduce conditional branching, parallel execution and joins.

### ADR-012 — Token-based execution

**Status:** Accepted

Use a hybrid execution model with persisted execution tokens and relational state.

A workflow node represents a definition. A node execution represents one runtime execution of that definition.

Re-entering a node creates a new execution record rather than overwriting its previous execution.

### ADR-013 — Controlled workflow cycles

**Status:** Accepted

Allow controlled loops and return paths only when explicitly configured.

Require termination conditions and iteration limits.

Reject arbitrary unbounded cycles during workflow validation.

### ADR-014 — Transition evaluation

**Status:** Accepted

Support explicit transition types:

- Exclusive.
- Inclusive.
- Parallel.
- Default fallback.

Evaluate transitions deterministically and record the selected transitions in execution history.

### ADR-015 — Conditional rule engine

**Status:** Accepted

Use a hybrid declarative JSON rule engine and registered PHP condition handlers.

Rules must use structured operators and validated fields.

Never evaluate arbitrary user-provided PHP or expressions through `eval`.

### ADR-016 — Node extensibility

**Status:** Accepted

Use a registry-based architecture for built-in and custom PHP node handlers.

Only explicitly registered and trusted handlers may execute.

Do not instantiate arbitrary class names supplied through workflow JSON.

### ADR-017 — Node execution mode

**Status:** Accepted

Support both synchronous and asynchronous node execution.

Use synchronous execution for short operations and asynchronous execution for long-running or external operations.

Persist execution state, retry information and recovery metadata.

### ADR-018 — Workflow version immutability

**Status:** Accepted

Published workflow versions are immutable.

Changes to published business rules create a new version.

Applications remain pinned to the version selected when they started unless an authorized migration explicitly changes that association.

### ADR-019 — Workflow version selection

**Status:** Accepted

Support effective dates and version-based workflow selection.

Version selection must be deterministic, timezone-aware and protected against overlapping effective periods.

### ADR-020 — Workflow definition deletion

**Status:** Accepted

Allow deletion of eligible drafts that have no dependent records.

Published definitions must be retired rather than silently deleted.

Preserve runtime history and existing application references.

## 6. Assignment, approval and review

### ADR-021 — Reviewer assignment resolution

**Status:** Accepted

Use hybrid snapshot assignment resolution.

When a stage activates, resolve configured users, roles and teams into concrete reviewer assignments.

Record the assignment source and resolution time.

Membership changes must not silently rewrite existing assignments.

### ADR-022 — Approval strategies

**Status:** Accepted

Support configurable approval strategies:

- ANY.
- ALL.
- THRESHOLD.

Calculate approval outcomes from authoritative assignment records inside a transaction.

### ADR-023 — Rejection behavior

**Status:** Accepted

Make rejection behavior configurable independently of approval behavior.

Support terminal rejection and configured return or revision paths.

Define how pending reviewer assignments are handled after a decision.

### ADR-024 — Return and resubmission

**Status:** Accepted

Support configurable return destinations, including the applicant, previous stage, earlier stage or designated correction stage.

Require a return reason.

Record each return and resubmission as a distinct execution event.

### ADR-025 — Reviewer delegation

**Status:** Accepted

Support configurable reviewer delegation and administrative reassignment.

Delegation must be authorized, auditable and subject to conflict-of-interest rules.

A delegate does not automatically create an additional approval vote.

### ADR-026 — Separation of duties

**Status:** Accepted

Support configurable conflict rules such as preventing submitters from approving their own applications.

Host authorization policies remain authoritative and cannot be bypassed by workflow configuration.

## 7. Workflow lifecycle and reliability

### ADR-027 — Workflow start triggers

**Status:** Accepted

Support workflow starts through:

- Explicit package API calls.
- Trusted Laravel events.
- Trusted external API requests.
- Scheduled triggers.

All start mechanisms must support idempotency.

### ADR-028 — Suspension and cancellation

**Status:** Accepted

Treat suspension and cancellation as separate lifecycle operations.

Suspension is temporary and can be resumed.

Cancellation is terminal and cancels pending work according to the configured policy.

### ADR-029 — Parallel branches and joins

**Status:** Accepted

Support configurable ALL, ANY and THRESHOLD join behavior.

Track branches independently and define what happens to remaining branches after a join condition is satisfied.

### ADR-030 — Execution failure and retry

**Status:** Accepted

Support configurable retries, backoff, timeout, fallback and manual recovery.

Distinguish technical failures from business outcomes such as rejection.

### ADR-031 — Durable recovery

**Status:** Accepted

Persist execution state and recovery metadata.

Use leases, expired-lease detection, idempotency and reconciliation for safe recovery.

Lease expiration alone must not be treated as proof that an external operation failed.

### ADR-032 — Queue architecture

**Status:** Accepted

Use configurable logical workload queues:

- Critical.
- Execution.
- Notifications.
- Outbox.
- Maintenance.

Do not require Redis as a mandatory dependency.

### ADR-033 — Transaction boundaries

**Status:** Accepted

Package operations must participate in an existing caller transaction or create their own transaction when appropriate.

Workflow state, history and outbox records must be committed atomically.

Do not perform external network calls inside critical database transactions.

## 8. Events, audit and integrations

### ADR-034 — Event delivery architecture

**Status:** Accepted

Use Laravel events together with a transactional outbox.

Support optional signed webhooks for external integrations.

Treat delivery as at-least-once and require consumers to handle duplicate delivery.

### ADR-035 — Audit and history model

**Status:** Accepted

Use relational current state, append-only history and domain events.

Do not implement full event sourcing.

Normal application operations must not edit or delete historical audit records.

### ADR-036 — Notifications

**Status:** Accepted

Use an adapter-based notification architecture.

Support Laravel Notifications, database notifications, email and custom channels.

Notification delivery must not block or reverse workflow state transitions.

### ADR-037 — Document integration

**Status:** Accepted

Use an adapter-based document integration.

The host application owns actual files and storage.

The workflow engine stores document references and relevant workflow metadata, not raw public file paths.

### ADR-038 — Workflow context

**Status:** Accepted

Use a hybrid context model consisting of:

- Subject reference.
- Small configured subject snapshot.
- Versioned execution context.
- Milestone snapshots.

The host application remains the source of truth for business data.

### ADR-039 — Retention and archival

**Status:** Accepted

Provide an active/archive/disposal framework with retention policies, legal holds, authorized retrieval and disposal records.

## 9. Security and authorization

### ADR-040 — Authentication ownership

**Status:** Accepted

Authentication remains the responsibility of the host Laravel application.

The package must not implement a separate mandatory user account system.

### ADR-041 — Authorization integration

**Status:** Accepted

Use a hybrid authorization model.

The package enforces workflow-specific authorization and integrates with host Gates, Policies or custom authorization adapters.

Do not require Spatie Permission or another third-party authorization package.

Revalidate authorization on every sensitive backend operation.

### ADR-042 — Multi-tenancy

**Status:** Deferred

Multi-tenancy is deliberately postponed.

Do not assume a tenant database model, tenant column strategy or tenant isolation implementation until a separate decision is made.

Avoid unnecessarily blocking future tenant-aware extensions.

## 10. API and frontend

### ADR-043 — HTTP API

**Status:** Accepted

Provide an optional configurable REST API.

The package's PHP service layer must remain usable without HTTP routes.

Host applications may disable package routes and expose their own controllers.

### ADR-044 — API error format

**Status:** Accepted

Use RFC 9457 Problem Details for HTTP API errors.

Provide stable machine-readable error codes, appropriate HTTP status codes and correlation identifiers.

Never expose stack traces or sensitive internal details.

### ADR-045 — Frontend architecture

**Status:** Accepted

Use React and TypeScript as the primary frontend technology.

Separate the visual workflow designer from reusable runtime components.

Provide lightweight Blade integrations.

All frontend integrations must use the same backend workflow contracts.

### ADR-046 — Workflow editor foundation

**Status:** Accepted

Use React Flow (`@xyflow/react`) as the graph canvas foundation.

Build an original workflow editor rather than copying proprietary implementations or designs.

### ADR-047 — Editor layout and runtime separation

**Status:** Accepted

Separate visual editor data from executable workflow definitions.

Canvas positions, viewport and visual layout must not create a new business workflow version.

Changes to business rules, assignments or transitions must create a new workflow version.

### ADR-048 — Draft collaboration

**Status:** Accepted

Support versioned drafts, optimistic concurrency, revision history and restoration.

Return a conflict response when a stale draft is saved.

Publishing requires separate authorization.

### ADR-049 — Import and export

**Status:** Accepted

Use a versioned workflow package format with manifest, schema version and dependency information.

Imports must support validation and preview.

Never silently overwrite a published workflow.

Exclude runtime instances and secrets from exports.

## 11. Compatibility, quality and governance

### ADR-050 — Laravel and PHP compatibility

**Status:** Accepted

Require PHP 8.5 or newer.

Support Laravel 12 and Laravel 13.

The Composer constraints must enforce these minimum versions. Maintain an automated compatibility matrix covering every claimed Laravel/PHP combination.

### ADR-051 — Package architecture

**Status:** Accepted

Use modular architecture with selective Hexagonal Architecture principles.

Keep domain logic independent from Laravel-specific infrastructure where practical.

Avoid introducing abstractions without a clear domain or testing benefit.

### ADR-052 — Testing strategy

**Status:** Accepted

Use layered testing:

- Unit tests.
- Integration tests.
- Laravel feature tests.
- Database compatibility tests.
- Concurrency tests.
- Security tests.
- Frontend tests.
- End-to-end tests.
- Performance tests.

Use Pest, Orchestra Testbench, PHPStan/Larastan and GitHub Actions where appropriate.

### ADR-053 — API and schema versioning

**Status:** Accepted

Use SemVer for Composer and npm packages.

Version the HTTP API and workflow schema.

Do not silently rewrite published workflow definitions when package contracts evolve.

### ADR-054 — Configuration strategy

**Status:** Accepted

Use layered configuration:

- Global package configuration.
- Versioned workflow configuration.
- Host-provided adapters.

Keep secrets in the host application's environment or secret-management system.

### ADR-055 — Localization

**Status:** Accepted

Support Laravel translations and React localization.

Keep machine identifiers stable and separate from translated display labels.

### ADR-056 — Observability

**Status:** Accepted

Provide structured logs, metrics, correlation IDs, health checks and execution diagnostics.

Support adapters compatible with OpenTelemetry where practical.

---

### ADR-057 — Workflow definition lifecycle

**Status:** Accepted

A workflow definition has two lifecycle states:

- **Active:** The definition may receive new workflow versions and may be
  selected when creating new workflow instances, subject to version
  availability and effective-period rules.
- **Retired:** The definition is permanently retired and cannot receive new
  versions or be selected for new workflow instances.

The only permitted lifecycle transition is:

`Active → Retired`

Retirement is irreversible. Reactivation is not supported. If a retired
workflow must be introduced again, create a new workflow definition with
a new logical identity.

Retirement must preserve existing workflow instances, their pinned
workflow versions, historical records and application references.
Retirement does not automatically cancel or migrate running instances;
their execution follows the applicable workflow version and execution
policies.

Eligible draft definitions without dependent records may still be deleted
according to ADR-020.

---

### ADR-058 — Workflow version lifecycle

**Status:** Accepted

A workflow version has three lifecycle states:

- **Draft:** Editable and not eligible for new workflow instance selection.
- **Published:** Immutable and eligible for new workflow instance
  selection when its effective-period rules permit.
- **Retired:** Immutable and unavailable for new workflow instance
  selection.

The permitted lifecycle transitions are:

- `Draft → Published`
- `Published → Retired`

The following rules apply:

1. Draft versions may be modified before publication.
2. Draft versions may be deleted only when they have no dependent records.
3. Publication requires successful graph and configuration validation
   and the required authorization.
4. Published versions must never be modified or overwritten.
5. Retired versions must never be modified or reactivated.
6. A retired version cannot become published again. A new version must
   be created for subsequent business changes.
7. Effective-period expiration is distinct from retirement. A version
   may stop being effective for new instances without being retired.
8. Retiring a version does not automatically cancel or migrate existing
   workflow instances.
9. Existing instances remain pinned to their selected version unless
   explicitly migrated through an authorized and auditable operation.
10. Version numbering is a separate unresolved design decision and
    must not be inferred from this lifecycle decision (decided in ADR-077).

---

### ADR-059 — Globally unique identifiers for workflow nodes and transitions

**Status:** Accepted

Use UUIDv7 public identifiers for workflow nodes and workflow transitions.

The following rules apply:

1. Every workflow node has its own globally unique UUIDv7 public identifier.
2. Every workflow transition has its own globally unique UUIDv7 public identifier.
3. Node and transition identifiers remain stable when labels, configuration,
   or visual positions change.
4. Graph references use node identifiers rather than node names or positions.
5. Internal database relationships may continue to use BIGINT primary keys,
   consistent with ADR-008.
6. Public identifiers are references, not authorization credentials.

This decision establishes identifier consistency across the workflow domain,
public APIs, graph import/export, and visual editor integrations.

---

### ADR-060 — Version-scoped workflow node identity

**Status:** Accepted

Every workflow node receives a globally unique UUIDv7 public identifier.
A node copied into a different workflow version must receive a new UUIDv7,
even when it represents the same logical business step.

The following rules apply:

1. Node identity is unique across all workflow versions.
2. Copying a node into a new workflow version generates a new identifier.
3. The original node identifier remains unchanged in its existing version.
4. Node identity must not be derived from its name, label, type or visual position.
5. Cross-version node correspondence must use explicit migration mappings.
6. Migration mappings must not depend on reusing node identifiers.

This decision preserves the independent identity and immutability of
workflow graphs across published versions.

---


### ADR-061 — Initial workflow node types

**Status:** Accepted

The initial workflow definition model uses four core node types:

- `core.start`: the single entry node for a published workflow version.
- `core.human_task`: a step requiring an authorized human actor, with
  node-specific assignment, capability, SLA and action configuration.
- `core.action`: a step that invokes an explicitly registered action handler.
- `core.end`: a terminal workflow outcome.

Node type identifiers use the reserved `core.` namespace. Any other node type
is rejected until a separate design decision introduces it.

CAA officer titles, hierarchy levels and business-specific labels are configuration,
not engine node types. Additional node types require a separate design decision
and must have explicit execution semantics.

This decision supersedes the broader initial node-category proposal in
ARCHITECTURE.md §6.1 for the initial implementation. It does not silently
remove the previously recorded parallel-execution decisions; parallel runtime
support remains a separate capability and is not required for the initial CAA
workflow unless a concrete SRS-backed use case is confirmed.

### ADR-062 — Configurable final decision authority

**Status:** Accepted

The workflow graph determines which configured human-task node has final
decision authority. The engine must not hardcode a CAA role, officer title or
hierarchy level as the final authority.

The final decision node may change between published workflow versions.
Existing workflow instances remain pinned to their selected immutable version.

A node designated for final decisions must still satisfy the node capability,
registered action and host authorization requirements. Workflow configuration
cannot grant permissions that the host application denies.

### ADR-063 — Return for clarification is resumable

**Status:** Accepted

Returning a workflow for applicant clarification is a non-terminal suspension,
not workflow completion and not cancellation.

The workflow instance remains associated with its pinned workflow version.
The return action, actor, reason, timestamp and relevant scrutiny information
must be preserved. Applicant resubmission resumes the existing workflow
execution and preserves its history; it does not create a new workflow instance.

The engine's generic execution state is distinct from host application
lifecycle statuses. The host integration maps the generic waiting/resumption
events to its own business statuses.

### ADR-064 — Configurable resubmission assignment policy

**Status:** Accepted

A human-task node may configure how assignment is resolved after applicant
resubmission. Initial policy choices are:

- `previous_assignee`: return to the officer who issued the return.
- `node_assignment`: resolve assignment using the node's normal assignment
  strategy.
- `specific_assignee`: assign to a configured identity, subject to host
  authorization and applicable availability checks.

The default policy is `previous_assignee`. If that assignee cannot receive
the task, the configured fallback assignment policy applies. Exact
unavailability detection and fallback resolution contracts remain to be
specified before assignment implementation.

### ADR-065 — Registered action-handler extension point

**Status:** Accepted

The engine invokes actions through explicitly registered action handlers.
Workflow definitions reference stable registered action identifiers and
validated configuration; they must not supply arbitrary PHP class names or
executable code.

Handlers have explicit input/output contracts and declared execution
characteristics. The engine validates the current node, action availability,
capabilities and authorization before invocation. Handler failures are
recorded and processed through defined retry/recovery policies.

This action-handler registry is distinct from node-type registration:
a node type defines execution semantics, while an action handler implements
a specific operation that may be made available to a human-task node or
invoked by an action node.

### ADR-066 — Transactional state changes and outbox

**Status:** Accepted

When one workflow operation changes durable workflow state and schedules
an event or external side effect, the workflow state, relevant history and
outbox record must be committed atomically in the same database transaction.

Outbox dispatch and external side effects occur after commit through
background processing. Delivery is at-least-once; consumers and handlers
must use idempotency and deduplication where applicable. External network
calls and other non-transactional side effects must not execute inside
critical database transactions.

### ADR-067 — Reject ambiguous conditional routing

**Status:** Accepted

For an exclusive conditional-routing decision, evaluate all applicable
explicit conditions. Exactly one match selects its transition. No explicit
match selects the configured fallback, if present. No match and no fallback
produces a controlled routing error. More than one matching condition
produces an ambiguity error; the engine must not silently choose by
insertion order, database order or implicit priority.

Publication validation should detect provable configuration problems,
including provable overlaps where feasible. Runtime evaluation remains
authoritative because static validation cannot prove every possible
expression combination.

This decision does not define the expression language or authorize arbitrary
expressions. The expression-language choice remains open.

### ADR-068 — Human-task outcomes route by transition

**Status:** Accepted

A human task is completed with one named outcome, such as `approved` or
`rejected`. The outcome selects the next transition.

The following rules apply:

1. A `core.human_task` node lists its allowed outcomes in its configuration,
   e.g. `"outcomes": ["approved", "rejected"]`. Outcomes are lowercase
   identifiers.
2. Each outgoing transition of a human task names exactly one outcome in its
   configuration, e.g. `"outcome": "approved"`.
3. Publication requires every outcome to have exactly one outgoing transition
   and every outgoing transition to name a listed outcome (ADR-067).
4. The engine gives outcomes no built-in meaning. The graph decides whether an
   outcome leads to a terminal end node, another human task or an action
   (ADR-023, ADR-062).
5. Completing a human task records the outcome and the completing actor in
   the node execution output and advances the token in one transaction.
   A concurrent completion is rejected, not retried.

This decision does not cover reviewer assignment, authorization, multiple
reviewers or approval strategies (ADR-021, ADR-022), or return for
clarification (ADR-063). Those are designed separately.

### ADR-069 — Condition language v1

**Status:** Accepted

Conditional transitions use a small declarative JSON rule language,
resolving open item 8 of §12 for its first version (ADR-015, ADR-067).

A transition stores its rule in its configuration under `condition`:

```json
{ "condition": { "all": [
    { "field": "applicant.category", "operator": "equals", "value": "industrial" },
    { "field": "project.cost", "operator": "greater_than", "value": 5000000 }
] } }
```

The following rules apply:

1. A rule is either a comparison `{ "field", "operator", "value" }` or a group:
   `{ "all": [rules] }`, `{ "any": [rules] }` or `{ "not": rule }`.
2. A field is a dot path into the workflow instance's execution context data.
   Rules cannot read objects, call methods or access host models. The
   execution context is the configured snapshot the host stores (ADR-038).
3. Initial operators: `equals`, `not_equals`, `greater_than`,
   `greater_than_or_equal`, `less_than`, `less_than_or_equal`, `in`, `not_in`
   and `exists`.
4. Comparisons are strict: no type juggling, and ordering operators compare
   numbers only. A missing field makes a comparison false, except `exists`.
5. A rule may nest at most 5 levels and contain at most 50 comparisons.
   Publication rejects invalid or oversized rules.
6. Operators are defined in one place in the engine. New operators are added
   through a new decision and code; workflow JSON or configuration cannot
   define operators. Existing operators are never changed or removed, so a
   published rule keeps its meaning (ADR-018).

Routing for start and action nodes (ADR-067):

1. A node has either exactly one transition without a condition, or one or
   more exclusive transitions that each have a condition plus at most one
   fallback transition without a condition.
2. Exactly one matching condition selects its transition. No match selects
   the fallback. No match without a fallback, or more than one match, fails
   the workflow with a routing error.
3. Human-task transitions route by outcome (ADR-068) and cannot have
   conditions.

Recording evaluated conditions in execution history (ADR-067) is delivered
with the history model. Registered PHP condition handlers (ADR-015) are
deferred until a use case requires them.

### ADR-070 — Returned workflow status

**Status:** Accepted

Return for clarification (ADR-063) uses a dedicated `returned` workflow
instance status, separate from general suspension (ADR-028).

The following rules apply:

1. Any human task that is waiting can be returned. Returning requires an
   actor and a reason.
2. The current node execution ends with the `returned` status and records
   the actor, reason and time. No transition is followed; the execution
   token stays at the human task.
3. Only a returned workflow can be resubmitted. Resubmission requires an
   actor and enters the same human task again with a new node execution,
   which records the resubmitting actor and time. Earlier executions are
   preserved.
4. A returned workflow cannot be completed, resumed, run or recovered.
   It can be cancelled.
5. A future general suspension (ADR-028) uses its own status, so
   resubmission only ever continues a return.

Who receives the resubmitted task (ADR-064) is decided with assignment.
Recording returns and resubmissions as distinct history events (ADR-024)
is delivered with the history model.

### ADR-071 — Controlled loops

**Status:** Accepted

A workflow can send work back to an earlier node only through a transition
configured as a loop (ADR-013).

The following rules apply:

1. A transition becomes a loop by declaring `"max_iterations"` in its
   configuration: a whole number from 1 to 100. The loop can be followed
   exactly that many times in one workflow instance.
2. Cycle detection ignores loop transitions. Every cycle must pass through
   a loop transition; other cycles are rejected.
3. A loop must be selected by a human-task outcome (ADR-068) or by a
   condition (ADR-069). An unconditional loop is rejected.
4. A loop's target must be able to reach its source, so it points back to
   an earlier node.
5. Each node execution records the transition that led to it
   (`entered_via_transition_id`). The number of times a loop was followed is
   counted from these records, so nested loops are counted separately.
6. When a loop has reached its limit, a human task refuses that outcome and
   keeps waiting, so another outcome must be chosen. A loop selected by a
   condition fails the workflow with a routing error (ADR-067).
7. Every pass creates new node executions and earlier passes are preserved
   (ADR-012).

### ADR-072 — Workflow event recording v1

**Status:** Accepted

Implements the recording half of ADR-034, ADR-035 and ADR-066 for workflow
instances.

The following rules apply:

1. Every workflow event is written once to the append-only history table
   and once to the outbox table, with the same public ID, in the same
   transaction as the state change that caused it.
2. The first recorded events are `workflow.started`, `workflow.completed`,
   `workflow.failed`, `workflow.cancelled`, `human_task.waiting`,
   `human_task.completed`, `human_task.returned`, `human_task.resubmitted`
   and `transition.followed`. Event type values are stable identifiers and
   are never renamed.
3. `transition.followed` records the transition taken and the result of
   every condition evaluated to choose it (ADR-067).
4. Each return and resubmission is recorded as its own event with its
   actor (ADR-024).
5. When an action handler fails, only the exception class is recorded, not
   its message, because messages may contain personal data and history is
   permanent.
6. Events for assignment, version publication and instance migration
   (ARCHITECTURE §15) are added with those features.
7. Delivery from the outbox after commit is a separate step.

### ADR-073 — Outbox delivery v1

**Status:** Accepted

Implements the delivery half of ADR-034 and ADR-066.

The following rules apply:

1. The host schedules the `workflow:dispatch-outbox` command. It delivers
   pending outbox messages in batches until none are left.
2. Each message is dispatched as the Laravel event `WorkflowEvent`. Hosts
   listen to that one class and check its `type()`; new event types need no
   new classes.
3. A dispatcher reserves a batch in a short transaction, selecting rows
   with `FOR UPDATE SKIP LOCKED` and setting `reserved_until`. Listeners run
   after that transaction commits, never inside it.
4. A delivered message is marked with `dispatched_at`. A failed message
   counts the attempt, stores the exception class and message (at most 1,000
   characters) in `last_error`, and is retried after its reservation
   expires. The outbox is operational data, unlike permanent history
   (ADR-072).
5. After `outbox.max_attempts` attempts a message is left for inspection,
   and the command reports how many are left.
6. Delivery is at-least-once. If a listener fails, listeners that already
   ran see the event again on retry, so listeners must be idempotent.
   Slow work belongs in queued listeners.
7. Webhooks and pruning of dispatched messages are separate steps.

### ADR-074 — Task assignment v1

**Status:** Accepted

Implements ADR-021 and the first version of ADR-064 for human tasks.

The following rules apply:

1. Every human-task node configures a non-empty `assignees` list of
   targets, each `{"type": "...", "id": "..."}`. Publication rejects a
   human task without one (fail closed).
2. The host resolves targets to actor identifiers through the
   `AssigneeResolver` contract. The package default resolves only `user`
   targets, whose `id` is the actor identifier, and refuses every other
   type.
3. When a human task becomes active, its targets are resolved once and
   stored as task assignments: assignee, source target and resolution
   time. Later membership changes do not alter them. Each assignment
   records a `human_task.assigned` event.
4. If resolution returns nobody, the task waits without assignees and a
   `human_task.unassigned` event is recorded, so it can be reassigned once
   reassignment exists (ADR-025).
5. Only an actor with an active assignment can complete or return the
   task. With several assignees the first decision wins and the other
   assignments are cancelled. ALL and THRESHOLD strategies follow with
   ADR-022. Host authorization remains authoritative and runs first.
6. A resubmitted task is assigned by the node's `resubmission_assignment`
   policy (ADR-064): `previous_assignee` (default, the actor who returned
   it), `node_assignment` (resolve `assignees` again) or
   `specific_assignee` (resolve the configured `specific_assignee`
   target).
7. Availability is not checked in v1: the package cannot know who is
   unavailable. Availability detection and the ADR-064 fallback remain
   future work.

### ADR-075 — Task inbox v1

**Status:** Accepted

Hosts list the human tasks waiting for an actor through the `TaskInbox`
contract.

The following rules apply:

1. The inbox lists active task assignments of one assignee, oldest first.
   Decided, returned and cancelled tasks have no active assignment and do
   not appear.
2. Each entry carries the assignment, workflow instance, node execution and
   node IDs, the subject type and ID, the allowed outcomes and the
   assignment time.
3. Paging uses a cursor: the assignment ID of the last entry (keyset
   pagination), with at most 200 entries per page. An unknown cursor is
   rejected.
4. The query is a single join backed by an index on
   `(assignee, status, id)`.
5. The host decides whose inbox a user may read; public IDs are not
   authorization credentials.

### ADR-076 — Laravel package at the repository root

**Status:** Accepted

Amends the layout of ADR-001.

Composer and Packagist read only the `composer.json` at a repository's
root, so the Laravel package moves from `packages/laravel-workflow/` to the
repository root. The root `composer.json` is the package's own, with the
development tools in `require-dev`.

The following rules apply:

1. The repository remains a monorepo: future npm packages (the React editor
   and runtime components) live under `packages/`, and npm publishes them
   from there.
2. Files that only serve development (`tests/`, `docs/`, `.github/`, tool
   configuration, `composer.lock`) are marked `export-ignore`, so a host
   downloads only the runtime code.
3. Whether Blade integration ships inside the core package or as a separate
   Composer package is decided when it is built.

### ADR-077 — Designer API, workflow keys and version numbers

**Status:** Accepted

Resolves version numbering (ADR-058 rule 10) and the first REST API
contract (ADR-043, ADR-044) for building and publishing workflows.

**Workflow identity:**

1. A workflow definition has a `key` and a `name`. The key is a stable
   identifier for code and URLs (lowercase letters, digits and underscores,
   starting with a letter, at most 100 characters), unique across all
   definitions and never changed. The name is a display label of at most
   255 characters.
2. A workflow version has a `number`: 1, 2, 3… within its definition,
   assigned when the version is first stored and unique per definition.
3. A definition has at most one draft version at a time. A new draft
   starts as a copy of the definition's latest version, with new node and
   transition identifiers (ADR-059), or empty when there is none.

**HTTP API:**

1. Routes are registered from package configuration: they can be disabled,
   and their prefix (default `api/workflow/v1`) and middleware (default
   `web` and `auth`) can be changed.
2. Controllers are thin adapters over application use cases.
3. Every route checks a Laravel Gate the host defines: `workflow.view`,
   `workflow.edit` or `workflow.publish`. An undefined gate denies access,
   so the API fails closed (§19, ADR-041).
4. Errors use RFC 9457 Problem Details with a stable `code` and a
   `correlation_id`, taken from a valid `X-Request-Id` header or generated.
   Graph validation messages are returned because designers need them;
   stack traces and internal details are never returned.
5. A draft graph is saved whole, with the revision the client last read;
   a stale revision is a conflict.
6. When a route records an actor, the actor is the authenticated user's
   identifier as a string, the same value the default `user` assignee
   target uses (ADR-074).

### ADR-078 — Runtime API

**Status:** Accepted

Extends the REST API of ADR-077 to running workflows.

1. Starting a workflow by key uses the definition's published version with
   the highest number. Drafts and retired versions are never started. The
   instance stays pinned to that version.
2. A start request runs the workflow until it waits or ends, in the same
   request, as completing and resubmitting a task already do. A queued
   runner is future work.
3. Runtime routes check host-defined Gates that receive the business
   record as a `WorkflowSubject` (its type and ID), so hosts authorize by
   record. An object is passed rather than strings, so Laravel never
   mistakes a record type such as a model class for a policy:
   `workflow.start` (which also receives the workflow key),
   `workflow.inspect` (an instance and its history), `workflow.decide`
   (complete and return), `workflow.resubmit` and `workflow.cancel`.
   Undefined gates deny access.
4. Deciding requires both the host gate and the engine's own check that
   the actor is assigned to the task (ADR-074).
5. The task inbox lists only the authenticated actor's own tasks and needs
   no gate.
6. Conditions the API can reach are reported with specific exceptions,
   which keep their former base classes for existing callers.

### ADR-079 — Editor layout storage

**Status:** Accepted

Implements ADR-047 for the visual designer.

1. Each workflow version has at most one layout: node positions keyed by
   node ID, and the canvas viewport. It is stored apart from the graph.
2. Saving a layout never creates a version or changes the version
   revision, and it is allowed on published and retired versions, because
   positions are not business rules.
3. A saved layout may only name nodes of its version. Reading a layout
   leaves out positions of nodes the graph no longer has.
4. A new draft copies the previous version's layout, matched to the new
   node IDs.
5. The last saved layout wins; layouts are not revision-checked.
6. Nodes without a saved position are placed by the editor.

### ADR-080 — Human task titles and the assigned-to-me flag

**Status:** Accepted

Runtime screens need a readable name for a task, and must know whether the
current user may decide it, without deciding that themselves (ADR-045).

- A human task may configure an optional `title` (non-blank text, at most
  100 characters), checked at publication. The task inbox and instance
  responses return it; `null` when none is configured.
- An instance response's waiting task includes `assigned_to_me`: whether
  the logged-in user's actor ID (ADR-077) is among its active assignees.
  It only decides what a screen shows; every decision is still checked
  against the assignments (ADR-074) and the host's Gates.

### ADR-081 — Approval strategies for human tasks

**Status:** Accepted

Implements ADR-022 and the rejection part of ADR-023.

- A human task may configure `approval`: `{"strategy": "any"}` (the
  default: the first assignee decides), `{"strategy": "all", "outcome":
  "approved"}` or `{"strategy": "threshold", "outcome": "approved",
  "count": 2}` (2–100). The outcome must be one of the task's outcomes.
- Choosing the approval outcome is a vote: the assignee's assignment is
  completed with that outcome and `human_task.voted` is recorded. The task
  is decided when the votes reach the requirement, counted from the
  assignment records inside the same revision-checked save. ALL requires
  every assignee in the snapshot; THRESHOLD requires `count`.
- Any other outcome (for example `rejected`) is decided by the first
  assignee who chooses it. When the task is decided, the remaining active
  assignments are cancelled.
- A threshold above the number of assignees can never be met: the task
  keeps waiting (fail closed) and `human_task.approval_unreachable` is
  recorded so hosts can alert someone.
- A return for clarification by any assignee returns the whole task. A
  multi-approval task is always resubmitted to its node assignment, so
  every assignee votes again; publication rejects another
  `resubmission_assignment`.
- Each assignment stores the outcome its assignee chose (new `outcome`
  column). Instance responses include `waiting_task.approvals`
  (`required`, `received`), or `null` for single-decision tasks.

### ADR-082 — Reassignment and delegation of human tasks

**Status:** Accepted

Implements ADR-025 for single tasks. Amends DOMAIN_MODEL §4.13: in this
version a delegation is recorded on the task assignment itself, not as a
separate entity.

- Each assignment of a waiting task is a **seat**: an active or decided
  assignment. Moving a task moves a seat and never adds one, so a move
  cannot add a vote (ADR-022, ADR-081).
- **Reassignment** (`workflow.reassign` gate): an administrator moves an
  active seat from one person to another. The old assignment becomes
  `reassigned`; the new assignee decides as themselves.
- **Delegation** (`workflow.delegate` gate, which also receives the
  delegate): an assignee hands their own active seat to a delegate. The
  old assignment becomes `delegated`; the delegate's assignment records
  `on_behalf_of`, and their decisions are recorded with `on_behalf_of`. A
  delegate cannot delegate again.
- **Take back** (`workflow.decide` gate): the assignee reopens their seat
  while the delegate has not decided; the delegate's assignment is
  cancelled.
- **Add assignee** (`workflow.reassign` gate): an administrator adds a
  seat, for example when a threshold cannot be reached.
- A seat can only move to someone without a seat on the task. Each person
  has one assignment per task, so moving a task back to an earlier,
  undecided assignee reopens their assignment.
- Every move records an event with the actor and a required reason:
  `human_task.reassigned`, `human_task.delegated`,
  `human_task.delegation_revoked`, `human_task.assignee_added`. Reasons
  are visible to everyone who may inspect the instance.
- Standing delegations for a period ("all my tasks while I am on leave")
  are not part of this version.

### ADR-083 — Separation of duties for human tasks

**Status:** Accepted

Implements ADR-026 and the conflict-of-interest part of ADR-025.

- A human task may configure `separation_of_duties`:
  `{"exclude_starter": true, "exclude_deciders_of": ["<task ID>"]}`. Both
  are off by default. `exclude_deciders_of` must name other human tasks of
  the same version; a task cannot exclude its own earlier deciders in this
  version.
- `exclude_starter` excludes whoever started the workflow. Instances record
  it in `started_by` (new column; the API uses the logged-in user, PHP
  callers pass it to `start()`), and it is the actor of `workflow.started`.
  Instances without a known starter are not affected.
- `exclude_deciders_of` excludes everyone who chose an outcome on those
  tasks, including the assignee a delegate decided for.
- The engine checks the rules when it assigns the task (excluded people
  are left out and `human_task.assignee_excluded` is recorded with the
  rule), when a task is reassigned, delegated or given an extra assignee,
  and again before a decision. A refusal is `SeparationOfDutiesViolation`
  (HTTP 403 `separation_of_duties`).
- Conflicts that depend on host data (relatives, departments) stay in the
  host's gates, which already receive the record and, for delegation, the
  delegate. Host authorization remains authoritative.

### ADR-084 — Parallel branches and joins

**Status:** Accepted

Implements ADR-029. Amends DOMAIN_MODEL §4.14: there is no separate
BranchExecution aggregate; branches are execution tokens of the workflow
instance aggregate.

- Two node types: `core.parallel` (split) and `core.join`. A join's
  configuration is `{"policy": "all" | "any" | "threshold", "count": n}`;
  `all` is the default and `count` is only read for `threshold`.
- Splits form structured blocks, checked at publication: every connection
  of a split is `parallel` (and only those are), unconditional, at least
  two; every branch leads to one shared join; branches share no steps;
  nothing outside a block enters it; loops stay inside one branch; a
  threshold cannot exceed the branch count. Blocks may nest.
- At a split the engine starts one token per branch, each remembering the
  split's node execution (`split_node_execution_id`, new column), and parks
  the main token as waiting at the split. Branches run one after another
  within a run; a workflow waits when no token can run and a task or
  action waits.
- A branch reaching the join completes. When the arrivals reach the
  policy's count, the remaining branches (and any nested branches) are
  cancelled with their steps and assignments, `parallel.joined` is recorded,
  and the main token continues after the join. Join evaluation happens in
  the same revision-checked save, so it cannot continue twice.
- A failing action fails the workflow and cancels every other branch.
- Returning a task inside a branch returns the whole workflow; the other
  branches' tasks wait and cannot be decided until resubmission, which
  re-enters only the returned task.
- Task actions take an optional task (node) ID; it is required only when
  several tasks wait (`HumanTaskNotSpecified`).
- Branches always cancel after `any` or `threshold`; letting them finish is
  left for a later decision.
- Instance responses replace `waiting_task` with `waiting_tasks`, a list
  (empty while the workflow is not waiting), and every task route accepts
  an optional `node_id` (422 `task_not_specified` when it is needed). This
  amends the response shape of ADR-078, ADR-080 and ADR-081.

### ADR-085 — Blade components

**Status:** Accepted

Implements the Blade integration of ADR-045 and answers ADR-076 rule 3.

- The Blade components ship inside the core Composer package
  (`resources/views`, `src/View`), because Packagist reads only the
  repository root; a separate package would need its own repository.
- Two components: `<x-workflow::task-inbox />` and
  `<x-workflow::instance id="…" />`. They read through the existing
  application contracts (`TaskInbox`, `WorkflowInstanceReader`); the
  instance is shown only when the `workflow.inspect` Gate allows it.
- Actions are plain HTML forms with no JavaScript. They post to web routes
  (config `web`, default prefix `workflow`, middleware `web` and `auth`)
  that check the same Gates as the REST API, call the same service, and
  redirect back. The package's own exceptions become a message in the
  component; Gate denials stay HTTP 403.
- The first version covers deciding, returning, resubmitting and
  cancelling. Delegation, take back, reassignment and adding assignees
  stay in the REST API and React screen for now.
- Embedding the React designer from Blade is not provided; hosts mount it
  from their own JavaScript.

### ADR-086 — Task deadlines and outbox pruning

**Status:** Accepted

Implements the deadline and reminder part of ARCHITECTURE §17 and the
pruning left open by ADR-073 rule 7.

- A human task may configure `deadline: {"due": "<ISO 8601 duration>",
  "remind": "<duration>"}`. Durations are positive and calendar time;
  the reminder must come before the due time. Only human tasks may have a
  deadline. Publication rejects anything else.
- When a task becomes active, including after resubmission, its node
  execution stores `due_at` and `remind_at` (new columns, with
  `reminded_at` and `overdue_at`).
- `workflow:check-deadlines` records `human_task.reminder_due` and
  `human_task.overdue` once each, for waiting tasks of waiting workflows,
  in the same revision-checked save that marks them. A workflow changed
  meanwhile is retried on the next run.
- The engine records events only. Notifications, escalation and
  reassignment stay with the host's listeners; working-day calendars and
  automatic escalation are later decisions.
- `workflow:prune-outbox` deletes delivered outbox messages older than
  `outbox.prune_after_days` (default 30) in batches. Undelivered messages
  and the history (ADR-072) are never deleted.

### ADR-087 — PostgreSQL schema and install command

**Status:** Accepted (amends ADR-009)

Hosts such as CAARAS keep each area of their data in its own PostgreSQL
schema and reserve `public` for Laravel's own tables.

- `database_schema` (`WORKFLOW_DB_SCHEMA`) puts every package table in that
  schema: `{schema}.{prefix}{name}`. With a schema the prefix may be empty,
  giving `workflow.instances`. Schema and prefix are validated identifiers.
- Schemas are PostgreSQL only; a schema configured on another database is
  refused with a clear error.
- `TablePrefix::fromConfig()` is the one place that builds the start of a
  table name, used by the migrations and `WorkflowModel::getTable()`.
  Constraint names built from table names drop the schema's dot.
- A migration dated before all others creates the schema
  (`CREATE SCHEMA IF NOT EXISTS`); its rollback leaves the schema in place.
- `php artisan workflow:install` asks for the schema and prefix on
  PostgreSQL, writes `WORKFLOW_DB_SCHEMA` and `WORKFLOW_TABLE_PREFIX` to
  `.env` after confirmation, and offers to migrate. It never moves existing
  tables: the schema and prefix are chosen before the first migration.
- `migrate:fresh` and `db:wipe` only clear schemas on the connection's
  `search_path`, so hosts add the workflow schema there.

### ADR-088 — Roles from the host's tables

**Status:** Accepted (extends ADR-074)

Hosts already keep roles in their own tables, and designers should pick
roles by name instead of typing JSON.

- The `roles` config names the host's roles table, its id column (saved in
  workflows) and its label column, and optionally a members table with its
  user and role columns. Names are validated identifiers; a table may be
  schema-qualified. The package never creates or changes these tables.
- Workflows store the role's id, as the user chose: role names differ
  between projects, the designer shows the label. Role ids must therefore
  be the same in every environment where a workflow is used.
- `RoleDirectory` lists the roles (`GET /roles`, `workflow.edit` gate,
  `meta.configured` false without a table). Publishing refuses a role
  target whose id is not in the table.
- With a members table the default resolver assigns a role task to every
  linked user; otherwise "role" targets still need the host's own
  resolver, which always takes precedence (e.g. jurisdiction).
- `workflow:install` asks for the tables and columns, checks that they
  exist, and saves them in `.env`. Without a roles table it assigns people
  only.
- spatie/laravel-permission support is a later decision.

### ADR-089 — Decision node

**Status:** Accepted

Human task transitions route by outcome only, so choosing a path by data
right after a task (e.g. by water spread area after SDLC) needed a
duplicated task or a dummy action.

- `core.decision` does no work: it completes at once and follows its
  outgoing transitions with the existing condition rules (ADR-061).
- A decision needs at least one conditional transition and exactly one
  fallback, so it can never get stuck; `transition.followed` records the
  conditions it evaluated.
- The designer offers it in the palette; conditions stay in the JSON box on
  each connection.

## 12. Decisions requiring future review

The following details remain open and must be finalized before the relevant implementation begins:

1. Exact node configuration schemas and handler input/output contracts.
2. Final database table structure and indexes.
3. Final public PHP service contracts.
4. Final REST API resource and endpoint contracts.
5. Exact workflow schema format and schema versioning policy.
6. Exact migration mapping and rollback contracts.
7. Exact default retention periods and archival policies.
8. Expression-language implementation and supported operators/functions
   (first version decided in ADR-069).
9. Exact resubmission fallback and assignee-availability resolution contracts.
10. Multi-tenancy architecture, if required in a future release.

These are not permission to make undocumented assumptions. Record each important choice before implementing it.

## 13. Decision governance

When a confirmed decision changes:

1. Create a new ADR or superseding decision.
2. Explain the reason for the change.
3. Identify affected architecture, contracts, data and compatibility.
4. Document migration or upgrade requirements.
5. Update `ARCHITECTURE.md` where necessary.

Never silently rewrite the historical rationale for an earlier decision.

---

**End of decision records.**
