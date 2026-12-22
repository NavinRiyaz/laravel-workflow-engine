<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Infrastructure\Identifiers\SymfonyUuidV7Generator;

it('generates a valid UUIDv7 public identifier', function (): void {
    $generator = new SymfonyUuidV7Generator;

    $id = $generator->generate();

    expect($id)
        ->toBeInstanceOf(PublicId::class)
        ->and($id->toString())
        ->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
});

it('generates unique public identifiers', function (): void {
    $generator = new SymfonyUuidV7Generator;

    $first = $generator->generate();
    $second = $generator->generate();

    expect($first->equals($second))->toBeFalse();
});
