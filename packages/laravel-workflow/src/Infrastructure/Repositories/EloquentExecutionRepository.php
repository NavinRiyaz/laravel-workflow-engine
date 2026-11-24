<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Repositories;

use Illuminate\Support\Facades\DB;
use LogicException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\ExecutionRepository;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionState;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\ExecutionToken;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\NodeExecution;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\ExecutionTokenStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\NodeExecutionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects\ExecutionContext;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\ExecutionTokenModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\NodeExecutionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowInstanceModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowNodeModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowVersionModel;

final class EloquentExecutionRepository implements ExecutionRepository
{
    public function create(ExecutionState $state): ExecutionState
    {
        if ($state->revision() !== 0) {
            throw new LogicException(
                'A new workflow execution must start at revision zero.'
            );
        }

        DB::transaction(function () use ($state): void {
            $version = WorkflowVersionModel::query()
                ->where(
                    'public_id',
                    $state->instance()->workflowVersionId()->toString(),
                )
                ->lockForUpdate()
                ->first();

            if ($version === null) {
                throw new LogicException(
                    'The workflow version for this execution does not exist.'
                );
            }

            if ($version->status !== WorkflowVersionStatus::Published->value) {
                throw new LogicException(
                    'A new execution requires a published workflow version.'
                );
            }

            $instance = WorkflowInstanceModel::query()->create([
                'public_id' => $state->instance()->id()->toString(),
                'workflow_version_id' => $version->getKey(),
                'subject_type' => $state->instance()->subjectType(),
                'subject_id' => $state->instance()->subjectId(),
                'status' => $state->instance()->status()->value,
                'context' => $state->instance()->executionContext()->data(),
                'context_version' => $state->instance()->executionContext()->version(),
                'execution_revision' => 0,
            ]);

            $nodeIds = $this->nodeIdMap((int) $version->getKey());

            foreach ($state->nodeExecutions() as $nodeExecution) {
                $this->persistNodeExecution(
                    $nodeExecution,
                    $instance,
                    (int) $version->getKey(),
                    $nodeIds,
                );
            }

            foreach ($state->executionTokens() as $token) {
                $this->persistExecutionToken(
                    $token,
                    $instance,
                    (int) $version->getKey(),
                    $nodeIds,
                );
            }
        });

        return $this->findById($state->instance()->id())
            ?? throw new LogicException(
                'The created workflow execution could not be reconstituted.'
            );
    }

    public function findById(PublicId $id): ?ExecutionState
    {
        $instance = WorkflowInstanceModel::query()
            ->where('public_id', $id->toString())
            ->first();

        if ($instance === null) {
            return null;
        }

        $version = WorkflowVersionModel::query()
            ->find($instance->workflow_version_id);

        if ($version === null) {
            throw new LogicException(
                'The workflow instance references a missing workflow version.'
            );
        }

        $workflowInstance = WorkflowInstance::reconstitute(
            id: PublicId::fromString((string) $instance->public_id),
            workflowVersionId: PublicId::fromString((string) $version->public_id),
            subjectType: (string) $instance->subject_type,
            subjectId: (string) $instance->subject_id,
            status: WorkflowInstanceStatus::from((string) $instance->status),
            executionContext: new ExecutionContext(
                version: (int) $instance->context_version,
                data: $instance->context ?? [],
            ),
        );

        $nodeIds = $this->nodeIdMap((int) $version->getKey());
        $nodeExecutions = [];

        foreach (
            NodeExecutionModel::query()
                ->where('workflow_instance_id', $instance->getKey())
                ->orderBy('id')
                ->get() as $nodeExecutionModel
        ) {
            $nodeId = $this->publicNodeId(
                (int) $nodeExecutionModel->workflow_node_id,
                $nodeIds,
            );

            $nodeExecutions[] = NodeExecution::reconstitute(
                id: PublicId::fromString((string) $nodeExecutionModel->public_id),
                workflowInstanceId: $workflowInstance->id(),
                workflowNodeId: $nodeId,
                status: NodeExecutionStatus::from(
                    (string) $nodeExecutionModel->status
                ),
                output: $nodeExecutionModel->output ?? [],
            );
        }

        $executionTokens = [];

        foreach (
            ExecutionTokenModel::query()
                ->where('workflow_instance_id', $instance->getKey())
                ->orderBy('id')
                ->get() as $tokenModel
        ) {
            $currentNodeId = $this->publicNodeId(
                (int) $tokenModel->current_workflow_node_id,
                $nodeIds,
            );

            $executionTokens[] = ExecutionToken::reconstitute(
                id: PublicId::fromString((string) $tokenModel->public_id),
                workflowInstanceId: $workflowInstance->id(),
                currentWorkflowNodeId: $currentNodeId,
                status: ExecutionTokenStatus::from(
                    (string) $tokenModel->status
                ),
            );
        }

        return new ExecutionState(
            instance: $workflowInstance,
            nodeExecutions: $nodeExecutions,
            executionTokens: $executionTokens,
            revision: (int) $instance->execution_revision,
        );
    }

