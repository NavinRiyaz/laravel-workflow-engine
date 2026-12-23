# Laravel Workflow Engine — Domain Model

**Status:** Proposed — updated with accepted architecture decisions; remaining sections pending review
**Related documents:** ARCHITECTURE.md, DECISIONS.md

**Document version:** 0.2.0
**Last updated:** 2026-12-22

## 1. Purpose

This document defines the domain model of Laravel Workflow Engine.

It establishes domain boundaries, aggregate responsibilities, entity
relationships, lifecycle concepts, business invariants and proposed
domain contracts.

It is the foundation for subsequent PHP domain implementation.

This document does not define database migrations, Eloquent models,
HTTP controllers or frontend implementation details.

The aggregate boundaries described here are proposed design decisions.
They must be reviewed before being treated as final implementation
commitments.

## 2. Architectural principles

1. Domain logic remains independent of Laravel infrastructure where practical.
2. Workflow definitions are separate from runtime executions.
3. Published workflow versions are immutable.
4. Runtime execution is persisted using relational state and execution tokens.
5. Workflow JSON cannot execute arbitrary PHP code or instantiate arbitrary classes.
6. Host applications remain authoritative for business data, authentication
   and host-level authorization.
7. Execution operations must be deterministic, transaction-safe and idempotent.
8. Historical execution records must not be silently overwritten.
9. Aggregate roots control their own consistency invariants.
10. Application services coordinate operations involving multiple aggregates.
11. Aggregate boundaries do not automatically define database transaction boundaries.
12. External side effects must not execute inside critical database transactions.

## 3. Domain modules

### 3.1 Definition

Responsible for logical workflow identity and workflow versions.

Initial concepts:

- WorkflowDefinition
- WorkflowVersion

### 3.2 Graph

Responsible for workflow structure and validation.

Initial concepts:

- WorkflowNode
- WorkflowTransition
- GraphValidator

Workflow nodes and transitions belong to a particular workflow version.

### 3.3 Versioning

Responsible for publication, version selection, effective periods
and controlled version migration.

### 3.4 Execution

Responsible for runtime workflow execution.

Initial concepts:

- WorkflowInstance
- NodeExecution
- ExecutionAttempt
- ExecutionToken
- BranchExecution
- ExecutionBranch

### 3.5 Assignment

Responsible for reviewer assignment resolution and delegation.

Initial concepts:

- WorkflowAssignment
- Delegation

### 3.6 Approval

Responsible for approval policies and recorded decisions.

Initial concepts:

- ReviewStage
- ApprovalDecision
- ApprovalPolicy

### 3.7 Migration

Responsible for explicitly authorized migration of running instances
between published workflow versions.

Migration is initially an application-level operation coordinated
through the WorkflowInstance aggregate.

### 3.8 Context

Responsible for subject references, configured snapshots,
versioned execution context and milestone snapshots.

Context is initially managed within the WorkflowInstance aggregate.

## 4. Aggregate roots and entity responsibilities

### 4.1 WorkflowDefinition

**Classification:** Aggregate root.

Represents the logical identity of a workflow independently of its versions.

Responsibilities:

- Identify a workflow independently of its versions.
- Maintain its lifecycle.
- Provide the logical association for workflow versions.
- Preserve the identity of retired workflows.

A definition has a `key`, a stable identifier for code and URLs that never
changes, and a display `name` (ADR-077).

Invariants:

- A workflow definition has a stable logical identity.
- Its key is unique across all definitions.
- Published definitions must be retired rather than silently deleted.
- Definition identity must remain distinct from version identity.

### 4.2 WorkflowVersion

**Classification:** Aggregate root.

Represents a particular version of workflow business rules.

Owned entities:

- WorkflowNode
- WorkflowTransition

Responsibilities:

- Identify a specific workflow version.
- Contain its runtime graph.
- Record publication and effective-period information.
- Support deterministic version selection.
- Enforce graph consistency before publication.

Invariants:

- Draft versions may be modified.
- Published versions are immutable.
- Business changes require a new version.
- Effective periods must not overlap for the same definition.
- Running instances remain pinned to their selected version unless explicitly migrated.
- Nodes and transitions must belong to the same workflow version.
- Published graph definitions must satisfy graph validation rules.
- Each version has a number, unique within its definition and assigned
  when the version is first stored (ADR-077).
