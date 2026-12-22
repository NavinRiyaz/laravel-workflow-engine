<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects;

use DomainException;

/**
 * Who a human task is assigned to, before the host resolves it to actors (ADR-074).
 */
final readonly class AssignmentTarget
{
    public function __construct(
        private string $type,
        private string $id,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]*$/D', $type) !== 1) {
            throw new DomainException(
                'An assignment target type must be a lowercase identifier.'
            );
        }

        if (trim($id) === '') {
            throw new DomainException(
                'An assignment target requires an identifier.'
            );
        }
    }

    /**
     * Read a target from node configuration such as {"type": "role", "id": "clerk"}.
     */
    public static function fromConfiguration(mixed $value): self
    {
        if (
            ! is_array($value)
            || ! is_string($value['type'] ?? null)
            || ! is_string($value['id'] ?? null)
        ) {
            throw new DomainException(
                'An assignment target must contain a type and an id.'
            );
        }

        return new self($value['type'], $value['id']);
    }

    public function type(): string
    {
        return $this->type;
    }

    public function id(): string
    {
        return $this->id;
    }
}
