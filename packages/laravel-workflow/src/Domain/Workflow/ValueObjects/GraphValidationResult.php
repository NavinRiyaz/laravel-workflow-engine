<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects;

use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

/**
 * Represents validation evidence for a specific workflow version
 * and graph fingerprint.
 *
 * This value object provides graph identity and freshness matching.
 * It is not a security boundary or cryptographic proof that
 * GraphValidator was executed.
 */
final readonly class GraphValidationResult
{
    public function __construct(
        private PublicId $workflowVersionId,
        private string $graphFingerprint,
    ) {
        if (
            preg_match('/^[a-f0-9]{64}$/D', $graphFingerprint) !== 1
        ) {
            throw new InvalidArgumentException(
                'A graph fingerprint must be a valid SHA-256 hexadecimal digest.'
            );
        }
    }

    public function workflowVersionId(): PublicId
    {
        return $this->workflowVersionId;
    }

    public function graphFingerprint(): string
    {
        return $this->graphFingerprint;
    }

    public function matches(
        PublicId $workflowVersionId,
        string $graphFingerprint,
    ): bool {
        return $this->workflowVersionId->equals($workflowVersionId)
            && hash_equals($this->graphFingerprint, $graphFingerprint);
    }
}