- A definition has at most one draft version at a time.

WorkflowVersion is independently addressable even though it belongs
to a logical WorkflowDefinition.

### 4.3 WorkflowNode

**Classification:** Entity owned by WorkflowVersion.

Represents a node definition inside a workflow version.

Responsibilities:

- Identify the node within its workflow version.
- Declare its registered node type.
- Store validated node configuration.
- For human-task nodes, store assignment, capability, action, SLA and
  resubmission assignment configuration.

Initial core node types are `core.start`, `core.human_task`, `core.action`
and `core.end`.
CAA officer titles and scrutiny levels are configured human-task instances,
not engine node types. Conditional routing belongs to transitions.

Invariants:

- A node definition must not contain runtime execution state.
- Only explicitly registered node types and action handlers may execute.
- Workflow configuration cannot instantiate arbitrary PHP classes or supply
  executable PHP code.
- Node configuration must be validated before publication.
- Node identity and execution occurrence identity are distinct.
- A published version has exactly one start node and valid terminal end nodes.

Each node has a globally unique UUIDv7 identifier. A node copied into
another workflow version receives a new identifier. Cross-version
correspondence is maintained through explicit migration mappings,
as defined in ADR-060.

### 4.4 WorkflowTransition

**Classification:** Entity owned by WorkflowVersion.

Represents a directed connection between nodes.

Responsibilities:

- Identify source and destination nodes.
- Declare transition evaluation type.
- Store validated conditions and fallback configuration.

Transitions may be unconditional, conditional or a configured fallback.
Other transition modes, including inclusive and parallel selection, require
their own explicit semantics and are not implied by exclusive routing.

For exclusive conditional routing, exactly one matching condition is
required. No match uses the fallback if configured; multiple matches are
an ambiguity error. No match without a fallback is a controlled routing error.

Invariants:

- Source and destination nodes must belong to the same workflow version.
- Transition evaluation must be deterministic.
- Ambiguous conditional routing must never be resolved by implicit priority
  or storage/insertion order.
- Evaluation results must be recorded for relevant execution history.
- Arbitrary unbounded graph cycles are rejected.
- Controlled loops require termination conditions and iteration limits.

### 4.5 Registered action-handler contract

**Classification:** Extension contract, not a workflow aggregate.

An action handler is registered by trusted host/package integration and
referenced from workflow configuration by a stable action identifier.

Responsibilities:

- Declare and validate its input contract.
- Execute the defined operation.
- Return a declared result or failure.
- Declare relevant execution characteristics for synchronous/asynchronous
  handling and retry/recovery.

Invariants:

- Workflow configuration references registered identifiers, not arbitrary
  PHP class names.
- Handler invocation is subject to node state, configured capabilities and
  host authorization.
- External side effects do not run inside critical database transactions.
- Retryable side effects require idempotency or an explicit reconciliation
  strategy.

### 4.6 WorkflowInstance

**Classification:** Aggregate root.

Represents one runtime execution associated with a host application subject.

Responsibilities:

- Reference the selected workflow definition and version.
- Track execution lifecycle.
- Maintain association with the host business subject.
- Own workflow context and configured snapshots.
- Preserve workflow migration history.
- Coordinate instance-level lifecycle operations.

Invariants:

- An instance references one selected workflow version at a time.
- The selected version must be valid when the instance starts.
- The instance remains pinned to its selected version unless explicitly migrated.
- Migration must be authorized and auditable.
- Cancellation is terminal.
- Suspension is reversible.
- Return for applicant clarification is a non-terminal suspension.
- Applicant resubmission resumes the existing instance and preserves its
  pinned workflow version and execution history.

Internal concepts:

- SubjectReference
- SubjectSnapshot
- ExecutionContext
- MilestoneSnapshot
- WorkflowMigration record

The instance aggregate does not need to load every historical
snapshot or execution record for each operation. Persistence and
loading strategies must control aggregate size.

### 4.7 NodeExecution

**Classification:** Aggregate root.

