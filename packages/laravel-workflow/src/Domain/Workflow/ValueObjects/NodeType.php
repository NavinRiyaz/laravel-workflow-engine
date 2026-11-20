<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects;

use InvalidArgumentException;

final readonly class NodeType
{
    public const START = 'core.start';

    public const END = 'core.end';

    public function __construct(
        private string $value,
    ) {
        if (! self::isValid($value)) {
            throw new InvalidArgumentException(
                'The node type must be a valid lowercase, dot-separated identifier.'
            );
        }
    }

    public static function start(): self
    {
        return new self(self::START);
    }

    public static function end(): self
    {
        return new self(self::END);
    }

    public function isStart(): bool
    {
        return $this->value === self::START;
    }

    public function isEnd(): bool
    {
        return $this->value === self::END;
    }

    public function value(): string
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

    private static function isValid(string $value): bool
    {
        return preg_match(
            '/^[a-z][a-z0-9]*(?:[.-][a-z0-9]+)*$/D',
            $value,
        ) === 1;
    }
}
