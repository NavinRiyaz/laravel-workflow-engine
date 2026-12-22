# @navinprakash/workflow-editor-react

The React visual designer for
[navinprakash/laravel-workflow-engine](https://github.com/NavinRiyaz/laravel-workflow-engine).

> **Early version.** This release shows a workflow version on a canvas.
> Editing, saving and publishing come in the next releases.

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

## How it talks to Laravel

- It calls the package REST API under `apiBaseUrl`, with the browser's
  session cookie. Serve the page from the same Laravel app as the API.
- It sends Laravel's `XSRF-TOKEN` cookie back as the `X-XSRF-TOKEN`
  header, so the default `web` middleware accepts its requests.
- The backend decides everything: who may see a workflow (the
  `workflow.view` gate), and whether a graph is valid. Errors are shown
  with the backend's own message.
- Nodes without a saved position are placed automatically, left to right.

## Development

```bash
npm install
npm run typecheck
npm test
npm run build
```

## License

MIT
