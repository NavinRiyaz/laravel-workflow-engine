<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Services;

use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use LogicException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\AssigneeResolver;
use NavinPrakash\LaravelWorkflow\Application\Contracts\Clock;
use NavinPrakash\LaravelWorkflow\Application\Contracts\ExecutionRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\IdentifierGenerator;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionInput;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionResult;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionState;
use NavinPrakash\LaravelWorkflow\Application\Enums\ExecutionResultStatus;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\HumanTaskNotSpecified;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\HumanTaskNotWaiting;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidHumanTaskOutcome;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\LoopLimitReached;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\NotAssignedToTask;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\SeparationOfDutiesViolation;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\TaskAssignmentConflict;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowExecutionNotFound;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowFinished;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowNotReturned;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\ExecutionToken;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\NodeExecution;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\TaskAssignment;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\ExecutionTokenStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\NodeExecutionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\TaskAssignmentStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowEventType;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Events\WorkflowEvent;
use NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects\ExecutionContext;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\ResubmissionAssignment;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\TransitionSelector;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\AssignmentTarget;
use Throwable;

final readonly class WorkflowExecutionService
{
    public function __construct(
        private ExecutionRepository $executionRepository,
        private WorkflowVersionRepository $workflowVersionRepository,
        private IdentifierGenerator $identifierGenerator,
        private ActionHandlerRegistry $actionHandlers,
        private Clock $clock,
        private TransitionSelector $transitionSelector,
        private AssigneeResolver $assigneeResolver,
    ) {}

    /**
     * @param  array<array-key, mixed>  $context
     */
    public function start(
        PublicId $workflowVersionId,
        string $subjectType,
        string $subjectId,
        array $context = [],
        ?string $startedBy = null,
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
            startedBy: $startedBy,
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

        $state = new ExecutionState(
            instance: $instance,
            nodeExecutions: [$execution],
            executionTokens: [$token],
        );

        return $this->executionRepository->create(
            $this->recordEvent($state, WorkflowEventType::WorkflowStarted, [
                'workflow_version_id' => $workflowVersionId->toString(),
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
            ], actor: $startedBy),
        );
    }

    public function heartbeat(
        PublicId $instanceId,
        PublicId $tokenId,
        PublicId $claimId,
    ): ExecutionState {
        return $this->executionRepository->heartbeatToken(
            instanceId: $instanceId,
            tokenId: $tokenId,
            claimId: $claimId,
            now: $this->clock->now(),
            leaseDurationSeconds: (int) config(
                'laravel-workflow.execution.lease_duration_seconds',
                60,
            ),
        );
    }

    public function cancel(
        PublicId $instanceId,
        string $cancelledBy,
        string $reason,
    ): ExecutionState {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            // Always load fresh state for every cancellation attempt.
            $state = $this->findExecution($instanceId);
            $instance = $state->instance();

            $instance->assertValidCancellationRequest(
                cancelledBy: $cancelledBy,
                reason: $reason,
            );

            // Cancellation is idempotent.
            if ($instance->status() === WorkflowInstanceStatus::Cancelled) {
                return $state;
            }

            if (in_array($instance->status(), [WorkflowInstanceStatus::Completed, WorkflowInstanceStatus::Failed], true)) {
                throw WorkflowFinished::withId($instanceId->toString(), $instance->status()->value);
            }

            // The domain aggregate validates the current status,
            // actor identifier, and cancellation reason.
            $instance->cancel(
                cancelledAt: $this->clock->now(),
                cancelledBy: $cancelledBy,
                reason: $reason,
            );

            // Cancel every nonterminal node execution.
            foreach ($state->nodeExecutions() as $nodeExecution) {
                if (in_array(
                    $nodeExecution->status(),
                    [
                        NodeExecutionStatus::Pending,
                        NodeExecutionStatus::Running,
                        NodeExecutionStatus::Waiting,
                    ],
                    true,
                )) {
                    $nodeExecution->cancel();
                }
            }

            // Cancel every nonterminal execution token.
            foreach ($state->executionTokens() as $token) {
                if (in_array(
                    $token->status(),
                    [
                        ExecutionTokenStatus::Created,
                        ExecutionTokenStatus::Ready,
                        ExecutionTokenStatus::Running,
                        ExecutionTokenStatus::Waiting,
                    ],
                    true,
                )) {
                    $token->cancel();
                }
            }

            foreach ($state->taskAssignments() as $assignment) {
                if ($assignment->isActive()) {
                    $assignment->cancel();
                }
            }

            $state = $this->recordEvent(
                $state,
                WorkflowEventType::WorkflowCancelled,
                ['reason' => $reason],
                actor: $cancelledBy,
            );

            try {
                return $this->executionRepository->save(
                    state: $state,
                    expectedRevision: $state->revision(),
                );
            } catch (ExecutionConcurrencyException $exception) {
                if ($attempt === 3) {
                    throw $exception;
                }
            }
        }

        throw new LogicException(
            'Workflow cancellation could not be completed.',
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

        if ($instance->status() === WorkflowInstanceStatus::Returned) {
            throw new LogicException(
                'A returned execution must be resubmitted before it can run.',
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

        return $this->execute($state, $version);
    }

    public function recover(PublicId $workflowInstanceId): ExecutionState
    {
        $state = $this->findExecution($workflowInstanceId);

        if ($state->instance()->status() !== WorkflowInstanceStatus::Running) {
            throw new LogicException(
                'Only a running workflow execution can be recovered.',
            );
        }

        $token = $this->runningToken($state);

        $version = $this->findWorkflowVersion($state);

        $node = $version->node($token->currentWorkflowNodeId());

        if ($node === null) {
            throw new LogicException(
                'The execution token references an unknown workflow node.',
            );
        }

        if (! $node->type()->isAction()) {
            throw new LogicException(
                'Only a running action node can be recovered.',
            );
        }

        $nodeExecution = $this->findCurrentNodeExecution($state, $node);

        if ($nodeExecution->status() !== NodeExecutionStatus::Running) {
            throw new LogicException(
                'Only a running node execution can be recovered.',
            );
        }

        $newClaimId = $this->identifierGenerator->generate();

        $recoveredState = $this->executionRepository->recoverToken(
            state: $state,
            tokenId: $token->id(),
            newClaimId: $newClaimId,
            now: $this->clock->now(),
            leaseDurationSeconds: (int) config(
                'laravel-workflow.execution.lease_duration_seconds',
                60,
            ),
            maxAttempts: (int) config(
                'laravel-workflow.execution.max_attempts',
                3,
            ),
            attemptsExceededEvent: $this->event(
                $state,
                WorkflowEventType::WorkflowFailed,
                ['reason' => 'The execution token has no recovery attempts left.'],
                nodeExecution: $nodeExecution,
            ),
        );

        return $this->execute(
            state: $recoveredState,
            version: $version,
            recoveredClaimId: $newClaimId,
        );
    }

    private function execute(
        ExecutionState $state,
        WorkflowVersion $version,
        ?PublicId $recoveredClaimId = null,
    ): ExecutionState {
        while (true) {
            // Branches run one after another: each token runs until it waits,
            // reaches a join or ends (ADR-084).
            $token = $this->nextToken($state, $recoveredClaimId !== null);

            if ($token === null) {
                return $this->settle($state, $version);
            }

            if ($token->status() === ExecutionTokenStatus::Created) {
                $token->ready();
                $state = $this->save($state);

                continue;
            }

            if (
                $token->status() === ExecutionTokenStatus::Running
                && $recoveredClaimId === null
            ) {
                throw new LogicException(
                    'The execution token is already running.',
                );
            }

            if (
                $token->status() !== ExecutionTokenStatus::Ready
                && $token->status() !== ExecutionTokenStatus::Running
            ) {
                throw new LogicException(
                    'The execution token is not ready to execute.',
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
                if ($recoveredClaimId !== null) {
                    throw new LogicException(
                        'A start node cannot be resumed through execution recovery.',
                    );
                }

                $token->start();
                $nodeExecution->start();
                $nodeExecution->complete();

                $state = $this->advance($state, $version, $token, $node);

                continue;
            }

            if ($node->type()->isEnd()) {
                if ($recoveredClaimId !== null) {
                    throw new LogicException(
                        'An end node cannot be resumed through execution recovery.',
                    );
                }

                $token->start();
                $nodeExecution->start();
                $nodeExecution->complete();
                $token->complete();
                $state->instance()->complete();

                return $this->save($this->recordEvent(
                    $state,
                    WorkflowEventType::WorkflowCompleted,
                    nodeExecution: $nodeExecution,
                ));
            }

            // A decision does no work: it completes and follows the matching
            // condition, like a start node (ADR-089).
            if ($node->type()->isDecision()) {
                $token->start();
                $nodeExecution->start();
                $nodeExecution->complete();

                $state = $this->advance($state, $version, $token, $node);

                continue;
            }

            if ($node->type()->isParallel()) {
                $state = $this->split($state, $version, $token, $node, $nodeExecution);

                continue;
            }

            if ($node->type()->isJoin()) {
                $state = $this->arriveAtJoin($state, $version, $token, $node, $nodeExecution);

                continue;
            }

            if ($node->type()->isHumanTask()) {
                $state = $this->waitForHumanTask($state, $token, $node, $nodeExecution);

                continue;
            }

            if ($recoveredClaimId !== null) {
                if (
                    $token->status() !== ExecutionTokenStatus::Running
                    || $nodeExecution->status() !== NodeExecutionStatus::Running
                ) {
                    throw new LogicException(
                        'The recovered execution is not in a valid running state.',
                    );
                }

                $claimId = $recoveredClaimId;
            } else {
                if ($nodeExecution->status() === NodeExecutionStatus::Pending) {
                    $nodeExecution->start();
                } elseif ($nodeExecution->status() !== NodeExecutionStatus::Running) {
                    throw new LogicException(
                        'The current node execution is not ready to run.',
                    );
                }

                $claimId = $this->identifierGenerator->generate();

                // Atomically claim the token before invoking user code.
                $state = $this->executionRepository->claimToken(
                    state: $state,
                    tokenId: $token->id(),
                    claimId: $claimId,
                    now: $this->clock->now(),
                    leaseDurationSeconds: (int) config(
                        'laravel-workflow.execution.lease_duration_seconds',
                        60,
                    ),
                    maxAttempts: (int) config(
                        'laravel-workflow.execution.max_attempts',
                        3,
                    ),
                );

                // Always use entities from the latest persisted state.
                $token = $this->tokenById($state, $token->id());

                $nodeExecution = $this->findCurrentNodeExecution(
                    $state,
                    $node,
                );

                if ($nodeExecution->status() === NodeExecutionStatus::Pending) {
                    $nodeExecution->start();
                }
            }

            try {
                $handler = $this->actionHandlers->get((string) $node->action());

                $result = $handler->handle(new ExecutionInput(
                    workflowInstanceId: $state->instance()->id(),
                    tokenId: $token->id(),
                    claimId: $claimId,
                    nodeExecutionId: $nodeExecution->id(),
                    node: $node,
                    context: $state->instance()->executionContext(),
                ));
            } catch (Throwable $exception) {
                $nodeExecution->fail();
                $token->fail();
                $this->cancelOtherTokens($state, $token);
                $state->instance()->fail();

                // Only the exception class is recorded: messages may hold
                // personal data, and history is permanent.
                $this->saveClaimed(
                    state: $this->recordEvent(
                        $state,
                        WorkflowEventType::WorkflowFailed,
                        [
                            'reason' => 'The action handler failed.',
                            'exception' => $exception::class,
                        ],
                        nodeExecution: $nodeExecution,
                    ),
                    tokenId: $token->id(),
                    claimId: $claimId,
                );

                throw $exception;
            }

            $this->applyContextResult($state, $result);

            if ($result->status() === ExecutionResultStatus::Waiting) {
                $nodeExecution->wait($result->output());
                $token->wait();

                $state = $this->saveClaimed(
                    state: $state,
                    tokenId: $token->id(),
                    claimId: $claimId,
                );
                $recoveredClaimId = null;

                continue;
            }

            $nodeExecution->complete($result->output());

            $state = $this->advance(
                state: $state,
                version: $version,
                token: $token,
                currentNode: $node,
                claimId: $claimId,
            );

            // A recovery claim belongs only to the node being recovered.
            $recoveredClaimId = null;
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

        $version = $this->findWorkflowVersion($state);
        $waiting = array_values(array_filter(
            $state->executionTokens(),
            fn (ExecutionToken $token): bool => $token->status() === ExecutionTokenStatus::Waiting
                && $version->node($token->currentWorkflowNodeId())?->type()->isAction() === true,
        ));

        if (count($waiting) !== 1) {
            throw new LogicException(
                'Exactly one action must be waiting to resume; a waiting human task must be completed with completeHumanTask().',
            );
        }

        $token = $waiting[0];
        $node = $version->node($token->currentWorkflowNodeId()) ?? throw new LogicException(
            'The execution token references an unknown workflow node.',
        );

        $nodeExecution = $this->findCurrentNodeExecution($state, $node);

        $nodeExecution->resume();
        $token->resume();
        $state->instance()->resume();

        $state = $this->save($state);

        return $this->run($state->instance()->id());
    }

    /**
     * Complete the waiting human task with one of its outcomes and continue (ADR-068).
     *
     * The decision and the token move are saved together. A concurrent
     * completion fails with ExecutionConcurrencyException and is not retried.
     */
    public function completeHumanTask(
        PublicId $workflowInstanceId,
        string $outcome,
        string $completedBy,
        ?PublicId $nodeId = null,
    ): ExecutionState {
        $completedBy = $this->requireText(
            $completedBy,
            'A human task completion actor is required.',
        );

        [$state, $version, $token, $node] = $this->findWaitingHumanTask(
            $workflowInstanceId,
            $nodeId,
        );

        if (! in_array($outcome, $node->outcomes(), true)) {
            throw InvalidHumanTaskOutcome::forOutcome($outcome);
        }

        $nodeExecution = $this->findCurrentNodeExecution($state, $node);
        $assignment = $this->activeAssignmentOf($state, $nodeExecution, $completedBy);
        $this->assertNotExcluded($state, $node, $completedBy);

        if ($assignment->onBehalfOf() !== null) {
            $this->assertNotExcluded($state, $node, $assignment->onBehalfOf());
        }

        $approval = $node->approval();

        // An approval vote that does not reach the required count only
        // records the vote; the task keeps waiting for others (ADR-081).
        if ($approval->countsAsVote($outcome)) {
            $approvals = $this->approvalsFor($state, $nodeExecution, $outcome) + 1;
            $assigned = count($this->seatsOf($state, $nodeExecution));

            if ($approvals < $approval->requiredApprovals($assigned)) {
                $assignment->complete($outcome);

                return $this->save($this->recordEvent(
                    $state,
                    WorkflowEventType::HumanTaskVoted,
                    ['outcome' => $outcome] + $this->delegationData($assignment),
                    actor: $completedBy,
                    nodeExecution: $nodeExecution,
                ));
            }
        }

        // Refuse a loop outcome at its limit before changing anything (ADR-071).
        $outcomeTransition = array_find(
            $version->transitions(),
            fn (WorkflowTransition $transition): bool => $transition->sourceNodeId()->equals($node->id())
                && $transition->outcome() === $outcome,
        );

        if ($outcomeTransition !== null && $this->hasReachedLoopLimit($state, $outcomeTransition)) {
            throw LoopLimitReached::forOutcome($outcome);
        }

        $this->closeAssignments($state, $nodeExecution, $completedBy, $outcome);

        // Keep earlier output, such as a resubmission record, next to the decision.
        $nodeExecution->resume();
        $nodeExecution->complete([
            'outcome' => $outcome,
            'completed_by' => $completedBy,
        ] + $nodeExecution->output());

        $token->resume();
        $token->start();
        $state->instance()->resume();

        $state = $this->recordEvent(
            $state,
            WorkflowEventType::HumanTaskCompleted,
            ['outcome' => $outcome] + $this->delegationData($assignment),
            actor: $completedBy,
            nodeExecution: $nodeExecution,
        );

        $state = $this->advance(
            state: $state,
            version: $version,
            token: $token,
            currentNode: $node,
            outcome: $outcome,
        );

        return $this->execute($state, $version);
    }

    /**
     * Return the waiting human task to the applicant for clarification (ADR-063).
     *
     * The workflow pauses as Returned. No transition is followed; the token
     * stays at the human task until resubmit() is called.
     */
    public function returnForClarification(
        PublicId $workflowInstanceId,
        string $returnedBy,
        string $reason,
        ?PublicId $nodeId = null,
    ): ExecutionState {
        $returnedBy = $this->requireText($returnedBy, 'A return actor is required.');
        $reason = $this->requireText($reason, 'A return reason is required.');

        [$state, , , $node] = $this->findWaitingHumanTask($workflowInstanceId, $nodeId);

        $nodeExecution = $this->findCurrentNodeExecution($state, $node);
        $assignment = $this->activeAssignmentOf($state, $nodeExecution, $returnedBy);

        $this->closeAssignments($state, $nodeExecution, $returnedBy);

        $nodeExecution->returnForClarification([
            'returned_by' => $returnedBy,
            'reason' => $reason,
            'returned_at' => $this->timestamp(),
        ] + $nodeExecution->output());

        $state->instance()->returnForClarification();

        return $this->save($this->recordEvent(
            $state,
            WorkflowEventType::HumanTaskReturned,
            ['reason' => $reason] + $this->delegationData($assignment),
            actor: $returnedBy,
            nodeExecution: $nodeExecution,
        ));
    }

    /**
     * Move an assignee's seat to someone else, for example when they are on
     * leave (ADR-082). The new assignee decides as themselves.
     */
    public function reassignTask(
        PublicId $workflowInstanceId,
        string $from,
        string $to,
        string $reassignedBy,
        string $reason,
        ?PublicId $nodeId = null,
    ): ExecutionState {
        $to = $this->requireText($to, 'A new assignee is required.');
        $reassignedBy = $this->requireText($reassignedBy, 'A reassignment actor is required.');
        $reason = $this->requireText($reason, 'A reassignment reason is required.');

        [$state, , , $node] = $this->findWaitingHumanTask($workflowInstanceId, $nodeId);
        $nodeExecution = $this->findCurrentNodeExecution($state, $node);

        $assignment = array_find(
            $state->activeAssignmentsFor($nodeExecution),
            fn (TaskAssignment $assignment): bool => $assignment->assignee() === $from,
        ) ?? throw TaskAssignmentConflict::notAssigned($from);

        $state = $this->giveSeatTo($state, $node, $nodeExecution, $to, 'reassigned_from', $from);
        $assignment->reassign();

        return $this->save($this->recordEvent(
            $state,
            WorkflowEventType::HumanTaskReassigned,
            ['from' => $from, 'to' => $to, 'reason' => $reason],
            actor: $reassignedBy,
            nodeExecution: $nodeExecution,
        ));
    }

    /**
     * Hand the actor's own seat to a delegate, who decides on their behalf
     * (ADR-025, ADR-082). The delegate cannot delegate again.
     */
    public function delegateTask(
        PublicId $workflowInstanceId,
        string $delegatedBy,
        string $to,
        string $reason,
        ?PublicId $nodeId = null,
    ): ExecutionState {
        $delegatedBy = $this->requireText($delegatedBy, 'A delegation actor is required.');
        $to = $this->requireText($to, 'A delegate is required.');
        $reason = $this->requireText($reason, 'A delegation reason is required.');

        [$state, , , $node] = $this->findWaitingHumanTask($workflowInstanceId, $nodeId);
        $nodeExecution = $this->findCurrentNodeExecution($state, $node);
        $assignment = $this->activeAssignmentOf($state, $nodeExecution, $delegatedBy);

        if ($assignment->onBehalfOf() !== null) {
            throw TaskAssignmentConflict::delegateCannotDelegate();
        }

        $state = $this->giveSeatTo($state, $node, $nodeExecution, $to, 'delegated_from', $delegatedBy, onBehalfOf: $delegatedBy);
        $assignment->delegate();

        return $this->save($this->recordEvent(
            $state,
            WorkflowEventType::HumanTaskDelegated,
            ['from' => $delegatedBy, 'to' => $to, 'reason' => $reason],
            actor: $delegatedBy,
            nodeExecution: $nodeExecution,
        ));
    }

    /**
     * Take back a delegated seat while its delegate has not decided yet.
     */
    public function revokeDelegation(
        PublicId $workflowInstanceId,
        string $revokedBy,
        ?PublicId $nodeId = null,
    ): ExecutionState {
        $revokedBy = $this->requireText($revokedBy, 'A delegation revocation actor is required.');

        [$state, , , $node] = $this->findWaitingHumanTask($workflowInstanceId, $nodeId);
        $nodeExecution = $this->findCurrentNodeExecution($state, $node);

        $own = array_find(
            $this->assignmentsOf($state, $nodeExecution),
            fn (TaskAssignment $assignment): bool => $assignment->assignee() === $revokedBy
                && $assignment->status() === TaskAssignmentStatus::Delegated,
        );
        $delegate = array_find(
            $state->activeAssignmentsFor($nodeExecution),
            fn (TaskAssignment $assignment): bool => $assignment->onBehalfOf() === $revokedBy,
        );

        if ($own === null || $delegate === null) {
            throw TaskAssignmentConflict::noDelegation($revokedBy);
        }

        $delegate->cancel();
        $own->reactivate();

        return $this->save($this->recordEvent(
            $state,
            WorkflowEventType::HumanTaskDelegationRevoked,
            ['from' => $delegate->assignee(), 'to' => $revokedBy],
            actor: $revokedBy,
            nodeExecution: $nodeExecution,
        ));
    }

    /**
     * Add one more seat, for example when a threshold cannot be reached.
     */
    public function addAssignee(
        PublicId $workflowInstanceId,
        string $assignee,
        string $addedBy,
        string $reason,
        ?PublicId $nodeId = null,
    ): ExecutionState {
        $assignee = $this->requireText($assignee, 'An assignee is required.');
        $addedBy = $this->requireText($addedBy, 'An actor is required to add an assignee.');
        $reason = $this->requireText($reason, 'A reason is required to add an assignee.');

        [$state, , , $node] = $this->findWaitingHumanTask($workflowInstanceId, $nodeId);
        $nodeExecution = $this->findCurrentNodeExecution($state, $node);

        $state = $this->giveSeatTo($state, $node, $nodeExecution, $assignee, 'added_by', $addedBy);

        return $this->save($this->recordEvent(
            $state,
            WorkflowEventType::HumanTaskAssigneeAdded,
            ['assignee' => $assignee, 'reason' => $reason],
            actor: $addedBy,
            nodeExecution: $nodeExecution,
        ));
    }

    /**
     * Continue a returned workflow after the applicant resubmits (ADR-063).
     *
     * The human task is entered again with a new node execution, so the
     * returned execution stays in the history.
     */
    public function resubmit(
        PublicId $workflowInstanceId,
        string $resubmittedBy,
    ): ExecutionState {
        $resubmittedBy = $this->requireText(
            $resubmittedBy,
            'A resubmission actor is required.',
        );

        $state = $this->findExecution($workflowInstanceId);

        if ($state->instance()->status() !== WorkflowInstanceStatus::Returned) {
            throw WorkflowNotReturned::forInstance(
                $workflowInstanceId->toString(),
            );
        }

        $node = $this->findWorkflowVersion($state)->node(
            $this->returnedToken($state)->currentWorkflowNodeId(),
        ) ?? throw new LogicException(
            'The execution token references an unknown workflow node.',
        );

        $nodeExecution = NodeExecution::create(
            id: $this->identifierGenerator->generate(),
            workflowInstanceId: $state->instance()->id(),
            workflowNodeId: $node->id(),
        );

        $nodeExecution->start();
        $nodeExecution->wait([
            'resubmitted_by' => $resubmittedBy,
            'resubmitted_at' => $this->timestamp(),
        ]);
        // A resubmitted task gets a fresh deadline (ADR-086).
        $this->scheduleDeadline($node, $nodeExecution);

        $previousAssignee = $this->previousAssignee($state, $node);

        $state->instance()->resubmit();

        $state = $this->recordEvent(
            $state->withNodeExecution($nodeExecution),
            WorkflowEventType::HumanTaskResubmitted,
            actor: $resubmittedBy,
            nodeExecution: $nodeExecution,
        );

        // Who receives the resubmitted task is configured on the node (ADR-064).
        $state = match ($node->resubmissionAssignment()) {
            ResubmissionAssignment::PreviousAssignee => $this->assign(
                $state,
                $node,
                $nodeExecution,
                [$previousAssignee],
                'previous_assignee',
                $previousAssignee,
            ),
            ResubmissionAssignment::NodeAssignment => $this->assignTargets($state, $node, $nodeExecution, $node->assignees()),
            ResubmissionAssignment::SpecificAssignee => $this->assignTargets($state, $node, $nodeExecution, [$node->specificAssignee()]),
        };

        return $this->save($this->recordUnreachableApproval($state, $nodeExecution, $node));
    }

    /**
     * Record the reminders and overdue tasks whose time has passed (ADR-086).
     * Each is recorded once, in the same revision-checked save that marks
     * it, so running this again or in parallel cannot repeat it.
     */
    public function recordDueDeadlines(PublicId $workflowInstanceId): ExecutionState
    {
        $state = $this->findExecution($workflowInstanceId);
        $now = $this->clock->now();
        $recorded = false;

        if ($state->instance()->status() !== WorkflowInstanceStatus::Waiting) {
            return $state;
        }

        foreach ($state->nodeExecutions() as $nodeExecution) {
            if ($nodeExecution->needsReminder($now)) {
                $nodeExecution->markReminded($now);
                $state = $this->recordDeadlineEvent($state, WorkflowEventType::HumanTaskReminderDue, $nodeExecution);
                $recorded = true;
            }

            if ($nodeExecution->isNewlyOverdue($now)) {
                $nodeExecution->markOverdue($now);
                $state = $this->recordDeadlineEvent($state, WorkflowEventType::HumanTaskOverdue, $nodeExecution);
                $recorded = true;
            }
        }

        return $recorded ? $this->save($state) : $state;
    }

    private function recordDeadlineEvent(ExecutionState $state, WorkflowEventType $type, NodeExecution $nodeExecution): ExecutionState
    {
        return $this->recordEvent(
            $state,
            $type,
            [
                'node_id' => $nodeExecution->workflowNodeId()->toString(),
                'due_at' => $nodeExecution->dueAt()?->format(DATE_ATOM),
                // Hosts notify these people; the event is the only notification (ADR-086).
                'assignees' => array_map(
                    fn (TaskAssignment $assignment): string => $assignment->assignee(),
                    $state->activeAssignmentsFor($nodeExecution),
                ),
            ],
            nodeExecution: $nodeExecution,
        );
    }

    /**
     * Load an execution that must be waiting at a human task.
     *
     * @return array{ExecutionState, WorkflowVersion, ExecutionToken, WorkflowNode}
     */
    private function findWaitingHumanTask(PublicId $workflowInstanceId, ?PublicId $nodeId = null): array
    {
        $state = $this->findExecution($workflowInstanceId);
        $version = $this->findWorkflowVersion($state);

        if ($state->instance()->status() !== WorkflowInstanceStatus::Waiting) {
            throw HumanTaskNotWaiting::forInstance($workflowInstanceId->toString());
        }

        // Parallel branches can wait at several tasks at once (ADR-084).
        $waiting = [];

        foreach ($state->executionTokens() as $token) {
            $node = $version->node($token->currentWorkflowNodeId());

            if (
                $token->status() === ExecutionTokenStatus::Waiting
                && $node !== null
                && $node->type()->isHumanTask()
                && ($nodeId === null || $node->id()->equals($nodeId))
            ) {
                $waiting[] = [$token, $node];
            }
        }

        if ($waiting === []) {
            throw HumanTaskNotWaiting::forInstance($workflowInstanceId->toString());
        }

        if (count($waiting) > 1) {
            throw HumanTaskNotSpecified::forInstance($workflowInstanceId->toString());
        }

        return [$state, $version, $waiting[0][0], $waiting[0][1]];
    }

    private function requireText(string $value, string $message): string
    {
        $value = trim($value);

        if ($value === '') {
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    private function timestamp(): string
    {
        return $this->clock->now()
            ->setTimezone(new DateTimeZone('UTC'))
            ->format(DATE_ATOM);
    }

    /**
     * A human task runs no handler code, so it waits without a worker claim
     * until completeHumanTask() is called.
     */
    private function waitForHumanTask(
        ExecutionState $state,
        ExecutionToken $token,
        WorkflowNode $node,
        NodeExecution $nodeExecution,
    ): ExecutionState {
        $token->start();
        $nodeExecution->start();
        $nodeExecution->wait();
        $this->scheduleDeadline($node, $nodeExecution);
        $token->wait();

        $state = $this->recordEvent(
            $state,
            WorkflowEventType::HumanTaskWaiting,
            nodeExecution: $nodeExecution,
        );

        return $this->save($this->recordUnreachableApproval(
            $this->assignTargets($state, $node, $nodeExecution, $node->assignees()),
            $nodeExecution,
            $node,
        ));
    }

    private function scheduleDeadline(WorkflowNode $node, NodeExecution $nodeExecution): void
    {
        $deadline = $node->deadline();

        if ($deadline === null) {
            return;
        }

        $now = $this->clock->now();
        $nodeExecution->scheduleDeadline($deadline->dueAt($now), $deadline->remindAt($now));
    }

    /**
     * A threshold above the number of assignees can never be met. The task
     * keeps waiting (fail closed), and the event lets hosts alert someone.
     */
    private function recordUnreachableApproval(
        ExecutionState $state,
        NodeExecution $nodeExecution,
        WorkflowNode $node,
    ): ExecutionState {
        $approval = $node->approval();
        $assigned = count($this->seatsOf($state, $nodeExecution));
        $required = $approval->requiredApprovals($assigned);

        if (! $approval->isMultiApproval() || $assigned === 0 || $assigned >= $required) {
            return $state;
        }

        return $this->recordEvent(
            $state,
            WorkflowEventType::HumanTaskApprovalUnreachable,
            ['required' => $required, 'assigned' => $assigned],
            nodeExecution: $nodeExecution,
        );
    }

    /**
     * Resolve targets to actors once and keep the result as a snapshot (ADR-021).
     *
     * The resolver is host code, so this runs outside any transaction.
     *
     * @param  list<AssignmentTarget>  $targets
     */
    private function assignTargets(
        ExecutionState $state,
        WorkflowNode $node,
        NodeExecution $nodeExecution,
        array $targets,
    ): ExecutionState {
        foreach ($targets as $target) {
            $state = $this->assign(
                $state,
                $node,
                $nodeExecution,
                $this->assigneeResolver->resolve($target, $state->instance()),
                $target->type(),
                $target->id(),
            );
        }

        if ($state->activeAssignmentsFor($nodeExecution) === []) {
            $state = $this->recordEvent(
                $state,
                WorkflowEventType::HumanTaskUnassigned,
                nodeExecution: $nodeExecution,
            );
        }

        return $state;
    }

    /**
     * @param  list<string>  $assignees
     */
    private function assign(
        ExecutionState $state,
        WorkflowNode $node,
        NodeExecution $nodeExecution,
        array $assignees,
        string $targetType,
        string $targetId,
    ): ExecutionState {
        foreach ($assignees as $assignee) {
            // The same person may match several targets; keep the first.
            $alreadyAssigned = array_any(
                $state->activeAssignmentsFor($nodeExecution),
                fn (TaskAssignment $assignment): bool => $assignment->assignee() === $assignee,
            );

            if ($alreadyAssigned) {
                continue;
            }

            // Leave out people the task's separation of duties excludes (ADR-083).
            $excludedBy = $this->excludingRule($state, $node, $assignee);

            if ($excludedBy !== null) {
                $state = $this->recordEvent(
                    $state,
                    WorkflowEventType::HumanTaskAssigneeExcluded,
                    ['assignee' => $assignee, 'rule' => $excludedBy],
                    nodeExecution: $nodeExecution,
                );

                continue;
            }

            $state = $this->recordEvent(
                $state->withTaskAssignment(TaskAssignment::create(
                    id: $this->identifierGenerator->generate(),
                    workflowInstanceId: $state->instance()->id(),
                    nodeExecutionId: $nodeExecution->id(),
                    assignee: $assignee,
                    targetType: $targetType,
                    targetId: $targetId,
                    resolvedAt: $this->clock->now(),
                )),
                WorkflowEventType::HumanTaskAssigned,
                [
                    'assignee' => $assignee,
                    'target_type' => $targetType,
                    'target_id' => $targetId,
                ],
                nodeExecution: $nodeExecution,
            );
        }

        return $state;
    }

    /**
     * The deciding actor must hold an active assignment; the first decision
     * wins, so the other assignments are cancelled (ADR-074).
     */
    private function closeAssignments(
        ExecutionState $state,
        NodeExecution $nodeExecution,
        string $actor,
        ?string $outcome = null,
    ): void {
        $this->activeAssignmentOf($state, $nodeExecution, $actor);

        foreach ($state->activeAssignmentsFor($nodeExecution) as $assignment) {
            $assignment->assignee() === $actor
                ? $assignment->complete($outcome)
                : $assignment->cancel();
        }
    }

    private function activeAssignmentOf(
        ExecutionState $state,
        NodeExecution $nodeExecution,
        string $actor,
    ): TaskAssignment {
        return array_find(
            $state->activeAssignmentsFor($nodeExecution),
            fn (TaskAssignment $assignment): bool => $assignment->assignee() === $actor,
        ) ?? throw NotAssignedToTask::forActor($actor);
    }

    /**
     * Every assignment of a task execution, including ones that moved on.
     *
     * @return list<TaskAssignment>
     */
    private function assignmentsOf(ExecutionState $state, NodeExecution $nodeExecution): array
    {
        return array_values(array_filter(
            $state->taskAssignments(),
            fn (TaskAssignment $assignment): bool => $assignment->nodeExecutionId()->equals($nodeExecution->id()),
        ));
    }

    /**
     * The seats of a task execution, decided or not: the people the approval
     * count is based on (ADR-081, ADR-082).
     *
     * @return list<TaskAssignment>
     */
    private function seatsOf(ExecutionState $state, NodeExecution $nodeExecution): array
    {
        return array_values(array_filter(
            $this->assignmentsOf($state, $nodeExecution),
            fn (TaskAssignment $assignment): bool => $assignment->holdsSeat(),
        ));
    }

    /**
     * Give a seat to an actor: a new assignment, or their earlier undecided
     * one reopened, since each actor has one assignment per task. Refuses an
     * actor who already holds a seat, so a move never adds a vote.
     */
    private function giveSeatTo(
        ExecutionState $state,
        WorkflowNode $node,
        NodeExecution $nodeExecution,
        string $assignee,
        string $targetType,
        string $targetId,
        ?string $onBehalfOf = null,
    ): ExecutionState {
        $this->assertNotExcluded($state, $node, $assignee);

        $existing = array_find(
            $this->assignmentsOf($state, $nodeExecution),
            fn (TaskAssignment $assignment): bool => $assignment->assignee() === $assignee,
        );

        if ($existing === null) {
            return $state->withTaskAssignment(TaskAssignment::create(
                id: $this->identifierGenerator->generate(),
                workflowInstanceId: $state->instance()->id(),
                nodeExecutionId: $nodeExecution->id(),
                assignee: $assignee,
                targetType: $targetType,
                targetId: $targetId,
                resolvedAt: $this->clock->now(),
                onBehalfOf: $onBehalfOf,
            ));
        }

        if ($existing->isActive()) {
            throw TaskAssignmentConflict::alreadyAssigned($assignee);
        }

        if ($existing->status() === TaskAssignmentStatus::Completed) {
            throw TaskAssignmentConflict::alreadyDecided($assignee);
        }

        $existing->reactivate($onBehalfOf);

        return $state;
    }

    /**
     * The separation-of-duties rule that excludes an actor from deciding a
     * task, or null when none does (ADR-083).
     */
    private function excludingRule(ExecutionState $state, WorkflowNode $node, string $actor): ?string
    {
        $rules = $node->separationOfDuties();

        if ($rules->excludeStarter() && $state->instance()->startedBy() === $actor) {
            return 'exclude_starter';
        }

        if (in_array($actor, $this->decidersOf($state, $rules->excludeDecidersOf()), true)) {
            return 'exclude_deciders_of';
        }

        return null;
    }

    private function assertNotExcluded(ExecutionState $state, WorkflowNode $node, string $actor): void
    {
        $rule = $this->excludingRule($state, $node, $actor);

        if ($rule !== null) {
            throw SeparationOfDutiesViolation::forActor($actor, $rule);
        }
    }

    /**
     * Everyone who decided one of the given tasks: the assignees who chose
     * an outcome, and anyone a delegate decided for.
     *
     * @param  list<PublicId>  $nodeIds
     * @return list<string>
     */
    private function decidersOf(ExecutionState $state, array $nodeIds): array
    {
        if ($nodeIds === []) {
            return [];
        }

        $executionIds = [];

        foreach ($state->nodeExecutions() as $execution) {
            if (array_any($nodeIds, fn (PublicId $nodeId): bool => $nodeId->equals($execution->workflowNodeId()))) {
                $executionIds[] = $execution->id()->toString();
            }
        }

        $deciders = [];

        foreach ($state->taskAssignments() as $assignment) {
            if ($assignment->outcome() === null || ! in_array($assignment->nodeExecutionId()->toString(), $executionIds, true)) {
                continue;
            }

            $deciders[] = $assignment->assignee();

            if ($assignment->onBehalfOf() !== null) {
                $deciders[] = $assignment->onBehalfOf();
            }
        }

        return $deciders;
    }

    /**
     * @return array{on_behalf_of?: string}
     */
    private function delegationData(TaskAssignment $assignment): array
    {
        return $assignment->onBehalfOf() === null ? [] : ['on_behalf_of' => $assignment->onBehalfOf()];
    }

    private function approvalsFor(ExecutionState $state, NodeExecution $nodeExecution, string $outcome): int
    {
        return count(array_filter(
            $this->seatsOf($state, $nodeExecution),
            fn (TaskAssignment $assignment): bool => $assignment->outcome() === $outcome,
        ));
    }

    /**
     * The actor who returned the task for clarification.
     */
    private function previousAssignee(ExecutionState $state, WorkflowNode $node): string
    {
        $returned = array_find(
            array_reverse($state->nodeExecutions()),
            fn (NodeExecution $execution): bool => $execution->workflowNodeId()->equals($node->id())
                && $execution->status() === NodeExecutionStatus::Returned,
        );

        $returnedBy = $returned?->output()['returned_by'] ?? null;

        if (! is_string($returnedBy)) {
            throw new LogicException('The returned human task has no recorded actor.');
        }

        return $returnedBy;
    }

    private function rejectUnsupportedTransition(
        ExecutionState $state,
        ExecutionToken $token,
        string $message,
        ?PublicId $claimId = null,
    ): never {
        $token->fail();
        $this->cancelOtherTokens($state, $token);
        $state->instance()->fail();

        $state = $this->recordEvent(
            $state,
            WorkflowEventType::WorkflowFailed,
            ['reason' => $message],
        );

        if ($claimId === null) {
            $this->save($state);
        } else {
            $this->saveClaimed(
                state: $state,
                tokenId: $token->id(),
                claimId: $claimId,
            );
        }

        throw new LogicException($message);
    }

    private function advance(
        ExecutionState $state,
        WorkflowVersion $version,
        ExecutionToken $token,
        WorkflowNode $currentNode,
        ?PublicId $claimId = null,
        ?string $outcome = null,
    ): ExecutionState {
        // A human task follows the transition named by its outcome (ADR-068).
        $outgoing = array_values(array_filter(
            $version->transitions(),
            fn ($transition): bool => $transition->sourceNodeId()->equals(
                $currentNode->id(),
            ) && (
                ! $currentNode->type()->isHumanTask()
                || $transition->outcome() === $outcome
            ),
        ));

        try {
            $selection = $this->transitionSelector->select(
                $outgoing,
                $state->instance()->executionContext()->data(),
            );
        } catch (DomainException $exception) {
            // No match or an ambiguous match fails the workflow (ADR-067).
            $this->rejectUnsupportedTransition(
                $state,
                $token,
                $exception->getMessage(),
                $claimId,
            );
        }

        $transition = $selection->transition();

        if (! in_array(
            $transition->type(),
            [TransitionType::Exclusive, TransitionType::Fallback],
            true,
        )) {
            $this->rejectUnsupportedTransition(
                $state,
                $token,
                'The sequential execution engine does not support this transition type.',
                $claimId,
            );
        }

        $target = $version->node($transition->targetNodeId());

        if ($target === null) {
            $this->rejectUnsupportedTransition(
                $state,
                $token,
                'A workflow transition references an unknown target node.',
                $claimId,
            );
        }

        if ($this->hasReachedLoopLimit($state, $transition)) {
            $this->rejectUnsupportedTransition(
                $state,
                $token,
                'The workflow loop transition has reached its iteration limit.',
                $claimId,
            );
        }

        $token->moveTo($target->id());

        $nextNodeExecution = NodeExecution::create(
            id: $this->identifierGenerator->generate(),
            workflowInstanceId: $state->instance()->id(),
            workflowNodeId: $target->id(),
            enteredViaTransitionId: $transition->id(),
        );

        // Record the route taken and every condition evaluated for it (ADR-067).
        $nextState = $this->recordEvent(
            $state->withNodeExecution($nextNodeExecution),
            WorkflowEventType::TransitionFollowed,
            [
                'transition_id' => $transition->id()->toString(),
                'from_node_id' => $currentNode->id()->toString(),
                'to_node_id' => $target->id()->toString(),
                'evaluated_conditions' => $selection->evaluatedConditions(),
            ],
            nodeExecution: $nextNodeExecution,
        );

        if ($claimId === null) {
            return $this->save($nextState);
        }

        return $this->saveClaimed(
            state: $nextState,
            tokenId: $token->id(),
            claimId: $claimId,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function recordEvent(
        ExecutionState $state,
        WorkflowEventType $type,
        array $data = [],
        ?string $actor = null,
        ?NodeExecution $nodeExecution = null,
    ): ExecutionState {
        return $state->withEvent(
            $this->event($state, $type, $data, $actor, $nodeExecution),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function event(
        ExecutionState $state,
        WorkflowEventType $type,
        array $data = [],
        ?string $actor = null,
        ?NodeExecution $nodeExecution = null,
    ): WorkflowEvent {
        return new WorkflowEvent(
            id: $this->identifierGenerator->generate(),
            workflowInstanceId: $state->instance()->id(),
            type: $type,
            occurredAt: $this->clock->now(),
            data: $data,
            actor: $actor,
            nodeExecutionId: $nodeExecution?->id(),
        );
    }

    /**
     * Whether a loop transition was already followed as often as it allows (ADR-071).
     */
    private function hasReachedLoopLimit(
        ExecutionState $state,
        WorkflowTransition $transition,
    ): bool {
        $maxIterations = $transition->maxIterations();

        if ($maxIterations === null) {
            return false;
        }

        $timesFollowed = count(array_filter(
            $state->nodeExecutions(),
            fn (NodeExecution $execution): bool => $execution->enteredViaTransitionId()?->equals($transition->id()) === true,
        ));

        return $timesFollowed >= $maxIterations;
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
            ?? throw WorkflowExecutionNotFound::withId($id->toString());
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

    /**
     * The next token that can run: a created or ready one, or the running
     * token being recovered.
     */
    private function nextToken(ExecutionState $state, bool $recovering): ?ExecutionToken
    {
        if ($state->instance()->status() !== WorkflowInstanceStatus::Running) {
            return null;
        }

        if ($recovering) {
            return $this->runningToken($state);
        }

        return array_find(
            $state->executionTokens(),
            fn (ExecutionToken $token): bool => in_array(
                $token->status(),
                [ExecutionTokenStatus::Created, ExecutionTokenStatus::Ready],
                true,
            ),
        );
    }

    /**
     * Nothing can run any more: the workflow waits if a task or an action
     * waits. A token waiting at a parallel split waits for its join instead.
     */
    private function settle(ExecutionState $state, WorkflowVersion $version): ExecutionState
    {
        if ($state->instance()->status() !== WorkflowInstanceStatus::Running) {
            return $state;
        }

        $waits = array_any(
            $state->executionTokens(),
            fn (ExecutionToken $token): bool => $token->status() === ExecutionTokenStatus::Waiting
                && $version->node($token->currentWorkflowNodeId())?->type()->isParallel() === false,
        );

        if (! $waits) {
            return $state;
        }

        $state->instance()->wait();

        return $this->save($state);
    }

    /**
     * Start one token per branch; the main token waits at the split until
     * the join continues it (ADR-084).
     */
    private function split(
        ExecutionState $state,
        WorkflowVersion $version,
        ExecutionToken $token,
        WorkflowNode $node,
        NodeExecution $nodeExecution,
    ): ExecutionState {
        $token->start();
        $nodeExecution->start();
        $nodeExecution->complete();

        foreach ($version->transitions() as $transition) {
            if (! $transition->sourceNodeId()->equals($node->id())) {
                continue;
            }

            $branchExecution = NodeExecution::create(
                id: $this->identifierGenerator->generate(),
                workflowInstanceId: $state->instance()->id(),
                workflowNodeId: $transition->targetNodeId(),
                enteredViaTransitionId: $transition->id(),
            );

            $state = $this->recordEvent(
                $state
                    ->withExecutionToken(ExecutionToken::create(
                        id: $this->identifierGenerator->generate(),
                        workflowInstanceId: $state->instance()->id(),
                        initialWorkflowNodeId: $transition->targetNodeId(),
                        splitExecutionId: $nodeExecution->id(),
                    ))
                    ->withNodeExecution($branchExecution),
                WorkflowEventType::TransitionFollowed,
                [
                    'transition_id' => $transition->id()->toString(),
                    'from_node_id' => $node->id()->toString(),
                    'to_node_id' => $transition->targetNodeId()->toString(),
                    'evaluated_conditions' => [],
                ],
                nodeExecution: $branchExecution,
            );
        }

        $token->wait();

        return $this->save($state);
    }

    /**
     * A branch arrives at its join. Once enough branches arrived, the other
     * branches are cancelled and the main token continues after the join.
     */
    private function arriveAtJoin(
        ExecutionState $state,
        WorkflowVersion $version,
        ExecutionToken $token,
        WorkflowNode $join,
        NodeExecution $nodeExecution,
    ): ExecutionState {
        $token->start();
        $nodeExecution->start();
        $nodeExecution->complete();
        $token->complete();

        $splitExecutionId = $token->splitExecutionId()
            ?? throw new LogicException('A join was reached outside a parallel branch.');

        $branches = array_values(array_filter(
            $state->executionTokens(),
            fn (ExecutionToken $branch): bool => $branch->splitExecutionId()?->equals($splitExecutionId) === true,
        ));
        $arrived = count(array_filter(
            $branches,
            fn (ExecutionToken $branch): bool => $branch->status() === ExecutionTokenStatus::Completed
                && $branch->currentWorkflowNodeId()->equals($join->id()),
        ));

        if ($arrived !== $join->joinRule()->requiredArrivals(count($branches))) {
            return $this->save($state);
        }

        $cancelled = 0;

        foreach ($branches as $branch) {
            if ($this->isActiveToken($branch)) {
                $this->cancelBranch($state, $branch);
                $cancelled++;
            }
        }

        $splitExecution = array_find(
            $state->nodeExecutions(),
            fn (NodeExecution $execution): bool => $execution->id()->equals($splitExecutionId),
        ) ?? throw new LogicException('A parallel branch references an unknown split.');

        $parent = array_find(
            $state->executionTokens(),
            fn (ExecutionToken $candidate): bool => $candidate->status() === ExecutionTokenStatus::Waiting
                && $candidate->currentWorkflowNodeId()->equals($splitExecution->workflowNodeId()),
        ) ?? throw new LogicException('No token waits at the parallel split of this join.');

        $state = $this->recordEvent(
            $state,
            WorkflowEventType::ParallelJoined,
            [
                'split_node_id' => $splitExecution->workflowNodeId()->toString(),
                'join_node_id' => $join->id()->toString(),
                'arrived' => $arrived,
                'cancelled' => $cancelled,
            ],
            nodeExecution: $nodeExecution,
        );

        $parent->resume();
        $parent->start();

        return $this->advance($state, $version, $parent, $join);
    }

    private function isActiveToken(ExecutionToken $token): bool
    {
        return in_array(
            $token->status(),
            [ExecutionTokenStatus::Created, ExecutionTokenStatus::Ready, ExecutionTokenStatus::Running, ExecutionTokenStatus::Waiting],
            true,
        );
    }

    /**
     * Cancel a branch with its current step and assignments, and the branches
     * of any nested split it waits at.
     */
    private function cancelBranch(ExecutionState $state, ExecutionToken $token): void
    {
        $execution = $this->latestExecutionOf($state, $token->currentWorkflowNodeId());

        foreach ($state->executionTokens() as $nested) {
            if ($execution !== null && $nested->splitExecutionId()?->equals($execution->id()) === true && $this->isActiveToken($nested)) {
                $this->cancelBranch($state, $nested);
            }
        }

        $this->cancelToken($state, $token);
    }

    /**
     * When the workflow fails, its other paths stop too.
     */
    private function cancelOtherTokens(ExecutionState $state, ExecutionToken $failed): void
    {
        foreach ($state->executionTokens() as $token) {
            if (! $token->id()->equals($failed->id()) && $this->isActiveToken($token)) {
                $this->cancelToken($state, $token);
            }
        }
    }

    private function cancelToken(ExecutionState $state, ExecutionToken $token): void
    {
        $execution = $this->latestExecutionOf($state, $token->currentWorkflowNodeId());

        if ($execution !== null && in_array(
            $execution->status(),
            [NodeExecutionStatus::Pending, NodeExecutionStatus::Running, NodeExecutionStatus::Waiting],
            true,
        )) {
            $execution->cancel();

            foreach ($state->activeAssignmentsFor($execution) as $assignment) {
                $assignment->cancel();
            }
        }

        $token->cancel();
    }

    private function latestExecutionOf(ExecutionState $state, PublicId $nodeId): ?NodeExecution
    {
        return array_find(
            array_reverse($state->nodeExecutions()),
            fn (NodeExecution $execution): bool => $execution->workflowNodeId()->equals($nodeId),
        );
    }

    private function tokenById(ExecutionState $state, PublicId $tokenId): ExecutionToken
    {
        return array_find(
            $state->executionTokens(),
            fn (ExecutionToken $token): bool => $token->id()->equals($tokenId),
        ) ?? throw new LogicException('The execution token does not exist.');
    }

    private function runningToken(ExecutionState $state): ExecutionToken
    {
        $running = array_values(array_filter(
            $state->executionTokens(),
            fn (ExecutionToken $token): bool => $token->status() === ExecutionTokenStatus::Running,
        ));

        if (count($running) !== 1) {
            throw new LogicException('Only a running execution token can be recovered.');
        }

        return $running[0];
    }

    /**
     * The token whose human task was returned for clarification.
     */
    private function returnedToken(ExecutionState $state): ExecutionToken
    {
        return array_find(
            $state->executionTokens(),
            fn (ExecutionToken $token): bool => $token->status() === ExecutionTokenStatus::Waiting
                && $this->latestExecutionOf($state, $token->currentWorkflowNodeId())?->status() === NodeExecutionStatus::Returned,
        ) ?? throw new LogicException('No human task of this workflow was returned.');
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

    private function saveClaimed(
        ExecutionState $state,
        PublicId $tokenId,
        PublicId $claimId,
    ): ExecutionState {
        return $this->executionRepository->saveClaimed(
            state: $state,
            expectedRevision: $state->revision(),
            tokenId: $tokenId,
            claimId: $claimId,
            now: $this->clock->now(),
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
