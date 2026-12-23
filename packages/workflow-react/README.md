# @navinprakash/workflow-react

React runtime components for
[navinprakash/laravel-workflow-engine](https://github.com/NavinRiyaz/laravel-workflow-engine):
the screens people use to work a published workflow.

> **Early version.** APIs may change before 1.0.

## Installation

```bash
npm install @navinprakash/workflow-react
```

React 19 is a peer dependency: your app provides it. The components call
the package's runtime REST API with the logged-in user's session, so its
routes and Gates must be set up as the engine's README describes.

## Task inbox

The tasks waiting for the logged-in user, oldest first.

```tsx
import { TaskInbox } from '@navinprakash/workflow-react';
import '@navinprakash/workflow-react/style.css';

export function MyTasks() {
  return (
    <TaskInbox
      apiBaseUrl="/api/workflow/v1"
      onOpen={(task) => (window.location.href = `/applications/${task.subject_id}`)}
      subjectLabel={(type, id) => `Application #${id}`}
    />
  );
}
```

| Prop | Purpose |
|---|---|
| `apiBaseUrl` | The package API base URL |
| `onOpen(task)` | Called when the user opens a task; your app decides where it goes |
| `subjectLabel(type, id)` | Optional: how to show a task's business record |
| `actorLabel(actor)` | Optional: how to show the assignee a delegated task is handled for |

A task shows its human task `title`, or "Task" when the workflow sets none.

## Workflow screen

One workflow: the record, its status, the waiting task with its actions,
and a readable history.

```tsx
import { WorkflowInstance } from '@navinprakash/workflow-react';

<WorkflowInstance
  apiBaseUrl="/api/workflow/v1"
  instanceId={task.instance_id}
  subjectLabel={(type, id) => `Application #${id}`}
  actorLabel={(actor) => users[actor]?.name ?? `user ${actor}`}
  allowCancel={user.isAdmin}
  allowReassign={user.isAdmin}
/>
```

| Prop | Purpose |
|---|---|
| `apiBaseUrl`, `instanceId` | Which workflow to show |
| `subjectLabel(type, id)` | Optional: how to show the business record |
| `actorLabel(actor)` | Optional: how to show a user ID from the history, e.g. their name |
| `allowCancel` | Optional: show a Cancel button (default off) |
| `allowReassign` | Optional: show Reassign and Add assignee (default off) |

- **Outcome buttons** (Approved, Rejected…) appear only for users assigned
  to the waiting task, and ask for confirmation. **Return for
  clarification** asks for a reason.
- **Delegate** hands the user's own task to a colleague (by user ID, with
  a reason); the user can **Take back** the task until the colleague
  decides. A delegate sees whom they act for.
- **Reassign** and **Add assignee** (with `allowReassign`) let an
  administrator move or add assignees.
- A **returned** workflow shows **Resubmit**.
- The backend checks every action against the assignments and your Gates;
  a refused action shows the backend's message.

## Starting a workflow

Start a workflow for a record, for example from a button on its page:

```ts
import { startWorkflow } from '@navinprakash/workflow-react';

const instance = await startWorkflow('/api/workflow/v1', 'licence_application', {
  subjectType: 'application',
  subjectId: '1001',
  context: { cost: 7500000 },
});
```

Errors are thrown as `ApiError`, whose `problem` holds the backend's
Problem Details (`code`, `detail`).

## License

MIT