Represents one occurrence of executing a workflow node.

Responsibilities:

- Reference the workflow instance and node definition.
- Record execution lifecycle and outcome.
- Preserve retry and recovery metadata.
- Record execution history.
- Coordinate execution attempts.

Owned entities:

- ExecutionAttempt

Invariants:

- A NodeExecution belongs to exactly one workflow instance.
- Its node definition must belong to the instance's pinned workflow version.
- Re-entering a node creates a new NodeExecution.
- Previous executions must never be overwritten.
- A retry does not automatically create a new NodeExecution.
- Technical failure must remain distinguishable from business rejection.
- Retry limits and recovery rules must be enforced.

### 4.8 ExecutionAttempt

**Classification:** Entity owned by NodeExecution.

Represents one technical attempt to execute a node.

Responsibilities:

- Record attempt sequence.
- Record start and completion information.
- Record technical outcome and failure information.
- Preserve retry and recovery metadata.

Invariants:

- Every attempt belongs to exactly one NodeExecution.
- Attempts have a monotonically increasing sequence number.
- Completed attempts must not be silently rewritten.
- Retrying must follow the configured retry policy.
- An expired worker lease does not prove that an external operation failed.
- External operations must use idempotency mechanisms where supported.

### 4.9 ExecutionToken

**Classification:** Aggregate root.

Represents an execution path through the workflow graph.

Responsibilities:

- Track the current execution position.
- Coordinate token movement.
- Track ready, running, waiting and terminal states.
- Reference relevant execution records.
- Support controlled parallel execution.

Invariants:

- A token belongs to exactly one workflow instance.
- Token creation and movement must be transaction-safe and idempotent.
- Token movement must respect the instance's pinned workflow version.
- A token must not advance through an invalid transition.
- Token history must be preserved.

Parent-child token relationships and exact identity rules remain
subject to further execution-design review.

### 4.10 ReviewStage

**Classification:** Aggregate root.

Represents one review occurrence associated with a particular
NodeExecution.

Responsibilities:

- Coordinate reviewer assignments.
- Record approval decisions.
- Evaluate approval policies.
- Manage delegation.
- Determine review outcomes.

Owned entities:

- WorkflowAssignment
- ApprovalDecision
- Delegation

Invariants:

- A ReviewStage references one relevant NodeExecution.
- Assignments are resolved when the review stage activates.
- Membership changes must not silently rewrite existing assignments.
- Decisions must reference authoritative assignments.
- Approval outcomes must be calculated transactionally.
- Duplicate and conflicting decisions must be handled deterministically.
- Delegation must not automatically create an additional approval vote.

### 4.11 WorkflowAssignment

**Classification:** Entity owned by ReviewStage.

Represents a concrete reviewer assignment.

Responsibilities:

- Identify the assigned reviewer.
- Record assignment source and resolution time.
- Preserve assignment history.
- Provide the authoritative assignment identity for approval decisions.

Invariants:

- An assignment belongs to exactly one ReviewStage.
- Assignment snapshots must not be silently rewritten.
- Reviewer identity and delegated actor identity must remain distinguishable.

Implementation note (ADR-074): until review stages exist, the first version
is the `TaskAssignment` entity, owned by the human-task node execution it
was resolved for.

### 4.12 ApprovalDecision

**Classification:** Entity owned by ReviewStage.

Represents a reviewer's recorded decision.

Responsibilities:

- Reference the authoritative assignment.
- Record the decision and relevant metadata.
- Preserve decision history.
- Record whether the action was performed through an authorized delegation.

Approval strategies:

- ANY
- ALL
- THRESHOLD

Invariants:

- Approval outcomes are calculated from authoritative assignments.
- Decision submission must be authorized.
- Duplicate submissions must be handled according to an explicit policy.
- Historical decisions must not be silently overwritten.
- Approval and rejection behavior remain independently configurable.

### 4.13 Delegation

**Classification:** Entity owned by ReviewStage and associated with
a specific WorkflowAssignment.

Represents an authorized reviewer delegation or administrative reassignment.

