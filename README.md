# Laravel Workflow Engine

A versioned, graph-based workflow engine for Laravel. Model approval
processes as graphs of nodes and transitions, publish immutable versions,
and run them durably with human tasks, conditional routing, assignments and
an audit trail.

> **Status: alpha (v0.1).** The core engine works and is tested on SQLite,
> PostgreSQL and MySQL, but the API may change before 1.0. The visual
> designer and the REST API are not built yet.

## Features

- **Versioned workflows**: definitions with immutable published versions and
  graph validation before publishing.
- **Six node types**: `core.start`, `core.human_task`, `core.action`,
  `core.end`, and `core.parallel` / `core.join` for parallel branches.
- **Human tasks** with named outcomes such as `approved` or `rejected`, each
  leading to its own transition.
- **Conditional routing** with declarative JSON conditions; no `eval`, no
  code in workflow data.
- **Return for clarification and resubmission**, with configurable
  reassignment.
- **Controlled loops**: send work back to an earlier step a configured
  number of times.
- **Parallel branches** that run side by side and join when all, any or a
  number of them finish.
- **Assignment** of human tasks to users, roles or teams, resolved by your
  application, plus a task inbox per user.
- **Durable execution**: worker claims, heartbeats, crash recovery and
  cancellation with optimistic concurrency.
- **Audit trail and events**: append-only history and a transactional
  outbox, delivered as Laravel events.

## Requirements

- PHP 8.5
- Laravel 12 or 13
- PostgreSQL (recommended), MySQL 8.4 or SQLite

## Installation

```bash
composer require navinprakash/laravel-workflow-engine
php artisan workflow:install
```

`workflow:install` asks where the tables go. On PostgreSQL you can keep them
in their own schema, e.g. `workflow.instances`, instead of `public`. It saves
the answer in `.env` (`WORKFLOW_DB_SCHEMA`, `WORKFLOW_TABLE_PREFIX`) and runs
the migrations. Set the same two values on every server. Choose before the
first migration: existing tables are never moved.

With a schema, add it to the connection's `search_path` so `migrate:fresh`
and `db:wipe` clear it too:

```php
// config/database.php, connections.pgsql
'search_path' => 'public,workflow',
```

Plain `php artisan migrate` works too and uses the defaults (`workflow_`
prefix in the default schema).

The service provider is discovered automatically. Optionally publish the
config file or the migrations:

```bash
php artisan vendor:publish --tag=laravel-workflow-config
php artisan vendor:publish --tag=laravel-workflow-migrations
```

## Configuration

`config/laravel-workflow.php`:

| Key | Default | Meaning |
|---|---|---|
| `database_schema` | `null` | PostgreSQL only: schema for every package table (`WORKFLOW_DB_SCHEMA`). Set it before migrating. |
| `table_prefix` | `workflow_` | Prefix for every package table (`WORKFLOW_TABLE_PREFIX`); may be empty with a schema. Set it before migrating. |
| `execution.lease_duration_seconds` | `60` | How long a worker owns a running action without a heartbeat. |
| `execution.max_attempts` | `3` | Claims allowed per action, including recoveries. |
| `outbox.batch_size` | `100` | Events delivered per batch. |
| `outbox.reservation_seconds` | `60` | How long a dispatcher owns an event; failures retry after this. |
| `outbox.max_attempts` | `5` | Delivery attempts before an event is left for inspection. |
| `routes.enabled` | `true` | Register the REST API. |
| `routes.prefix` | `api/workflow/v1` | URL prefix of the REST API. |
| `routes.middleware` | `['web', 'auth']` | Middleware for the REST API. |

## Quick start

This workflow assesses an application's risk. High-risk applications go to
an officer for review; others are approved automatically.

```text
start → assess risk ─(risk = high)→ review ─(approved)→ approved
                    └─(otherwise)────────────────────→ approved
                                    review ─(rejected)→ rejected
```

### 1. Register your actions

Action nodes run code you register under a stable identifier. Workflow data
only names the identifier; it never contains class names or code.

```php
use NavinPrakash\LaravelWorkflow\Application\Contracts\ActionHandler;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionInput;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionResult;

final class AssessRisk implements ActionHandler
{
    public function handle(ExecutionInput $input): ExecutionResult
    {
        $context = $input->context()->data();

        // The returned context replaces the current one, so keep what you need.
        return ExecutionResult::completed(
            contextData: $context + ['risk' => $context['cost'] > 5_000_000 ? 'high' : 'standard'],
        );
    }
}
```

