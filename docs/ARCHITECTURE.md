# Laravel Workflow Engine — System Architecture

**Status:** Initial architecture baseline
**Project:** Laravel Workflow Engine
**Visual product:** Laravel Workflow Studio
**Architecture style:** Modular architecture with selective Hexagonal Architecture principles
**Document version:** 0.2.0

---

## 1. Purpose

Laravel Workflow Engine is an extensible, graph-based workflow execution engine for Laravel applications.

It enables host applications to define, publish, execute, monitor and version complex business workflows without embedding workflow-specific logic into their application code.

The engine is intended for business processes involving:

- Multi-level scrutiny and approval.
- User, role and team assignments.
- Conditional transitions.
- Parallel reviews and synchronization.
- Application correction and resubmission.
- SLA monitoring and escalation.
- Workflow suspension and cancellation.
- Version management and controlled migration.
- Auditable execution history.

The initial product will consist of an independently installable Laravel package, a React-based visual workflow designer, reusable React runtime components and lightweight Blade integrations.

## 2. Architectural goals

The system must provide:

1. Multiple independent workflow definitions.
2. Immutable published workflow versions.
3. Graph-based execution from the beginning.
4. Sequential, conditional and parallel execution.
5. Configurable approval and rejection policies.
6. Explicit user, role and team assignments.
7. Configurable reviewer delegation.
8. Separation-of-duties enforcement.
9. Transaction-safe workflow transitions.
10. Durable asynchronous execution and recovery.
11. Append-only audit history.
12. Transactional event delivery.
13. Host-managed authentication and authorization integration.
14. Optional REST API and frontend integrations.
15. Database portability across PostgreSQL, MySQL and SQLite.
16. Extensible node handlers and integration adapters.

## 3. High-level system architecture

```mermaid
flowchart TD
    HOST[Host Laravel Application]
    REACT[React Workflow Studio]
    BLADE[Blade Integration]
    API[Optional REST API]

    APP[Application Services]
    DOMAIN[Workflow Domain]
    EXEC[Graph Execution Engine]

    DB[(Host Application Database)]
    QUEUE[Laravel Queue]
    OUTBOX[Transactional Outbox]
    EXT[External Integrations]

    REACT --> API
    BLADE --> API
    HOST --> APP
    API --> APP

    APP --> DOMAIN
    DOMAIN --> EXEC
    EXEC --> DB
    APP --> DB

    DB --> OUTBOX
    OUTBOX --> QUEUE
    QUEUE --> EXT
    QUEUE --> EXEC
```

The host Laravel application owns business data, authentication, users, roles, teams and application-specific authorization.

The workflow package owns workflow definitions, execution state, assignments, approvals, history and workflow-related infrastructure.

The React and Blade integrations communicate with the same backend application services and API contracts.

## 4. Package boundaries

The repository follows a monorepo structure with independently maintainable package boundaries.
The Laravel package lives at the repository root, so Composer can install it (ADR-076).

```text
src/ config/ database/ tests/     Laravel core package
packages/
    workflow-editor-react/
    workflow-react/
    workflow-blade/

apps/
    laravel-demo/
    react-demo/

schemas/
docs/
examples/
.github/
```

### 4.1 Laravel core package

Repository root (ADR-076).

Responsibilities:

- Workflow definition management.
- Version management.
- Graph validation.
- Workflow execution.
- Execution token management.
- Assignment resolution.
- Approval policies.
- Conditional evaluation.
- Parallel branch coordination.
- Migration and recovery.
- Audit and history.
- Events and transactional outbox.
- Notification orchestration.
- REST API integration.
- Laravel service provider and configuration.

### 4.2 React workflow editor

`packages/workflow-editor-react/`

Responsibilities:

- Visual graph designer.
- Node library.
- Drag-and-drop.
- Connection management.
- Node properties panel.
- Graph validation feedback.
- Workflow preview and simulation interfaces.
- Draft revision management.
- Version management.