In the current version (ADR-082) a delegation or reassignment is recorded
on the task assignment (`delegated`, `reassigned`, `on_behalf_of`) and in
the history; standing delegations for a period come later.

Responsibilities:

- Preserve original reviewer identity.
- Identify the delegate.
- Record authorization and reason.
- Record effective period and lifecycle information.
- Preserve delegation and revocation history.

Invariants:

- A delegation must reference an assignment in the same ReviewStage.
- Only authorized actors may create or revoke a delegation.
- Conflict-of-interest rules must be enforced.
- Expired or revoked delegations cannot authorize new decisions.
- A delegate does not automatically create an additional approval vote.
- Historical decisions must retain the identity of the actor and the
  assignment or delegation under which the decision was submitted.

### 4.14 BranchExecution

> **Amended by ADR-084:** branches are implemented as execution tokens of
> the workflow instance, each linked to the node execution of its split;
> there is no separate aggregate. The responsibilities below still apply.

**Classification:** Aggregate root.

Represents one parallel split occurrence and coordinates its branches
and join behavior.

Owned entities:

- ExecutionBranch

Responsibilities:

- Identify the parallel split occurrence.
- Record the expected branches.
- Coordinate branch arrivals.
- Evaluate join policies.
- Coordinate join completion.
- Preserve branch and join history.

Invariants:

- A BranchExecution represents exactly one split occurrence.
- Expected branches are established when the split is activated.
- Each branch has a stable identity within its split occurrence.
- A branch cannot report arrival more than once.
- Join completion must be idempotent.
- ALL, ANY and THRESHOLD join policies must be evaluated deterministically.
- Remaining branches must follow an explicit policy after join completion.
- Nested parallel splits create independent BranchExecution aggregates.
- Failure, timeout and cancellation must have defined join behavior.

BranchExecution references independently managed ExecutionToken
aggregates. It coordinates them through application services rather
than directly modifying their internal state.

### 4.15 ExecutionBranch

**Classification:** Entity owned by BranchExecution.

Represents one expected branch of a parallel split occurrence.

Responsibilities:

- Identify the branch within its BranchExecution.
- Reference its corresponding execution token.
- Track branch arrival and outcome.
- Preserve branch completion information.

Invariants:

- A branch belongs to exactly one BranchExecution.
- Branch identity must be stable within its split occurrence.
- Branch arrival must be idempotent.
- Branch state must follow the owning BranchExecution's join policy.

## 5. Aggregate boundaries and relationships

The initial proposed aggregate roots are:

1. WorkflowDefinition
2. WorkflowVersion
3. WorkflowInstance
4. NodeExecution
5. ExecutionToken
6. ReviewStage
7. BranchExecution

The following are internal entities or value concepts rather than
independent aggregate roots:

- WorkflowNode
- WorkflowTransition
- ExecutionAttempt
- WorkflowAssignment
- ApprovalDecision
- Delegation
- ExecutionBranch
- SubjectReference
- SubjectSnapshot
- ExecutionContext
- MilestoneSnapshot
- WorkflowMigration record

Aggregate roots reference other aggregates by identity.

Conceptual relationships:

- WorkflowVersion references its WorkflowDefinition.
- WorkflowInstance references its selected WorkflowDefinition and WorkflowVersion.
- NodeExecution references its WorkflowInstance and WorkflowNode.
- ExecutionToken references its WorkflowInstance and relevant execution records.
- ReviewStage references its WorkflowInstance and NodeExecution.
- BranchExecution references its WorkflowInstance and coordinates ExecutionToken identities.
- ExecutionBranch references its corresponding ExecutionToken.

These relationships are conceptual. Exact cardinalities, identifier
types and persistence mappings remain open design questions.

## 6. Transaction ownership and coordination

Aggregate boundaries define consistency ownership. They do not
automatically define database transaction boundaries.

An application use case coordinates operations involving multiple
aggregates.

The package must participate in an existing caller transaction or
create a transaction when appropriate.

Operations requiring coordinated consistency include:

- Starting a workflow.
- Submitting an approval decision.
- Advancing an execution token.
- Completing a parallel join.
- Cancelling an instance.
- Migrating an instance.

When an operation modifies multiple aggregates and requires atomic
consistency, the relevant changes must commit or roll back together.