In a service provider's `boot()` method:

```php
use NavinPrakash\LaravelWorkflow\Application\Services\ActionHandlerRegistry;

app(ActionHandlerRegistry::class)->register('applications.assess_risk', new AssessRisk);
```

An action can also return `ExecutionResult::waiting()` to pause the workflow
until you call `WorkflowExecutionService::resume()`.

### 2. Define and publish a workflow

```php
use NavinPrakash\LaravelWorkflow\Application\Contracts\IdentifierGenerator;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateWorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Application\UseCases\PublishWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;

$ids = app(IdentifierGenerator::class);

// The key is a stable identifier for code and URLs; the name is a label.
$definition = app(CreateWorkflowDefinition::class)->execute('risk_review', 'Risk review');

$version = new WorkflowVersion($ids->generate(), $definition->id());

$start = new WorkflowNode($ids->generate(), NodeType::start(), []);
$assess = new WorkflowNode($ids->generate(), NodeType::action(), [
    'action' => 'applications.assess_risk',
]);
$review = new WorkflowNode($ids->generate(), NodeType::humanTask(), [
    'outcomes' => ['approved', 'rejected'],
    'assignees' => [['type' => 'user', 'id' => 'user:42']],
]);
$approved = new WorkflowNode($ids->generate(), NodeType::end(), []);
$rejected = new WorkflowNode($ids->generate(), NodeType::end(), []);

foreach ([$start, $assess, $review, $approved, $rejected] as $node) {
    $version->addNode($node);
}

$connect = fn (WorkflowNode $from, WorkflowNode $to, TransitionType $type, array $configuration = []) => $version->addTransition(
    new WorkflowTransition($ids->generate(), $from->id(), $to->id(), $type, $configuration),
);

$connect($start, $assess, TransitionType::Exclusive);
$connect($assess, $review, TransitionType::Exclusive, [
    'condition' => ['field' => 'risk', 'operator' => 'equals', 'value' => 'high'],
]);
$connect($assess, $approved, TransitionType::Fallback);
$connect($review, $approved, TransitionType::Exclusive, ['outcome' => 'approved']);
$connect($review, $rejected, TransitionType::Exclusive, ['outcome' => 'rejected']);

app(WorkflowVersionRepository::class)->save($version);
app(PublishWorkflowVersion::class)->execute($version->id());
```

Saving a new version gives it the next number of its workflow (1, 2, 3…);
a workflow has at most one draft at a time. Publishing validates the graph:
exactly one start node, at least one end node, every node reachable from
the start, no unmarked cycles, valid conditions, a transition for every
outcome, assignees on every human task, and registered actions. A published
version never changes.

### 3. Run it

```php
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;

$workflow = app(WorkflowExecutionService::class);

$state = $workflow->start(
    workflowVersionId: $version->id(),
    subjectType: 'application',
    subjectId: '1001',
    context: ['cost' => 7_500_000],
);

// Runs until the workflow waits at the review task.
$state = $workflow->run($state->instance()->id());
```

### 4. Complete the human task

```php
use NavinPrakash\LaravelWorkflow\Application\Contracts\TaskInbox;

$tasks = app(TaskInbox::class)->openTasksFor('user:42');

$workflow->completeHumanTask(
    workflowInstanceId: $tasks[0]->workflowInstanceId(),
    outcome: 'approved',
    completedBy: 'user:42',
);
```

Always check your own authorization before calling the engine. Public IDs
are not credentials.

## Human tasks

| Method | What it does |
|---|---|
| `completeHumanTask($instanceId, $outcome, $actor)` | Records the outcome and follows its transition. |
| `returnForClarification($instanceId, $actor, $reason)` | Pauses the workflow as `returned` without following a transition. |
| `resubmit($instanceId, $actor)` | Re-opens the returned task as a new execution. |
| `cancel($instanceId, $actor, $reason)` | Cancels the workflow. |

Only an actor with an active assignment can complete or return a task. With
several assignees, the first decision wins.

Node configuration for a human task:

```json
{
    "title": "Junior clerk review",
    "outcomes": ["approved", "rejected", "send_back"],
    "assignees": [{"type": "role", "id": "junior_clerk"}],
    "resubmission_assignment": "previous_assignee"
}
```

### Deadlines and reminders

Give a human task a due time, and optionally a reminder, as ISO 8601
durations counted from when the task becomes active:

```json
"deadline": {"due": "P3D", "remind": "P2D"}
```

