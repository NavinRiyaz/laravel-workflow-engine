<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Repositories;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowDefinitionRepository;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowKeyAlreadyExists;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowDefinitionStatus;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;

class EloquentWorkflowDefinitionRepository implements WorkflowDefinitionRepository
{
    public function findById(PublicId $id): ?WorkflowDefinition
    {
        return $this->toDomain(
            WorkflowDefinitionModel::query()->where('public_id', $id->toString())->first()
        );
    }

    public function findByKey(string $key): ?WorkflowDefinition
    {
        return $this->toDomain(
            WorkflowDefinitionModel::query()->where('key', $key)->first()
        );
    }

    public function save(WorkflowDefinition $definition): void
    {
        DB::transaction(function () use ($definition): void {
            $existingDefinition = WorkflowDefinitionModel::query()
                ->where('public_id', $definition->id()->toString())
                ->lockForUpdate()
                ->first();

            if ($existingDefinition === null) {
                if ($definition->status() !== WorkflowDefinitionStatus::Active) {
                    throw new LogicException(
                        'Only an active workflow definition can be initially persisted.'
                    );
                }

                try {
                    WorkflowDefinitionModel::query()->create([
                        'public_id' => $definition->id()->toString(),
                        'key' => $definition->key(),
                        'name' => $definition->name(),
                        'status' => $definition->status()->value,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    // The public ID was checked above, so the key is taken.
                    throw WorkflowKeyAlreadyExists::forKey($definition->key());
                }

                return;
            }

            $currentStatus = WorkflowDefinitionStatus::from(
                (string) $existingDefinition->status
            );

            if (
                $currentStatus === WorkflowDefinitionStatus::Active
                && $definition->status() === WorkflowDefinitionStatus::Active
            ) {
                throw new LogicException(
                    'The workflow definition has already been persisted.'
                );
            }

            if (
                $currentStatus !== WorkflowDefinitionStatus::Active
                || $definition->status() !== WorkflowDefinitionStatus::Retired
            ) {
                throw new LogicException(
                    'The workflow definition has an invalid lifecycle transition.'
                );
            }

            $existingDefinition->status = $definition->status()->value;
            $existingDefinition->save();
        });
    }

    private function toDomain(?WorkflowDefinitionModel $definitionModel): ?WorkflowDefinition
    {
        if ($definitionModel === null) {
            return null;
        }

        return WorkflowDefinition::reconstitute(
            PublicId::fromString((string) $definitionModel->public_id),
            (string) $definitionModel->key,
            (string) $definitionModel->name,
            WorkflowDefinitionStatus::from((string) $definitionModel->status),
        );
    }
}
