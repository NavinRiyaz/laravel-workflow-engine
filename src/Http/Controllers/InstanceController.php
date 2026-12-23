<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowInstanceReader;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowInstanceView;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowSubject;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowExecutionNotFound;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Application\UseCases\StartWorkflow;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Http\Resources\HistoryEntryResource;
use NavinPrakash\LaravelWorkflow\Http\Resources\InstanceResource;

/**
 * Runtime routes (ADR-078). Every route checks a Gate that receives the
 * business record before it reads or changes anything.
 */
final readonly class InstanceController
{
    public function __construct(
        private Gate $gate,
        private WorkflowInstanceReader $instances,
        private WorkflowExecutionService $executions,
    ) {}

    public function start(Request $request, string $key, StartWorkflow $startWorkflow): JsonResponse
    {
        $input = $request->validate([
            'subject_type' => ['required', 'string', 'max:255'],
            'subject_id' => ['required', 'string', 'max:191'],
            'context' => ['sometimes', 'array'],
        ]);

        $this->gate->authorize('workflow.start', [new WorkflowSubject($input['subject_type'], $input['subject_id']), $key]);

        $state = $startWorkflow->execute($key, $input['subject_type'], $input['subject_id'], $input['context'] ?? [], $this->actor($request));

        return $this->instanceResponse($state->instance()->id())->setStatusCode(201);
    }

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'subject_type' => ['required', 'string', 'max:255'],
            'subject_id' => ['required', 'string', 'max:191'],
        ]);

        $this->gate->authorize('workflow.inspect', [new WorkflowSubject($input['subject_type'], $input['subject_id'])]);

        return InstanceResource::collection(
            $this->instances->forSubject($input['subject_type'], $input['subject_id'])
        )->response();
    }

    public function show(string $instance): JsonResponse
    {
        $view = $this->authorizedInstance('workflow.inspect', $instance);

        return new InstanceResource($view)->response();
    }

    public function history(string $instance): JsonResponse
    {
        $view = $this->authorizedInstance('workflow.inspect', $instance);

        return HistoryEntryResource::collection($this->instances->history($view->id()))->response();
    }

    public function complete(Request $request, string $instance): JsonResponse
    {
        $input = $request->validate(['outcome' => ['required', 'string', 'max:100']]);
        $view = $this->authorizedInstance('workflow.decide', $instance);

        $this->executions->completeHumanTask($view->id(), $input['outcome'], $this->actor($request), $this->taskNodeId($request));

        return $this->instanceResponse($view->id());
    }

    public function returnTask(Request $request, string $instance): JsonResponse
    {
        $input = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $view = $this->authorizedInstance('workflow.decide', $instance);

        $this->executions->returnForClarification($view->id(), $this->actor($request), $input['reason'], $this->taskNodeId($request));

        return $this->instanceResponse($view->id());
    }

    public function resubmit(Request $request, string $instance): JsonResponse
    {
        $view = $this->authorizedInstance('workflow.resubmit', $instance);

        $this->executions->resubmit($view->id(), $this->actor($request));

        return $this->instanceResponse($view->id());
    }

    public function reassign(Request $request, string $instance): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'string', 'max:255'],
            'to' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $view = $this->authorizedInstance('workflow.reassign', $instance);

        $this->executions->reassignTask($view->id(), $input['from'], $input['to'], $this->actor($request), $input['reason'], $this->taskNodeId($request));

        return $this->instanceResponse($view->id());
    }

    public function addAssignee(Request $request, string $instance): JsonResponse
    {
        $input = $request->validate([
            'assignee' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $view = $this->authorizedInstance('workflow.reassign', $instance);

        $this->executions->addAssignee($view->id(), $input['assignee'], $this->actor($request), $input['reason'], $this->taskNodeId($request));

        return $this->instanceResponse($view->id());
    }

    public function delegate(Request $request, string $instance): JsonResponse
    {
        $input = $request->validate([
            'to' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $view = $this->find($instance);

        // The gate also receives the delegate, so hosts decide who may act for whom.
        $this->gate->authorize('workflow.delegate', [new WorkflowSubject($view->subjectType(), $view->subjectId()), $input['to']]);

        $this->executions->delegateTask($view->id(), $this->actor($request), $input['to'], $input['reason'], $this->taskNodeId($request));

        return $this->instanceResponse($view->id());
    }

    public function takeBack(Request $request, string $instance): JsonResponse
    {
        $view = $this->authorizedInstance('workflow.decide', $instance);

        $this->executions->revokeDelegation($view->id(), $this->actor($request), $this->taskNodeId($request));

        return $this->instanceResponse($view->id());
    }

    public function cancel(Request $request, string $instance): JsonResponse
    {
        $input = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $view = $this->authorizedInstance('workflow.cancel', $instance);

        $this->executions->cancel($view->id(), $this->actor($request), $input['reason']);

        return $this->instanceResponse($view->id());
    }

    private function authorizedInstance(string $ability, string $instance): WorkflowInstanceView
    {
        $view = $this->find($instance);

        $this->gate->authorize($ability, [new WorkflowSubject($view->subjectType(), $view->subjectId())]);

        return $view;
    }

    private function find(string $instance): WorkflowInstanceView
    {
        try {
            $instanceId = PublicId::fromString($instance);
        } catch (InvalidArgumentException) {
            // A malformed ID cannot name any instance.
            throw WorkflowExecutionNotFound::withId($instance);
        }

        return $this->instances->find($instanceId)
            ?? throw WorkflowExecutionNotFound::withId($instance);
    }

    private function instanceResponse(PublicId $instanceId): JsonResponse
    {
        return new InstanceResource($this->find($instanceId->toString()))->response();
    }

    /**
     * The task to act on, needed while parallel branches wait at several
     * tasks (ADR-084).
     */
    private function taskNodeId(Request $request): ?PublicId
    {
        $nodeId = $request->input('node_id');

        if ($nodeId === null) {
            return null;
        }

        try {
            return PublicId::fromString(is_string($nodeId) ? $nodeId : '');
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['node_id' => 'The node id must be a task ID.']);
        }
    }

    private function actor(Request $request): string
    {
        $user = $request->user() ?? throw new AuthenticationException;

        return (string) $user->getAuthIdentifier();
    }
}
