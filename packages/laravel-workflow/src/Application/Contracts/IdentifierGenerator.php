<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Contracts;

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

interface IdentifierGenerator
{
    public function generate(): PublicId;
}