React Flow (`@xyflow/react`) is the proposed canvas foundation.

### 4.3 React runtime components

`packages/workflow-react/`

Responsibilities:

- Workflow progress.
- Workflow timeline.
- Approval panel.
- Reviewer task list.
- Workflow actions.
- Assignment information.
- Workflow history.
- Status indicators.

### 4.4 Blade integration

Ships inside the core package (`resources/views`, `src/View`; ADR-085).

Responsibilities:

- Blade components.
- Laravel view integration.
- Lightweight workflow progress and status components.
- Approval and action interfaces.
- Optional embedding of the React designer.

Frontend packages must never implement authoritative workflow execution rules.

## 5. Internal Laravel architecture

The core package follows a modular architecture.

```text
src/
├── Workflow/
├── Definition/
├── Versioning/
├── Execution/
├── Assignment/
├── Approval/
├── Migration/
├── Audit/
├── Notification/
├── Shared/
├── Infrastructure/
└── Laravel/
```

### 5.1 Domain layer

Contains business concepts and invariants.

Examples:

- WorkflowDefinition
- WorkflowVersion
- WorkflowNode
- WorkflowTransition
- WorkflowInstance
- NodeExecution
- ExecutionToken
- WorkflowAssignment
- ApprovalDecision

The domain layer must not depend unnecessarily on Laravel, HTTP controllers or Eloquent models.

### 5.2 Application layer

Coordinates use cases.

Examples:

- CreateWorkflow
- PublishWorkflow
- StartWorkflow
- ExecuteTransition
- ApproveStage
- RejectStage
- ReturnApplication
- AssignReviewer
- MigrateWorkflowInstance
- SuspendWorkflow
- ResumeWorkflow
- CancelWorkflow

### 5.3 Infrastructure layer

Implements technical concerns:

- Database persistence.
- Laravel queue integration.
- Transactional outbox.
- Event dispatching.
- Notification adapters.
- External integrations.
- Execution recovery.
- Monitoring.

### 5.4 Laravel integration layer

Provides:

- Service providers.
- Configuration.
- Artisan commands.
- Optional API routes.
- Middleware integration.
- Laravel events and jobs.
- Migration registration.

Abstractions should be introduced only when they provide meaningful extensibility, testability or dependency isolation.

## 6. Workflow definition model

A workflow is a directed graph containing nodes and transitions.

Core concepts:

- Workflow definition.
- Workflow version.
- Workflow node.
- Workflow transition.
- Node configuration.
- Conditional rules.
- Assignment configuration.
- Approval configuration.

### 6.1 Initial core node types

The initial workflow model uses four core node types:

- **Start (`core.start`):** the single entry point of a published workflow version.
- **Human task (`core.human_task`):** work requiring an authorized human actor.
  Its versioned configuration may define the responsible role or assignment
  target, capabilities, available actions, SLA and resubmission assignment
  policy.
- **Action (`core.action`):** invokes an explicitly registered action handler
  without requiring a human task to be performed at that node.
- **End (`core.end`):** represents a terminal workflow outcome.

CAA-specific stages such as Junior Clerk review, additional scrutiny,
Member Secretary review or Director approval are configured instances of
human-task nodes. They are not separate engine node types.

Conditional routing is expressed by transitions, not by creating a separate
condition node. Notifications, document generation and similar operations
are provided through registered action handlers rather than requiring a
new node type for each operation.

The node-type registry may be extended by trusted package integrations, but
new node types require explicit execution semantics and a separate design
decision. Workflow JSON must never instantiate arbitrary PHP classes.

Parallel split/join execution uses two further node types, `core.parallel`
and `core.join`, in structured blocks (ADR-084).

## 7. Editor document and runtime definition

Two representations must remain separate.

### 7.1 Editor document

Contains:

