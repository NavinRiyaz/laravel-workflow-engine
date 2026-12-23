<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects;

use InvalidArgumentException;

/**
 * The core workflow node types (ADR-061).
 *
 * New node types require a separate design decision, so any other value is rejected.
 */
final readonly class NodeType
{
    public const START = 'core.start';

    public const HUMAN_TASK = 'core.human_task';

    public const ACTION = 'core.action';

    public const END = 'core.end';

    /** Starts every outgoing branch at once (ADR-084). */
    public const PARALLEL = 'core.parallel';

    /** Waits for the branches of its parallel split (ADR-084). */
    public const JOIN = 'core.join';

    /** Does no work: follows the outgoing transition whose condition matches (ADR-089). */
    public const DECISION = 'core.decision';

    private const SUPPORTED = [
        self::START,
        self::HUMAN_TASK,
        self::ACTION,
        self::END,
        self::PARALLEL,
        self::JOIN,
        self::DECISION,
    ];

    public function __construct(
        private string $value,
    ) {
        if (! in_array($value, self::SUPPORTED, true)) {
            throw new InvalidArgumentException(sprintf(
                'The workflow node type "%s" is not supported.',
                $value,
            ));
        }
    }

    public static function start(): self
    {
        return new self(self::START);
    }

    public static function humanTask(): self
    {
        return new self(self::HUMAN_TASK);
    }

    public static function action(): self
    {
        return new self(self::ACTION);
    }

    public static function end(): self
    {
        return new self(self::END);
    }

    public static function parallel(): self
    {
        return new self(self::PARALLEL);
    }

    public static function join(): self
    {
        return new self(self::JOIN);
    }

    public static function decision(): self
    {
        return new self(self::DECISION);
    }

    public function isDecision(): bool
    {
        return $this->value === self::DECISION;
    }

    public function isParallel(): bool
    {
        return $this->value === self::PARALLEL;
    }

    public function isJoin(): bool
    {
        return $this->value === self::JOIN;
    }

    public function isStart(): bool
    {
        return $this->value === self::START;
    }

    public function isHumanTask(): bool
    {
        return $this->value === self::HUMAN_TASK;
    }

    public function isAction(): bool
    {
        return $this->value === self::ACTION;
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
}