    public function save(
        ExecutionState $state,
        int $expectedRevision,
    ): ExecutionState {
        if ($expectedRevision < 0 || $state->revision() !== $expectedRevision) {
            throw ExecutionConcurrencyException::forInstance(
                $state->instance()->id()->toString()
            );
        }

        if ($expectedRevision === PHP_INT_MAX) {
            throw new LogicException(
                'The workflow execution revision cannot be incremented further.'
            );
        }

        DB::transaction(function () use ($state, $expectedRevision): void {
            $instance = WorkflowInstanceModel::query()
                ->where(
                    'public_id',
                    $state->instance()->id()->toString(),
                )
                ->lockForUpdate()
                ->first();

            if ($instance === null) {
                throw new LogicException(
                    'The workflow execution does not exist.'
                );
            }

            if ((int) $instance->execution_revision !== $expectedRevision) {
                throw ExecutionConcurrencyException::forInstance(
                    $state->instance()->id()->toString()
                );
            }

            $version = WorkflowVersionModel::query()
                ->find($instance->workflow_version_id);

            if (
                $version === null
                || (string) $version->public_id
                    !== $state->instance()->workflowVersionId()->toString()
            ) {
                throw new LogicException(
                    'The workflow execution cannot be moved to another workflow version.'
                );
            }

            $nodeIds = $this->nodeIdMap((int) $version->getKey());

            $instance->update([
                'status' => $state->instance()->status()->value,
                'context' => $state->instance()->executionContext()->data(),
                'context_version' => $state->instance()->executionContext()->version(),
            ]);

            foreach ($state->nodeExecutions() as $nodeExecution) {
                $this->persistNodeExecution(
                    $nodeExecution,
                    $instance,
                    (int) $version->getKey(),
                    $nodeIds,
                );
            }

            foreach ($state->executionTokens() as $token) {
                $this->persistExecutionToken(
                    $token,
                    $instance,
                    (int) $version->getKey(),
                    $nodeIds,
                );
            }

            $instance->update([
                'execution_revision' => $expectedRevision + 1,
            ]);
        });

        return $this->findById($state->instance()->id())
            ?? throw new LogicException(
                'The saved workflow execution could not be reconstituted.'
            );
    }

    /**
     * @return array<string, int>
     */
    private function nodeIdMap(int $workflowVersionId): array
    {
        $nodeIds = [];

        foreach (
            WorkflowNodeModel::query()
                ->where('workflow_version_id', $workflowVersionId)
                ->get(['id', 'public_id']) as $node
        ) {
            $nodeIds[(string) $node->public_id] = (int) $node->getKey();
        }

        return $nodeIds;
    }

    /**
     * @param  array<string, int>  $nodeIds
     */
    private function publicNodeId(int $internalNodeId, array $nodeIds): PublicId
    {
        $publicId = array_search($internalNodeId, $nodeIds, true);

        if ($publicId === false) {
            throw new LogicException(
                'An execution record references a node outside its workflow version.'
            );
        }

        return PublicId::fromString($publicId);
    }

    /**
     * @param  array<string, int>  $nodeIds
     */
    private function persistNodeExecution(
        NodeExecution $nodeExecution,
        WorkflowInstanceModel $instance,
        int $workflowVersionId,
        array $nodeIds,
    ): void {
        $nodeId = $nodeIds[$nodeExecution->workflowNodeId()->toString()] ?? null;

        if ($nodeId === null) {
            throw new LogicException(
                'A node execution references a node outside its workflow version.'
            );
        }

        $model = NodeExecutionModel::query()
            ->where('public_id', $nodeExecution->id()->toString())
            ->first();

        if ($model !== null) {
            if (
                (int) $model->workflow_instance_id !== (int) $instance->getKey()
                || (int) $model->workflow_version_id !== $workflowVersionId
                || (int) $model->workflow_node_id !== $nodeId
            ) {
                throw new LogicException(
                    'An existing node execution cannot be reassigned.'
                );
            }

            $model->update([
                'status' => $nodeExecution->status()->value,
                'output' => $nodeExecution->output(),
            ]);

            return;
        }

        NodeExecutionModel::query()->create([
            'public_id' => $nodeExecution->id()->toString(),
            'workflow_instance_id' => $instance->getKey(),
            'workflow_version_id' => $workflowVersionId,
            'workflow_node_id' => $nodeId,
            'status' => $nodeExecution->status()->value,
            'output' => $nodeExecution->output(),
        ]);
    }

    /**
     * @param  array<string, int>  $nodeIds
     */
    private function persistExecutionToken(
        ExecutionToken $token,
        WorkflowInstanceModel $instance,
        int $workflowVersionId,
        array $nodeIds,
    ): void {
        $nodeId = $nodeIds[$token->currentWorkflowNodeId()->toString()] ?? null;

        if ($nodeId === null) {
            throw new LogicException(
                'An execution token references a node outside its workflow version.'
            );
        }

        $model = ExecutionTokenModel::query()
            ->where('public_id', $token->id()->toString())
            ->first();

        if ($model !== null) {
            if (
                (int) $model->workflow_instance_id !== (int) $instance->getKey()
                || (int) $model->workflow_version_id !== $workflowVersionId
            ) {
                throw new LogicException(
                    'An existing execution token cannot be reassigned.'
                );
            }

            $model->update([
                'current_workflow_node_id' => $nodeId,
                'status' => $token->status()->value,
            ]);

            return;
        }

        ExecutionTokenModel::query()->create([
            'public_id' => $token->id()->toString(),
            'workflow_instance_id' => $instance->getKey(),
            'workflow_version_id' => $workflowVersionId,
            'current_workflow_node_id' => $nodeId,
            'status' => $token->status()->value,
        ]);
    }
}