- Node positions.
- Canvas viewport.
- Visual layout.
- Selection-independent editor metadata.
- Optional presentation information.

Visual layout changes must not create new business workflow versions.

### 7.2 Runtime definition

Contains:

- Node identities and types.
- Transition connections.
- Conditions.
- Assignments.
- Approval policies.
- Execution configuration.
- Versioned handler references.

The backend validates and compiles the runtime definition before publication.

The editor is not a security boundary.

## 8. Workflow versioning

Published workflow versions are immutable.

A new business-rule change creates a new version.

Version selection supports:

- Submission-time selection.
- Processing-time selection.
- Explicit version selection.
- Effective-date default selection.

Every workflow instance is pinned to its selected published version.

The final decision authority is configured by the workflow graph rather
than hardcoded to a CAA role or officer title. A later published version
may designate a different human-task node as the final decision node;
existing instances continue on their pinned version.

Effective periods must not overlap for the same workflow definition.

Existing instances continue using their original version unless an explicit migration is performed.

Version migration must preserve execution history and pending work.

## 9. Graph execution architecture

The execution engine uses a hybrid token-based model with relational persistence.

### 9.1 Execution concepts

**Workflow instance**

Represents one execution of a workflow definition for a host application business subject.

**Node execution**

Represents one runtime execution of a node definition.

The same node may execute multiple times during controlled loops.

**Execution token**

Represents an active execution path through the graph.

**Branch**

Represents an independent execution path created by a split.

**Join**

Synchronizes incoming branches according to a configured policy.

### 9.2 Token lifecycle

```mermaid
flowchart TD
    CREATED[Token Created]
    READY[Ready]
    RUNNING[Executing Node]
    WAITING[Waiting]
    TRANSITION[Evaluate Transitions]
    COMPLETE[Completed]
    FAILED[Failed]
    CANCELLED[Cancelled]

    CREATED --> READY
    READY --> RUNNING
    RUNNING --> WAITING
    RUNNING --> TRANSITION
    TRANSITION --> READY
    TRANSITION --> COMPLETE
    RUNNING --> FAILED
    WAITING --> CANCELLED
```

Token creation and movement must be transaction-safe and idempotent.

### 9.3 Transition evaluation

Transitions connect nodes and may be unconditional or conditional. A
fallback transition is evaluated only when no explicit conditional
transition matches.

For an exclusive conditional-routing decision:

- Exactly one matching condition selects that transition.
- No matching condition selects the configured fallback, if present.
- No matching condition and no fallback produces a controlled routing error.
- More than one matching condition produces an ambiguity error.

The engine must not resolve ambiguity through insertion order, database
order or implicit priority. Record the evaluated conditions, selected
transition or routing error in execution history.

Other transition modes, including inclusive and parallel selection, remain
subject to their separately defined semantics. They must not be conflated
with exclusive conditional routing.

### 9.4 Parallel execution

Parallel splits create independent tokens.

Join policies:

- ALL.
- ANY.
- THRESHOLD.

Join evaluation must be atomic to prevent duplicate continuation.

Splits and joins form structured blocks, branches run one after another
within a run, and remaining branches are cancelled once a join completes
(ADR-084).

### 9.5 Controlled cycles

Arbitrary graph cycles are rejected during validation.

Supported cycles must use explicit return or loop mechanisms with:

- Termination conditions.
- Iteration limits.
- New node execution identities.
- Preserved iteration history.

Loop transitions, their limits and their validation are defined in ADR-071.

## 10. Conditional rule architecture

The engine uses declarative JSON rules and registered PHP condition handlers.

Supported logical operations:

- all.
- any.
- not.

Conditions support validated operators and explicitly allowed context fields.

Security requirements:

- No PHP eval.
- No arbitrary class execution.
- No unrestricted property traversal.
- Bounded nesting and evaluation complexity.
- Type validation.
- Versioned rule language.
- Backend-authoritative evaluation.

