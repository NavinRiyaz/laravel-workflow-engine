<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use NavinPrakash\LaravelWorkflow\Application\DTOs\VersionSummary;

final class VersionSummaryResource extends JsonResource
{
    public function __construct(VersionSummary $version)
    {
        parent::__construct($version);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var VersionSummary $version */
        $version = $this->resource;

        return [
            'id' => $version->id()->toString(),
            'number' => $version->number(),
            'status' => $version->status()->value,
            'revision' => $version->revision(),
            'created_at' => $version->createdAt()->format(DATE_ATOM),
            'updated_at' => $version->updatedAt()->format(DATE_ATOM),
        ];
    }
}