`workflow:check-deadlines` (schedule it every minute) records
`human_task.reminder_due` and then `human_task.overdue`, once each, with
the task's `node_id`, `due_at` and current `assignees`. The engine only
records the events; your listeners send the emails or reassign the task.
A resubmitted task gets a fresh deadline. Times are calendar time, not
working days. The API, the React screens and the Blade components show
`due_at`.

### Several approvers

By default the first assignee to decide completes the task. To need more
approvals, configure `approval`:

```json
{
    "outcomes": ["approved", "rejected"],
    "assignees": [{"type": "role", "id": "committee"}],
    "approval": {"strategy": "threshold", "outcome": "approved", "count": 2}
}
```

- `all`: every assignee must choose the approval outcome; `threshold`:
  `count` of them must. Each assignee decides once.
- Any other outcome, such as `rejected`, is decided by the first assignee
  who chooses it.
- A threshold above the number of assignees keeps the task waiting and
  records `human_task.approval_unreachable`.
- After a return and resubmission every assignee votes again.

### Moving a task to someone else

While a task waits, it can move without changing the vote count (ADR-082):

- **Reassign:** an administrator moves one assignee's place to another
  person, who then decides as themselves.
- **Delegate:** an assignee hands their own place to a colleague, whose
  decision is recorded on their behalf (`on_behalf_of`). A delegate
  cannot delegate again, and the assignee can **take back** the task until
  the delegate decides.
- **Add assignee:** an administrator adds one more person, for example
  when a threshold cannot be reached.

A task never moves to someone who already has a place on it, so nobody
gets two votes. Each move records who did it and why.

### Who must not decide

`separation_of_duties` keeps people with a conflict away from a task
(ADR-083):

```json
{
    "outcomes": ["approved", "rejected"],
    "assignees": [{"type": "role", "id": "directors"}],
    "separation_of_duties": {"exclude_starter": true, "exclude_deciders_of": ["<clerk review task ID>"]}
}
```

- `exclude_starter`: whoever started the workflow cannot decide. The API
  records the logged-in user; from PHP pass `startedBy` to `start()` or
  `StartWorkflow::execute()`.
- `exclude_deciders_of`: whoever decided those earlier tasks cannot decide
  this one, including anyone a delegate decided for.
- Excluded people are left out when the task is assigned
  (`human_task.assignee_excluded`), and the task cannot be reassigned or
  delegated to them.

Conflicts that depend on your own data, such as relatives of the
applicant, belong in your `workflow.decide` and `workflow.delegate` gates.

`title` is optional: the name runtime screens show for the task (at most
100 characters). `resubmission_assignment` is `previous_assignee` (default),
`node_assignment` or `specific_assignee` (with a `specific_assignee`
target).

## Assigning tasks to roles and teams

### Roles from your own tables

If your app already has a roles table, point the package at it, or answer
the questions in `php artisan workflow:install`:

```dotenv
WORKFLOW_ROLES_TABLE=roles               # schema.table is allowed
WORKFLOW_ROLES_ID_COLUMN=id              # saved in workflows
WORKFLOW_ROLES_LABEL_COLUMN=name         # shown in the designer
WORKFLOW_ROLE_MEMBERS_TABLE=role_user    # optional: links users to roles
WORKFLOW_ROLE_MEMBERS_USER_COLUMN=user_id
WORKFLOW_ROLE_MEMBERS_ROLE_COLUMN=role_id
```

- The designer lists the roles by name (`GET /roles`, `workflow.edit` gate)
  and saves the role's id: `{"type": "role", "id": "3"}`.
- Publishing refuses a role id that is not in the table.
- With a members table, a role task is assigned to every user linked to
  the role. Without one, bind your own resolver (below).
- The package never creates or changes your roles tables.

Workflows store the role's **id**, so keep role ids the same in every
environment, e.g. seed roles with fixed ids, or build workflows where they
run. A workflow copied from a database where a role has another id would
point at the wrong role.

### Your own resolver

Without a members table, the default resolver only understands `user`
targets, whose `id` is the actor identifier. Bind your own resolver for
roles that depend on your data, such as "the officer for this
application's district", or for teams and departments:

```php
use NavinPrakash\LaravelWorkflow\Application\Contracts\AssigneeResolver;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\AssignmentTarget;

final class RoleAssigneeResolver implements AssigneeResolver
{
    public function resolve(AssignmentTarget $target, WorkflowInstance $instance): array
    {
        return match ($target->type()) {
            'user' => [$target->id()],
            'role' => User::role($target->id())->pluck('id')
                ->map(fn ($id) => "user:{$id}")
                ->all(),
            default => [],
        };
    }
}

// In a service provider's register() method:
$this->app->singleton(AssigneeResolver::class, RoleAssigneeResolver::class);
```