The first version of the rule language, its operators and its routing rules
are defined in ADR-069.

## 11. Assignment and approval architecture

### 11.1 Assignment targets

Supported targets:

- Individual users.
- Roles.
- Teams or departments.
- Combinations of these targets.

### 11.2 Assignment resolution

Use hybrid snapshot resolution.

When a stage becomes active, resolve configured targets into concrete reviewer assignments.

Record:

- Original target.
- Actual assigned identity.
- Resolution source.
- Resolution timestamp.
- Assignment history.

Membership changes do not silently change existing assignments.

The first version of assignment is defined in ADR-074.
Hosts list an actor's waiting tasks through the task inbox (ADR-075).

### 11.3 Human-task outcomes

A human task is completed with one named outcome configured on the node,
such as `approved` or `rejected`. Each outcome selects exactly one outgoing
transition (ADR-068).

### 11.4 Approval strategies

Support:

- ANY.
- ALL.
- THRESHOLD.

Approval and rejection semantics are independently configurable.

The engine calculates outcomes from authoritative assignment records within a transaction.

### 11.5 Delegation

Support configurable reviewer delegation.

Record the original assignee, delegate, actor, reason, effective period and decisions.

Delegation must not create an additional approval vote.

### 11.6 Separation of duties

Support configurable conflict-of-interest restrictions.

Evaluate restrictions during assignment resolution and immediately before sensitive actions.

Human tasks configure workflow-defined rules (excluding the starter and the
deciders of earlier tasks); host-specific conflicts stay in host gates
(ADR-083).

## 12. Return and resubmission architecture

A return for applicant clarification is a non-terminal suspension. It is
not workflow completion and is distinct from cancellation.

The return operation records the actor, reason, timestamp and relevant
scrutiny information. The workflow instance remains pinned to its selected
published workflow version. Applicant resubmission resumes the existing
workflow execution and preserves its history; it does not create a new
workflow instance.

Each human-task node may configure its resubmission assignment policy:

- `previous_assignee` (default): return to the officer who issued the return.
- `node_assignment`: resolve through the node's normal assignment strategy.
- `specific_assignee`: resolve to a configured identity, subject to host
  authorization and applicable availability checks.

If the previous assignee cannot receive the task, the configured fallback
assignment policy applies. The exact availability and fallback resolution
contracts remain to be specified.

A returned workflow has the dedicated `returned` status (ADR-070).

Re-entering a node creates a new NodeExecution rather than overwriting
earlier history. The host application maps generic workflow waiting and
resumption events to its own business lifecycle statuses.

## 13. Database architecture

Workflow tables live in the host Laravel application's database and default configured connection.

The package does not create or modify host business tables.

Initial database ownership includes:

- Workflow definitions.
- Workflow versions.
- Workflow nodes.
- Workflow transitions.
- Workflow instances.
- Node executions.
- Execution tokens.
- Branch and join state.
- Assignments.
- Approvals.
- History.
- Migrations.
- Outbox events.

### 13.1 Storage strategy

Use hybrid relational and JSON storage.

Relational storage:

- Definitions.
- Versions.
- Nodes.
- Edges.
- Instances.
- Executions.
- Tokens.
- Assignments.
- Approvals.
- Audit records.

JSON storage:

- Node-specific configuration.
- Validated conditional rules.
- Optional metadata.
- Editor layout documents.

Core relationships must use relational integrity.

### 13.2 Identifiers

Use:

- BIGINT internal primary keys.
- UUIDv7 or ULID public identifiers.

The final public identifier format will be selected during implementation.

### 13.3 Table naming

Default prefix:

`workflow_`

Optional configuration allows host applications to choose another prefix before migrations are installed.

### 13.4 Database compatibility

Official production database targets:

- PostgreSQL.
- MySQL.
- SQLite.

Use portable Laravel database abstractions.

Database-specific concurrency implementations must account for locking differences.

