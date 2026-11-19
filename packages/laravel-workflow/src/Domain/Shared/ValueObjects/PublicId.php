<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects;

use InvalidArgumentException;

final readonly class PublicId
{
    private string $value;

    public function __construct(string $value)
    {
        if (! self::isValidUuidV7($value)) {
            throw new InvalidArgumentException(
                'The public identifier must be a valid UUIDv7.'
            );
        }

        $this->value = strtolower($value);
    }

    public static function fromString(string $value): self
    {
        return new self($value);
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    private static function isValidUuidV7(string $value): bool
    {
        return preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD',
            $value,
        ) === 1;
    }
}