Targets are resolved once, when the task becomes active. Later changes to
role membership do not change existing assignments.

## Conditions

Transitions route with JSON conditions evaluated against the workflow
context:

```json
{
    "all": [
        {"field": "project.cost", "operator": "greater_than", "value": 5000000},
        {"not": {"field": "applicant.exempt", "operator": "equals", "value": true}}
    ]
}
```

Operators: `equals`, `not_equals`, `greater_than`, `greater_than_or_equal`,
`less_than`, `less_than_or_equal`, `in`, `not_in`, `exists`. Comparisons
are strict, and a missing field never matches (except with `exists`). At
most one conditional transition may match; otherwise the `Fallback`
transition is taken, and if there is none the workflow fails safely.

### Decisions

Human tasks route by outcome, so to choose a path by data after a task, add
a **Decision** node (`core.decision`). It does no work: it follows the
connection whose condition matches, or its fallback. A decision needs at
least one conditional connection and exactly one fallback (type `default`).

```text
SDLC --forward--> Decision --[wsa_hectares > 5]--> DLC --> Level 1 --> ...
                           \--[fallback]-------------> Level 1
```

Pass the data when starting: `StartWorkflow::execute('caa_form_1',
'application', $id, ['wsa_hectares' => 18.4])`. Paths may meet again at a
later step, so shared levels exist only once.

## Loops

Mark a transition that points back to an earlier node with
`max_iterations` (1–100). It can be followed exactly that many times:

```json
{"outcome": "send_back", "max_iterations": 3}
```

At the limit, a human task refuses that outcome with `LoopLimitReached` and
keeps waiting.

## Parallel branches

A `core.parallel` node starts all of its outgoing branches at once, for
example a technical review and a legal review. Its connections use the
`parallel` type and have no conditions. Every branch must lead to the same
`core.join` node, which continues the workflow once enough branches arrive:

```json
{"policy": "all"}
{"policy": "any"}
{"policy": "threshold", "count": 2}
```

`all` is the default. When the join continues, the branches that are still
open are cancelled, with their tasks. Blocks can be nested, but a branch
cannot jump out of its block, and loops stay inside one branch.

While several tasks wait, pass the task's node ID to the task methods:

```php
$service->completeHumanTask($instanceId, 'approved', 'user:7', nodeId: $legalReviewId);
```

Without it, they throw `HumanTaskNotSpecified`. Returning a task in one
branch returns the whole workflow; the other branches' tasks wait until it
is resubmitted. A failing action in any branch fails the workflow.

## Events

Every state change writes to an append-only history table and to an outbox
in the same transaction. Schedule the dispatcher to deliver them as Laravel
events:

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('workflow:dispatch-outbox')->everyMinute();
Schedule::command('workflow:check-deadlines')->everyMinute();
Schedule::command('workflow:prune-outbox')->daily();
```

`workflow:prune-outbox` deletes delivered outbox messages older than
`outbox.prune_after_days` (30). Undelivered messages and the history are
never deleted.

```php
use Illuminate\Support\Facades\Event;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowEventType;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Events\WorkflowEvent;

Event::listen(function (WorkflowEvent $event) {
    if ($event->type() === WorkflowEventType::HumanTaskAssigned) {
        // Notify $event->data()['assignee'] ...
    }
});
```

Event types: `workflow.started`, `workflow.completed`, `workflow.failed`,
`workflow.cancelled`, `human_task.waiting`, `human_task.assigned`,
`human_task.unassigned`, `human_task.voted`, `human_task.approval_unreachable`,
`human_task.reassigned`, `human_task.delegated`,
`human_task.delegation_revoked`, `human_task.assignee_added`,
`human_task.assignee_excluded`, `human_task.reminder_due`,
`human_task.overdue`, `human_task.completed`, `human_task.returned`,
`human_task.resubmitted`, `transition.followed`, `parallel.joined`.

Delivery is at-least-once, so listeners must handle the same event twice.
Put slow work in queued listeners.

## Running workers

Actions run when you call `run()`, `resume()` or a human-task method. If a
worker dies while an action is running, call `recover($instanceId)` after
its lease expires to retry it, up to `execution.max_attempts` times.

## REST API

The package registers a REST API for building and publishing workflows, the
backend of a visual designer, and for running them. Every route requires the configured middleware
(by default a logged-in user) **and** a Gate you define. Gates you do not
define deny access, so nothing is open until you allow it:

```php
use Illuminate\Support\Facades\Gate;