JSON columns do not preserve object key order on every database: MySQL
reorders keys. Code must never depend on the order of keys read back from
JSON configuration, context, output or event data.

## 14. Transaction and concurrency architecture

Workflow operations are transaction-aware.

The package participates in an existing host transaction or creates a transaction when called independently.

Important operations must atomically persist:

- Workflow state.
- Node execution changes.
- Token movement.
- Assignments.
- Approval decisions.
- History.
- Outbox records.

Concurrency uses:

- Pessimistic locking where supported.
- Optimistic version checks.
- Unique database constraints.
- Idempotency keys.
- Short transactions.
- Safe retry behavior.

SQLite requires a compatible concurrency strategy because its locking behavior differs from PostgreSQL and MySQL.

## 15. Event and outbox architecture

Use Laravel events, optional webhooks and a transactional outbox.

Initial domain events:

- WorkflowStarted.
- WorkflowStageAssigned.
- WorkflowStageApproved.
- WorkflowStageRejected.
- WorkflowReturned.
- WorkflowResubmitted.
- WorkflowCompleted.
- WorkflowVersionPublished.
- WorkflowInstanceMigrated.

Workflow state, audit history and outbox records must commit in the same database transaction.

The events recorded so far and how they are stored are defined in ADR-072.
How they are delivered after commit is defined in ADR-073.

The dispatcher publishes events after commit. Workflow state, relevant
history and outbox records are committed atomically. External side effects
are processed after commit and must not execute inside critical database
transactions.

Delivery is at-least-once, not exactly-once.

Consumers must support deduplication.

Webhooks require signed requests, replay protection, retry policies and SSRF protections.

## 16. Asynchronous execution and recovery

The execution model supports synchronous and asynchronous nodes.

Asynchronous execution uses:

- Durable execution records.
- Worker leases.
- Retry policies.
- Timeouts.
- Idempotency.
- Recovery processes.
- Failed-execution inspection.

Expired leases do not automatically prove an operation failed.

External operations require idempotency or reconciliation before retrying.

### Queue categories

- Critical.
- Execution.
- Notifications.
- Outbox.
- Maintenance.

Queue names and connections are configurable.

No mandatory Redis dependency is introduced.

## 17. SLA and notification architecture

SLA configuration may include:

- Assignment deadlines.
- Reminders.
- Escalations.
- Expiry.
- Reassignment.
- Abstention behavior.

SLA processing must be durable and idempotent.

Deadlines and reminders record events that hosts act on (ADR-086);
escalation, expiry and working-day calendars are not built yet.

Notification delivery uses adapters.

Initial integrations:

- Laravel Notifications.
- Database notifications.
- Email.
- Host-defined channels.
- Webhooks.

Notification failure must never reverse workflow execution.

## 18. Subject and document integration

The host application owns business records and files.

Workflow instances reference business subjects using:

- subject_type.
- subject_id.

The package stores only explicitly configured workflow context snapshots.

The package uses a document adapter to reference host-managed files.

Missing or deleted subjects must not automatically authorize workflow actions.

Workflow history must not cascade-delete by default.

## 19. Authorization and security

Authentication is host-managed.

The package exposes authorization contracts and workflow-specific checks.

Every sensitive action must verify:

1. Authenticated actor.
2. Workflow and stage state.
3. Assignment or delegation eligibility.
4. Approval and conflict-of-interest policies.
5. Host application authorization.
6. Relevant ownership and access boundaries.

Never trust frontend-provided authorization claims.

Use secure defaults and fail closed when required context is unavailable.

## 20. API architecture

The REST API is optional and configurable.

Initial route prefix:

`/api/v1/`

The package's default prefix is `api/workflow/v1`, so it does not clash with
a host application's own API; it is configurable (ADR-077).

API controllers are adapters over application services.

Host applications may disable package routes and implement their own controllers.

Use:

