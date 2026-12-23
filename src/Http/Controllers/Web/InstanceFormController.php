<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http\Controllers\Web;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowInstanceReader;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowInstanceView;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowSubject;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Http\ProblemDetails;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The forms of the Blade workflow screen (ADR-085). They check the same
 * Gates as the REST API, call the same service and redirect back with a
 * message for the component to show.
 */
final readonly class InstanceFormController
{
    public function __construct(
        private Gate $gate,
        private WorkflowExecutionService $executions,
        private WorkflowInstanceReader $instances,
    ) {}

    public function complete(Request $request, string $instance): RedirectResponse
    {
        $input = $request->validate([
            'outcome' => ['required', 'string', 'max:100'],
            'node_id' => ['required', 'string'],
        ]);
        $view = $this->authorizedInstance('workflow.decide', $instance);

        return $this->attempt($view, 'Your decision was recorded.', fn () => $this->executions->completeHumanTask(
            $view->id(),
            $input['outcome'],
            $this->actor($request),
            $this->nodeId($input['node_id']),
        ));
    }

    public function returnTask(Request $request, string $instance): RedirectResponse
    {
        $input = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'node_id' => ['required', 'string'],
        ]);
        $view = $this->authorizedInstance('workflow.decide', $instance);

        return $this->attempt($view, 'The workflow was returned for clarification.', fn () => $this->executions->returnForClarification(
            $view->id(),
            $this->actor($request),
            $input['reason'],
            $this->nodeId($input['node_id']),
        ));
    }

    public function resubmit(Request $request, string $instance): RedirectResponse
    {
        $view = $this->authorizedInstance('workflow.resubmit', $instance);

        return $this->attempt($view, 'The workflow was resubmitted.', fn () => $this->executions->resubmit(
            $view->id(),
            $this->actor($request),
        ));
    }

    public function cancel(Request $request, string $instance): RedirectResponse
    {
        $input = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $view = $this->authorizedInstance('workflow.cancel', $instance);

        return $this->attempt($view, 'The workflow was cancelled.', fn () => $this->executions->cancel(
            $view->id(),
            $this->actor($request),
            $input['reason'],
        ));
    }

    /**
     * Run the action and redirect back; the package's own errors become a
     * message on the workflow screen instead of an error page.
     */
    private function attempt(WorkflowInstanceView $view, string $success, Closure $action): RedirectResponse
    {
        $flash = ['workflow.instance' => $view->id()->toString()];

        try {
            $action();
        } catch (\Throwable $exception) {
            if (! ProblemDetails::handles($exception)) {
                throw $exception;
            }

            return back()->with([...$flash, 'workflow.error' => $exception->getMessage()]);
        }

        return back()->with([...$flash, 'workflow.status' => $success]);
    }

    private function authorizedInstance(string $ability, string $instance): WorkflowInstanceView
    {
        try {
            $view = $this->instances->find(PublicId::fromString($instance));
        } catch (InvalidArgumentException) {
            $view = null;
        }

        if ($view === null) {
            throw new NotFoundHttpException;
        }

        $this->gate->authorize($ability, [new WorkflowSubject($view->subjectType(), $view->subjectId())]);

        return $view;
    }

    private function nodeId(string $nodeId): PublicId
    {
        try {
            return PublicId::fromString($nodeId);
        } catch (InvalidArgumentException) {
            throw new NotFoundHttpException;
        }
    }

    private function actor(Request $request): string
    {
        $user = $request->user() ?? throw new AuthenticationException;

        return (string) $user->getAuthIdentifier();
    }
}