Gate::define('workflow.view', fn ($user) => $user->is_admin);
Gate::define('workflow.edit', fn ($user) => $user->is_admin);
Gate::define('workflow.publish', fn ($user) => $user->is_admin);
```

| Method | Route (after `api/workflow/v1`) | Gate | Purpose |
|---|---|---|---|
| `GET` | `/workflows?limit=&after=` | view | List workflows, oldest first |
| `POST` | `/workflows` | edit | Create a workflow: `{"key", "name"}` |
| `GET` | `/workflows/{key}/versions` | view | List its versions, newest first |
| `POST` | `/workflows/{key}/versions` | edit | Create a draft (a copy of the latest version) |
| `GET` | `/versions/{id}` | view | A version with its graph |
| `PUT` | `/versions/{id}/graph` | edit | Save a draft: `{"revision", "nodes", "transitions"}` |
| `POST` | `/versions/{id}/validate` | edit | Check a draft without publishing it |
| `POST` | `/versions/{id}/publish` | publish | Publish a draft |
| `GET` | `/versions/{id}/layout` | view | Where the designer draws the nodes |
| `PUT` | `/versions/{id}/layout` | edit | Save node positions: `{"nodes": {"<node id>": {"x", "y"}}, "viewport": {"x", "y", "zoom"}}` |

Layouts are kept apart from the graph. Saving one never creates a version
or changes its revision, works on published versions too, and a new draft
starts with the previous version's layout.

A saved graph uses the same shape the API returns:

```json
{
  "revision": 0,
  "nodes": [
    {"id": "0190…", "type": "core.start", "configuration": {}}
  ],
  "transitions": [
    {"id": "0190…", "source": "0190…", "target": "0190…", "type": "exclusive", "configuration": {}}
  ]
}
```

Node and transition IDs are UUIDv7 values the client creates. Send the
`revision` you last read: if someone saved in between, you get a conflict
instead of overwriting their work.

### Running workflows

Runtime routes let users start workflows for a record, work their tasks
and read the history. Their gates receive the business record as a
`WorkflowSubject`, so you authorize by record:

```php
use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowSubject;

