<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Repositories;

use LogicException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowLayoutRepository;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowLayout;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowVersionLayoutModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowVersionModel;

final readonly class EloquentWorkflowLayoutRepository implements WorkflowLayoutRepository
{
    public function find(PublicId $versionId): ?WorkflowLayout
    {
        $layouts = (new WorkflowVersionLayoutModel)->getTable();
        $versions = (new WorkflowVersionModel)->getTable();

        $layout = WorkflowVersionLayoutModel::query()
            ->join($versions, "{$versions}.id", '=', "{$layouts}.workflow_version_id")
            ->where("{$versions}.public_id", $versionId->toString())
            ->toBase()
            ->value("{$layouts}.layout");

        if ($layout === null) {
            return null;
        }

        $decoded = json_decode((string) $layout, true, flags: JSON_THROW_ON_ERROR);

        return WorkflowLayout::fromArray(is_array($decoded) ? $decoded : []);
    }

    public function save(PublicId $versionId, WorkflowLayout $layout): void
    {
        $versionKey = WorkflowVersionModel::query()
            ->where('public_id', $versionId->toString())
            ->value('id')
            ?? throw new LogicException('The workflow version for this layout does not exist.');

        WorkflowVersionLayoutModel::query()->updateOrCreate(
            ['workflow_version_id' => $versionKey],
            ['layout' => $layout->toArray()],
        );
    }
}