- Consistent success responses.
- RFC 9457 Problem Details for errors.
- Stable error codes.
- Appropriate HTTP status codes.
- Correlation IDs.
- Pagination and filtering.
- OpenAPI documentation.

## 21. Observability

The package provides:

- Structured logging.
- Workflow and execution identifiers.
- Correlation IDs.
- Execution metrics.
- Queue health checks.
- Outbox diagnostics.
- Failure inspection.
- Authorized recovery operations.
- OpenTelemetry-compatible integration points.

Monitoring interfaces remain optional.

## 22. Configuration and extensibility

Use layered configuration.

**Package configuration**

Global Laravel settings and infrastructure defaults.

**Workflow configuration**

Versioned business rules and execution settings.

**Host configuration**

Authentication, authorization, identity, assignment, document, notification and tenancy adapters.

Custom node types and action handlers must be explicitly registered.

A node type defines execution semantics; an action handler implements a
specific operation referenced by a stable registered action identifier.
Workflow definitions must not provide arbitrary PHP class names or executable
code. Handler input/output contracts and execution characteristics must be
validated. The engine checks node state, configured capabilities and host
authorization before invocation.

Do not trust class names supplied through workflow JSON.

## 23. Drafts and publishing

Drafts use revision numbers and optimistic concurrency.

Stale draft updates must be rejected.

Published workflow versions are immutable.

Publishing requires strict backend validation.

Workflow simulation must not trigger real external side effects by default.

## 24. Import and export

Provide a versioned workflow package format.

Include:

- Workflow metadata.
- Schema version.
- Nodes and transitions.
- Validated configuration.
- Handler dependencies.
- Optional editor layout.
- Manifest and integrity checksum.

Import requires compatibility validation, preview and conflict detection.

Secrets and environment-specific credentials must not be exported.

Workflow instances and execution history are excluded from ordinary definition exports.

## 25. Data retention and archival

Support configurable data lifecycle management:

- Active.
- Archived.
- Retention and disposal.

Support legal holds, archival adapters, integrity verification and authorized retrieval.

Retention periods are configured by the host application.

## 26. Localization

Support layered localization.

- Laravel translation files.
- Workflow display-name translations.
- Recipient-language notification templates.
- React translation resources.
- Host-managed business-content translations.

Machine identifiers remain language-independent.

## 27. Testing and quality

Testing layers:

- Unit.
- Integration.
- Feature.
- Concurrency.
- Security.
- Database compatibility.
- Frontend.
- End-to-end.
- Performance.

Proposed tooling:

- Pest.
- Orchestra Testbench.
- PHPStan or Larastan.
- TypeScript.
- React testing tools.
- GitHub Actions.

Real database engines must be used for meaningful concurrency testing.

## 28. Compatibility and releases

Use Semantic Versioning.

Coordinate compatibility across:

- Composer package.
- REST API.
- Workflow definition schema.
- React editor.
- Node handler contracts.

Support Laravel 12 and Laravel 13, with PHP 8.5 or newer.

All claimed combinations must be tested.

## 29. Deferred architecture decisions

The following decision remains intentionally open:

**Multi-tenancy**

The package will not prematurely commit to a specific tenant storage or isolation strategy.

Before enabling multi-tenancy, define:

- Tenant context resolution.
- Definition ownership.
- Execution isolation.
- Authorization boundaries.
- Database constraints.
- Tenant lifecycle.
- Cross-tenant administration.
- Optional PostgreSQL RLS.

Other detailed implementation choices may be refined through documented decisions and tests.

## 30. Architecture governance

The architecture is a living engineering document.

Changes that affect module boundaries, public contracts, data ownership, execution semantics or compatibility must be documented in `docs/DECISIONS.md`.

Every major architectural change should include:

- Context.
- Decision.
- Rationale.
- Consequences.
- Migration considerations.

The implementation must preserve the core principles established in this document.

---

**End of architecture document.**