Gate::define('workflow.start', fn ($user, WorkflowSubject $subject, string $workflowKey) => $user->can('update', Application::find($subject->id)));
Gate::define('workflow.inspect', fn ($user, WorkflowSubject $subject) => $user->can('view', Application::find($subject->id)));
Gate::define('workflow.decide', fn ($user, WorkflowSubject $subject) => $user->is_officer);
Gate::define('workflow.resubmit', fn ($user, WorkflowSubject $subject) => Application::find($subject->id)?->owner_id === $user->id);
Gate::define('workflow.cancel', fn ($user, WorkflowSubject $subject) => $user->is_admin);
Gate::define('workflow.reassign', fn ($user, WorkflowSubject $subject) => $user->is_admin);
Gate::define('workflow.delegate', fn ($user, WorkflowSubject $subject, string $delegate) => User::find($delegate)?->is_officer ?? false);
```

| Method | Route (after `api/workflow/v1`) | Gate | Purpose |
|---|---|---|---|
| `GET` | `/tasks?limit=&after=` | none | Your own waiting tasks |
| `POST` | `/workflows/{key}/instances` | start | Start for a record: `{"subject_type", "subject_id", "context"}` |
| `GET` | `/instances?subject_type=&subject_id=` | inspect | The workflows of one record, newest first |
| `GET` | `/instances/{id}` | inspect | Status and `waiting_tasks`, a list (several while parallel branches wait): `node_id`, `title`, `outcomes`, `assignees`, `assigned_to_me`, `approvals`, `on_behalf_of` and `delegated_by_me` |
| `GET` | `/instances/{id}/history` | inspect | The audit trail, oldest first |
| `POST` | `/instances/{id}/complete` | decide | `{"outcome"}` |
| `POST` | `/instances/{id}/return` | decide | `{"reason"}` |
| `POST` | `/instances/{id}/resubmit` | resubmit | Send a returned task back |
| `POST` | `/instances/{id}/cancel` | cancel | `{"reason"}` |
| `POST` | `/instances/{id}/reassign` | reassign | `{"from", "to", "reason"}` |
| `POST` | `/instances/{id}/assignees` | reassign | Add an assignee: `{"assignee", "reason"}` |
| `POST` | `/instances/{id}/delegate` | delegate | Hand your own task over: `{"to", "reason"}` |
| `POST` | `/instances/{id}/take-back` | decide | Take back a task you delegated |

Every task route also accepts `"node_id"`, the task to act on. It is
required while several tasks wait (`422 task_not_specified`).

Starting uses the workflow's latest published version and runs it until
it waits or ends, within the request. Deciding also requires that the user
is assigned to the task; the actor is the logged-in user's ID.

Errors are [RFC 9457 Problem Details](https://www.rfc-editor.org/rfc/rfc9457)
with a stable `code` and a `correlation_id` (your `X-Request-Id` header, or a
generated one):

```json
{
  "type": "about:blank",
  "title": "Conflict",
  "status": 409,
  "detail": "Workflow version [0190…] has been modified by another operation. Reload it and try again.",
  "code": "workflow_version_conflict",
  "correlation_id": "0190…"
}
```

| Code | Status |
|---|---|
| `unauthenticated` | 401 |
| `forbidden`, `not_assigned`, `separation_of_duties` | 403 |
| `workflow_not_found`, `workflow_version_not_found`, `workflow_instance_not_found`, `not_found` | 404 |
| `workflow_key_taken`, `workflow_retired`, `draft_already_exists`, `workflow_version_not_draft`, `workflow_version_conflict` | 409 |
| `no_published_version`, `task_not_waiting`, `workflow_not_returned`, `loop_limit_reached`, `workflow_instance_conflict`, `workflow_finished`, `assignment_conflict` | 409 |
| `invalid_workflow_graph`, `unknown_action`, `invalid_outcome`, `invalid_layout`, `task_not_specified`, `validation_failed` (with `errors`) | 422 |

To serve the API from your own controllers instead, set `routes.enabled`
to `false` and call the use cases in `Application\UseCases` directly.

## React components

Two npm packages build on the REST API:

| Package | What it gives you |
|---|---|
| [`@navinprakash/workflow-editor-react`](packages/workflow-editor-react) | The visual workflow designer |
| [`@navinprakash/workflow-react`](packages/workflow-react) | Runtime screens: the task inbox, the workflow screen, and `startWorkflow()` |

## Blade components

For apps without React, the package ships two Blade components. They read
the same data and check the same gates as the REST API:

```blade
{{-- The logged-in user's waiting tasks --}}
<x-workflow::task-inbox :link="fn ($task) => route('tasks.show', $task->workflowInstanceId()->toString())" />

{{-- One workflow: its tasks, their buttons and the history --}}
<x-workflow::instance :id="$instanceId" :allow-cancel="true" />
```

- Assignees see a button per outcome and a **Return for clarification**
  form; returned workflows show **Resubmit**; `allow-cancel` adds a
  **Cancel workflow** form. Several waiting tasks get one card each.
- The buttons are plain HTML forms. They post to routes under `/workflow`
  (config `web`: `enabled`, `prefix`, `middleware`), which use the
  `workflow.decide`, `workflow.resubmit` and `workflow.cancel` gates and
  redirect back. The engine's refusals, such as a user who is not
  assigned, are shown in the component instead of an error page.
- The instance is only shown to users the `workflow.inspect` gate allows.
- `subject-label` and `actor-label` take closures, e.g.
  `:actor-label="fn ($id) => User::find($id)?->name ?? $id"`; the inbox
  takes `link`, `subject-label`, `actor-label` and `limit`.

Add the stylesheet, or publish the views to restyle them:

```bash
php artisan vendor:publish --tag=laravel-workflow-assets   # public/vendor/laravel-workflow/workflow.css
php artisan vendor:publish --tag=laravel-workflow-views
```

```blade
<link rel="stylesheet" href="{{ asset('vendor/laravel-workflow/workflow.css') }}">
```

Delegation and reassignment are available in the REST API and the React
screen; the Blade components do not offer them yet.

## Testing and contributing

From the repository root:

```bash
composer test           # Pest
composer analyse        # PHPStan level 8
composer format:check   # Pint
```

Set `WORKFLOW_TEST_DB_CONNECTION=pgsql` or `mysql` (with
`WORKFLOW_TEST_DB_PASSWORD`) to run against a real database. The
concurrency tests run only on PostgreSQL.

Architecture and decisions are documented in
[`docs/`](https://github.com/NavinRiyaz/laravel-workflow-engine/tree/main/docs).

## License

MIT
