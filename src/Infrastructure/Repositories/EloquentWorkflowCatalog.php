<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowCatalog;
use NavinPrakash\LaravelWorkflow\Application\DTOs\VersionSummary;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowDefinitionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowVersionModel;

final readonly class EloquentWorkflowCatalog implements WorkflowCatalog
{
    private const MAX_LIMIT = 200;

    public function workflows(int $limit = 50, ?PublicId $after = null): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException(sprintf(
                'The workflow list limit must be between 1 and %d.',
                self::MAX_LIMIT,
            ));
        }

        $query = WorkflowDefinitionModel::query()->orderBy('id')->limit($limit);

        if ($after !== null) {
            $afterId = WorkflowDefinitionModel::query()
                ->where('public_id', $after->toString())
                ->value('id');

            // An unknown cursor would silently restart from the first page.
            if ($afterId === null) {
                throw new InvalidArgumentException('The workflow list cursor does not exist.');
            }

            $query->where('id', '>', $afterId);
        }

        return array_values($query->toBase()->get(['public_id', 'key', 'name', 'status'])
            ->map(fn (object $row): WorkflowDefinition => WorkflowDefinition::reconstitute(
                id: PublicId::fromString((string) $row->public_id),
                key: (string) $row->key,
                name: (string) $row->name,
                status: WorkflowDefinitionStatus::from((string) $row->status),
            ))->all());
    }

    public function versionsOf(PublicId $definitionId): array
    {
        $definitions = (new WorkflowDefinitionModel)->getTable();
        $versions = (new WorkflowVersionModel)->getTable();

        return array_values(WorkflowVersionModel::query()
            ->join($definitions, "{$definitions}.id", '=', "{$versions}.workflow_definition_id")
            ->where("{$definitions}.public_id", $definitionId->toString())
            ->orderByDesc("{$versions}.number")
            ->toBase()
            ->get([
                "{$versions}.public_id",
                "{$versions}.number",
                "{$versions}.status",
                "{$versions}.revision",
                "{$versions}.created_at",
                "{$versions}.updated_at",
            ])
            ->map(fn (object $row): VersionSummary => new VersionSummary(
                id: PublicId::fromString((string) $row->public_id),
                number: (int) $row->number,
                status: WorkflowVersionStatus::from((string) $row->status),
                revision: (int) $row->revision,
                createdAt: $this->utc((string) $row->created_at),
                updatedAt: $this->utc((string) $row->updated_at),
            ))->all());
    }

    private function utc(string $timestamp): DateTimeImmutable
    {
        return new DateTimeImmutable($timestamp, new DateTimeZone('UTC'));
    }
}
