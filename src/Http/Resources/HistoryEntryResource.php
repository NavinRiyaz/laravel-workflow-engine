<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use NavinPrakash\LaravelWorkflow\Application\DTOs\HistoryEntry;

final class HistoryEntryResource extends JsonResource
{
    public function __construct(HistoryEntry $entry)
    {
        parent::__construct($entry);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var HistoryEntry $entry */
        $entry = $this->resource;

        return [
            'id' => $entry->id()->toString(),
            'type' => $entry->type()->value,
            'node_execution_id' => $entry->nodeExecutionId()?->toString(),
            'actor' => $entry->actor(),
            'data' => (object) $entry->data(),
            'occurred_at' => $entry->occurredAt()->format(DATE_ATOM),
        ];
    }
}
