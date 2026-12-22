<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models;

/**
 * @property-read int $id
 * @property-read int $workflow_version_id
 * @property-read array<string, mixed> $layout
 */
class WorkflowVersionLayoutModel extends WorkflowModel
{
    protected $guarded = ['id'];

    protected function tableSuffix(): string
    {
        return 'version_layouts';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'layout' => 'array',
        ];
    }
}