Concurrency protection may use:

- Pessimistic locking.
- Optimistic version checks.
- Database uniqueness constraints.
- Idempotency keys.
- Safe retries.
- Short transactions.

Lock ordering and database-specific concurrency behavior must be
specified in the execution and persistence designs.

External network calls must not occur inside critical database
transactions.

Workflow state, audit history and transactional outbox records must
commit in the same database transaction when they represent the
same business operation.

External notifications, webhooks and other side effects are dispatched
after commit.

## 7. Application-level coordination

Application services coordinate cross-aggregate use cases.

Proposed operations include:

- StartWorkflow
- SuspendWorkflow
- ResumeWorkflow
- CancelWorkflow
- CompleteWorkflow
- ExecuteTransition
- SubmitApprovalDecision
- RejectReview
- ReturnApplication
- RecordBranchArrival
- CompleteParallelJoin
- MigrateWorkflowInstance

These operations must enforce authorization, transaction ownership,
concurrency and idempotency requirements.

Aggregate roots remain responsible for their own business invariants.

One aggregate must not directly modify another aggregate's internal
entities.

## 8. Context model

The workflow context consists of:

1. Subject reference.
2. Configured subject snapshot.
3. Versioned execution context.
4. Milestone snapshots.

The WorkflowInstance aggregate owns the workflow context lifecycle.

SubjectReference is a value concept identifying the host business
record.

The host application remains the source of truth for business data.

The workflow engine stores references and configured metadata,
not ownership of host business records.

Context snapshots preserve selected historical information.
They must not silently replace or overwrite historical snapshots.

Execution context updates must be versioned and support appropriate
conflict detection.

The engine must not load all historical snapshots for every workflow
instance operation.

## 9. Lifecycle concepts

### 9.1 Workflow version lifecycle

**Status:** Accepted — ADR-058.

States:

- **Draft:** Editable and not eligible for new workflow instance selection.
- **Published:** Immutable and eligible for new workflow instance
  selection when effective-period rules permit.
- **Retired:** Immutable and unavailable for new workflow instance
  selection.

Permitted transitions:

- Draft → Published
- Published → Retired

Draft versions may be deleted only when they have no dependent records.
Publication requires successful graph and configuration validation
and the required authorization.

Published and retired versions must never be modified or overwritten.
Retired versions cannot be reactivated.

Effective-period expiration is distinct from retirement. Retirement
does not automatically cancel or migrate existing instances. Existing
instances remain pinned to their selected versions unless explicitly
migrated through an authorized and auditable operation.

Version numbering remains an unresolved design decision.

### 9.2 Workflow instance lifecycle

Established lifecycle operations:

- Start
- Suspend
- Resume
- Cancel
- Complete

Suspension is reversible.

Cancellation is terminal.

The exact state machine and allowed transitions require further
specification.

### 9.3 Node execution lifecycle

A NodeExecution represents one occurrence of a node execution.

Its lifecycle must distinguish:

- Pending execution.
- Active execution.
- Waiting.
- Successful completion.
- Technical failure.
- Cancellation.

Exact states and transitions remain subject to execution-design review.

Execution attempts are recorded within the NodeExecution lifecycle.

### 9.4 Execution token lifecycle

Established states:

- Created
- Ready
- Running
- Waiting
- Completed
- Failed
- Cancelled

The exact transition rules will be defined in the execution design.

### 9.5 Review stage lifecycle

A ReviewStage must distinguish its activation, pending review,
approved outcome, rejected outcome and other configured terminal
or non-terminal outcomes.

Exact states and transitions remain subject to review-design work.

### 9.6 Branch execution lifecycle

A BranchExecution must represent split activation, branch progress,
join readiness, join completion and applicable failure or cancellation
outcomes.

Exact states and transitions remain subject to parallel execution
design.

## 10. Domain invariants

