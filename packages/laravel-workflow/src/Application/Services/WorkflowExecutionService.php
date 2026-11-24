<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Services;

use LogicException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\ExecutionRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\IdentifierGenerator;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionInput;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionResult;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionState;
use NavinPrakash\LaravelWorkflow\Application\Enums\ExecutionResultStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\ExecutionToken;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\NodeExecution;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\ExecutionTokenStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\NodeExecutionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects\ExecutionContext;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use Throwable;

final readonly class WorkflowExecutionService
{
    public function __construct(
        private ExecutionRepository $executionRepository,
        private WorkflowVersionRepository $workflowVersionRepository,
        private IdentifierGenerator $identifierGenerator,
        private NodeHandlerRegistry $nodeHandlerRegistry,
    ) {}

    /**
     * @param  array<array-key, mixed>  $context
     */
    public function start(
        PublicId $workflowVersionId,
        string $subjectType,
        string $subjectId,
        array $context = [],
    ): ExecutionState {
        $version = $this->workflowVersionRepository->findById(
            $workflowVersionId,
        );

        if ($version === null) {
            throw new LogicException(
                'The requested workflow version does not exist.',
            );
        }

        if ($version->status() !== WorkflowVersionStatus::Published) {
            throw new LogicException(
                'A new execution requires a published workflow version.',
            );
        }

        $startNodes = array_values(array_filter(
            $version->nodes(),
            fn (WorkflowNode $node): bool => $node->type()->isStart(),
        ));

        if (count($startNodes) !== 1) {
            throw new LogicException(
                'A workflow execution requires exactly one start node.',
            );
        }

        $instanceId = $this->identifierGenerator->generate();
        $startNode = $startNodes[0];

        $instance = new WorkflowInstance(
            id: $instanceId,
            workflowVersionId: $workflowVersionId,
            subjectType: $subjectType,
            subjectId: $subjectId,
            executionContext: new ExecutionContext(data: $context),
        );

        $execution = NodeExecution::create(
            id: $this->identifierGenerator->generate(),
            workflowInstanceId: $instanceId,
            workflowNodeId: $startNode->id(),
        );

        $token = ExecutionToken::create(
            id: $this->identifierGenerator->generate(),
            workflowInstanceId: $instanceId,
            initialWorkflowNodeId: $startNode->id(),
        );

        return $this->executionRepository->create(
            new ExecutionState(
                instance: $instance,
                nodeExecutions: [$execution],
                executionTokens: [$token],
            ),
        );
    }

    public function run(PublicId $workflowInstanceId): ExecutionState
    {
        $state = $this->findExecution($workflowInstanceId);
        $instance = $state->instance();

        if ($instance->status() === WorkflowInstanceStatus::Waiting) {
            throw new LogicException(
                'A waiting execution must be resumed before it can run.',
            );
        }

        if ($this->isTerminal($instance->status())) {
            return $state;
        }

        $version = $this->findWorkflowVersion($state);

        if ($instance->status() === WorkflowInstanceStatus::Pending) {
            $instance->start();

            $token = $this->singleToken($state);

            $token->ready();

            $state = $this->save($state);
        }

        while (true) {
            $token = $this->singleToken($state);

            if ($token->status() === ExecutionTokenStatus::Waiting) {
                return $state;
            }

            if ($token->status() === ExecutionTokenStatus::Completed) {
                return $state;
            }

            if ($token->status() === ExecutionTokenStatus::Created) {
                $token->ready();
                $state = $this->save($state);

                continue;
            }

            if ($token->status() === ExecutionTokenStatus::Running) {
                throw new LogicException(
                    'The execution token is already running.',
                );
            }

            $node = $version->node($token->currentWorkflowNodeId());

            if ($node === null) {
                throw new LogicException(
                    'The execution token references an unknown workflow node.',
                );
            }

            $nodeExecution = $this->findCurrentNodeExecution($state, $node);

            if ($node->type()->isStart()) {
                $token->start();
                $nodeExecution->start();
                $nodeExecution->complete();

                $state = $this->advance($state, $version, $token, $node);

                continue;
            }

            if ($node->type()->isEnd()) {
                $token->start();
                $nodeExecution->start();
                $nodeExecution->complete();
                $token->complete();
                $state->instance()->complete();

                return $this->save($state);
            }

            if ($nodeExecution->status() === NodeExecutionStatus::Pending) {
                $nodeExecution->start();
            } elseif ($nodeExecution->status() !== NodeExecutionStatus::Running) {
                throw new LogicException(
                    'The current node execution is not ready to run.',
                );
            }

            $token->start();

            // Persist the claim before invoking user code.
            $state = $this->save($state);

            // Always use entities from the latest persisted state.
            $token = $this->singleToken($state);

            $nodeExecution = $this->findCurrentNodeExecution(
                $state,
                $node,
            );

            try {
                $handler = $this->nodeHandlerRegistry->get($node->type());

                $result = $handler->handle(new ExecutionInput(
                    workflowInstanceId: $state->instance()->id(),
                    nodeExecutionId: $nodeExecution->id(),
                    node: $node,
                    context: $state->instance()->executionContext(),
                ));
            } catch (Throwable $exception) {
                $nodeExecution->fail();
                $token->fail();
                $state->instance()->fail();

                $this->save($state);

                throw $exception;
            }

            $this->applyContextResult($state, $result);

            if ($result->status() === ExecutionResultStatus::Waiting) {
                $nodeExecution->wait($result->output());
                $state->instance()->wait();
                $token->wait();

                return $this->save($state);
            }

            $nodeExecution->complete($result->output());

            $state = $this->advance($state, $version, $token, $node);
        }
    }

    public function resume(PublicId $workflowInstanceId): ExecutionState
    {
        $state = $this->findExecution($workflowInstanceId);

        if ($state->instance()->status() !== WorkflowInstanceStatus::Waiting) {
            throw new LogicException(
                'Only a waiting workflow execution can be resumed.',
            );
        }

        $token = $this->singleToken($state);

        if ($token->status() !== ExecutionTokenStatus::Waiting) {
            throw new LogicException(
                'The execution token is not waiting.',
            );
        }

        $nodeExecution = $this->findCurrentNodeExecution(
            $state,
            $this->findWorkflowVersion($state)->node(
                $token->currentWorkflowNodeId(),
            ) ?? throw new LogicException(
                'The execution token references an unknown workflow node.',
            ),
        );

        $nodeExecution->resume();
        $token->resume();
        $state->instance()->resume();

        $state = $this->save($state);

        return $this->run($state->instance()->id());
    }

    private function rejectUnsupportedTransition(
        ExecutionState $state,
        ExecutionToken $token,
        string $message,
    ): never {
        $token->fail();
        $state->instance()->fail();

        $this->save($state);

        throw new LogicException($message);
    }

    private function advance(
        ExecutionState $state,
        WorkflowVersion $version,
        ExecutionToken $token,
        WorkflowNode $currentNode,
    ): ExecutionState {
        $outgoing = array_values(array_filter(
            $version->transitions(),
            fn ($transition): bool => $transition->sourceNodeId()->equals(
                $currentNode->id(),
            ),
        ));

        if (count($outgoing) !== 1) {
            $this->rejectUnsupportedTransition(
                $state,
                $token,
                'The sequential execution engine requires exactly one outgoing transition per non-end node.',
            );
        }

        $transition = $outgoing[0];

        if (! in_array(
            $transition->type(),
            [TransitionType::Exclusive, TransitionType::Fallback],
            true,
        )) {
            $this->rejectUnsupportedTransition(
                $state,
                $token,
                'The sequential execution engine does not support this transition type.',
            );
        }

        $target = $version->node($transition->targetNodeId());

        if ($target === null) {
            $this->rejectUnsupportedTransition(
                $state,
                $token,
                'A workflow transition references an unknown target node.',
            );
        }

        $token->moveTo($target->id());

        $nextNodeExecution = NodeExecution::create(
            id: $this->identifierGenerator->generate(),
            workflowInstanceId: $state->instance()->id(),
            workflowNodeId: $target->id(),
        );

        return $this->save(
            $state->withNodeExecution($nextNodeExecution),
        );
    }

    private function applyContextResult(
        ExecutionState $state,
        ExecutionResult $result,
    ): void {
        $contextData = $result->contextData();

        if ($contextData === null) {
            return;
        }

        $context = $state->instance()->executionContext();

        $state->instance()->updateExecutionContext(
            expectedVersion: $context->version(),
            data: $contextData,
        );
    }

    private function findExecution(PublicId $id): ExecutionState
    {
        return $this->executionRepository->findById($id)
            ?? throw new LogicException(
                'The requested workflow execution does not exist.',
            );
    }

    private function findWorkflowVersion(
        ExecutionState $state,
    ): WorkflowVersion {
        return $this->workflowVersionRepository->findById(
            $state->instance()->workflowVersionId(),
        ) ?? throw new LogicException(
            'The workflow version for this execution does not exist.',
        );
    }

    private function singleToken(ExecutionState $state): ExecutionToken
    {
        $tokens = $state->executionTokens();

        if (count($tokens) !== 1) {
            throw new LogicException(
                'The sequential execution engine requires exactly one execution token.',
            );
        }

        return $tokens[0];
    }

    private function findCurrentNodeExecution(
        ExecutionState $state,
        WorkflowNode $node,
    ): NodeExecution {
        foreach (array_reverse($state->nodeExecutions()) as $execution) {
            if ($execution->workflowNodeId()->equals($node->id())) {
                return $execution;
            }
        }

        throw new LogicException(
            'No node execution exists for the current workflow node.',
        );
    }

    private function isTerminal(WorkflowInstanceStatus $status): bool
    {
        return in_array(
            $status,
            [
                WorkflowInstanceStatus::Completed,
                WorkflowInstanceStatus::Failed,
                WorkflowInstanceStatus::Cancelled,
            ],
            true,
        );
    }

    private function save(ExecutionState $state): ExecutionState
    {
        return $this->executionRepository->save(
            $state,
            $state->revision(),
        );
    }
}
