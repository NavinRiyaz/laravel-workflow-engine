<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Identifiers;

use NavinPrakash\LaravelWorkflow\Application\Contracts\IdentifierGenerator;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use Symfony\Component\Uid\Uuid;

final class SymfonyUuidV7Generator implements IdentifierGenerator
{
    public function generate(): PublicId
    {
        return PublicId::fromString(
            Uuid::v7()->toRfc4122(),
        );
    }
}