1. Published workflow versions cannot be modified.
2. Workflow instances remain pinned to their selected version unless explicitly migrated.
3. Version migration is explicit and authorized.
4. Nodes and node executions are separate concepts.
5. Repeated node execution creates new execution records.
6. Retries create new attempt records within the same NodeExecution.
7. Arbitrary unbounded graph cycles are rejected.
8. Controlled loops require termination conditions and iteration limits.
9. Transition evaluation is deterministic.
10. Token movement is transaction-safe and idempotent.
11. Reviewer assignments are snapshots.
12. Approval outcomes are calculated from authoritative assignments.
13. Delegation preserves original assignment identity.
14. Parallel branch arrival and join completion are idempotent.
15. Host authorization cannot be bypassed.
16. Arbitrary user-provided PHP must never be executed.
17. Runtime history must be preserved.
18. Cross-aggregate operations requiring atomic consistency must be coordinated transactionally.
19. External side effects must not execute inside critical database transactions.
20. Return for clarification suspends rather than completes or cancels an instance.
21. Resubmission resumes the existing instance pinned to its original version.
22. Resubmission assignment follows the node's configured policy, defaulting
    to the previous assignee.
23. Final decision authority is defined by the configured workflow graph,
    not a hardcoded role or officer title.
24. Exclusive conditional routing rejects multiple matching conditions.
25. Action execution uses explicitly registered handlers and stable identifiers.
26. Workflow state, relevant history and outbox records commit atomically.

## 11. Security boundaries

- Authentication belongs to the host application.
- Host Gates, Policies or authorization adapters remain authoritative.
- Sensitive operations require authorization revalidation.
- Only registered node and condition handlers may execute.
- Workflow configuration must be validated before publication.
- Secrets belong in host configuration or secret management.
- Delegation must enforce authorization and conflict-of-interest rules.
- Multi-tenancy remains deferred.

## 12. Proposed domain contracts

The following contracts are candidates for later implementation:

- WorkflowRepository
- WorkflowVersionRepository
- WorkflowInstanceRepository
- NodeExecutionRepository
- ExecutionTokenRepository
- ReviewStageRepository
- BranchExecutionRepository
- WorkflowPublisher
- WorkflowVersionSelector
- GraphValidator
- NodeHandlerRegistry
- ConditionHandlerRegistry
- TransitionEvaluator
- ExecutionCoordinator
- AssignmentResolver
- AuthorizationGateway

These are proposals. Their exact responsibilities and boundaries
must be reviewed before implementation.

Repositories should normally load and persist aggregate roots.
Internal entities must not become independently mutable persistence
objects merely because they have database records.

## 13. Open design decisions

The following matters are intentionally not finalized:

1. Exact entity and value-object boundaries within the proposed aggregates.
2. Workflow version numbering strategy.
3. Exact lifecycle state machines for workflow instances, node executions, execution tokens, review stages and branch executions.
4. Node configuration schema and schema evolution.
5. Execution token identity and parent-child relationships.
6. Parallel branch and join persistence model.
7. Remaining-branch behavior after ANY or THRESHOLD joins.
8. Execution context merge and conflict rules.
9. Migration compatibility and active-review handling.
10. Domain event catalogue.
11. Repository and unit-of-work contracts.
12. Database-specific persistence strategies.
13. Lock ordering and cross-aggregate concurrency protocols.
14. Exact audit history and retention model.

These decisions must be resolved before the relevant implementation begins.

## 14. Public identifier strategy

The workflow engine distinguishes internal database identifiers from
public identifiers.

Selected strategy:

- Internal database primary keys use BIGINT.
- Public identifiers use UUIDv7.
- UUIDv7 values are generated application-side.
- Public identifiers use the canonical UUID string representation
  when serialized through APIs or other external interfaces.
- Public identifiers must have database-enforced uniqueness.
- Public identifiers are identifiers, not authorization credentials.
  Every sensitive operation must still enforce authorization.

The domain model must not depend on database-specific UUID storage
representations. PostgreSQL, MySQL and SQLite storage formats and
conversion strategies belong to the persistence layer.

The identifier-generation mechanism should remain replaceable and
testable without coupling domain concepts to Laravel-specific helpers.

## 15. Related architecture decisions

This document is governed by the accepted decisions in DECISIONS.md,
particularly ADR-011 through ADR-060.

Where an implementation detail remains undecided, this document
must not silently introduce a permanent architectural commitment.
