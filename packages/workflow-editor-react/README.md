# @navinprakash/workflow-editor-react

The React visual designer for
[navinprakash/laravel-workflow-engine](https://github.com/NavinRiyaz/laravel-workflow-engine).

> **Early version.** It edits, saves, validates and publishes one
> workflow version. Lists of workflows and versions come in the next
> release.

## Installation

```bash
npm install @navinprakash/workflow-editor-react
```

React 19 is a peer dependency: your app provides it.

## Usage

```tsx
import { WorkflowEditor } from '@navinprakash/workflow-editor-react';
import '@navinprakash/workflow-editor-react/style.css';

export function DesignerPage({ versionId }: { versionId: string }) {
  return (
    <div style={{ height: 600 }}>
      <WorkflowEditor apiBaseUrl="/api/workflow/v1" versionId={versionId} />
    </div>
  );
}
```

The editor fills its parent, so give the parent a height.

## Editing

- **Drafts are editable;** published and retired versions are shown
  read-only, and you can still select items to see their settings.
- **Add** a human task, action or end node from the toolbar. **Connect**
  nodes by dragging from a node's right edge to another node's left edge.
  **Delete** the selected item with the Delete key or the panel's button.
- **The properties panel** edits the selected item: a human task's
  outcomes, assignees and resubmission policy; an action's ID; and a
  connection's type, outcome, condition and loop limit. Assignees and
  conditions are JSON, checked by the backend.
- **Save** sends the whole graph with its revision, then the layout.
  **Validate** and **Publish** work on the saved draft, so they wait until
  you save. If someone else saved first, you can reload their version.

## How it talks to Laravel

- It calls the package REST API under `apiBaseUrl`, with the browser's
  session cookie. Serve the page from the same Laravel app as the API.
- It sends Laravel's `XSRF-TOKEN` cookie back as the `X-XSRF-TOKEN`
  header, so the default `web` middleware accepts its requests.
- The backend decides everything: who may see, edit and publish a
  workflow (the `workflow.view`, `workflow.edit` and `workflow.publish`
  gates), and whether a graph is valid. Errors are shown with the
  backend's own message, one problem at a time.
- Nodes without a saved position are placed automatically, left to right,
  and a version without a saved layout is fitted to the view.

## Development

```bash
npm install
npm run typecheck
npm test
npm run build
```

## License

MIT
