<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects;

use DateInterval;
use DateTimeImmutable;
use DomainException;
use Throwable;

/**
 * When a human task is due, and optionally when to remind, counted in
 * calendar time from when the task becomes active (ADR-086).
 */
final readonly class TaskDeadline
{
    private function __construct(
        private string $due,
        private ?string $remind,
    ) {}

    /**
     * @param  array<string, mixed>  $configuration  The human task's configuration.
     *
     * @throws DomainException When the deadline is malformed.
     */
    public static function fromConfiguration(array $configuration): ?self
    {
        if (! array_key_exists('deadline', $configuration)) {
            return null;
        }

        $deadline = $configuration['deadline'];

        if (! is_array($deadline) || array_diff(array_keys($deadline), ['due', 'remind']) !== [] || ! array_key_exists('due', $deadline)) {
            throw new DomainException('A human task deadline needs "due" and may have "remind".');
        }

        $due = self::duration($deadline['due']);
        $remind = array_key_exists('remind', $deadline) ? self::duration($deadline['remind']) : null;

        $from = new DateTimeImmutable('2000-01-01T00:00:00+00:00');

        if ($remind !== null && $from->add(new DateInterval($remind)) >= $from->add(new DateInterval($due))) {
            throw new DomainException('A human task reminder must come before the task is due.');
        }

        return new self($due, $remind);
    }

    public function dueAt(DateTimeImmutable $activeSince): DateTimeImmutable
    {
        return $activeSince->add(new DateInterval($this->due));
    }

    public function remindAt(DateTimeImmutable $activeSince): ?DateTimeImmutable
    {
        return $this->remind === null ? null : $activeSince->add(new DateInterval($this->remind));
    }

    /**
     * A positive ISO 8601 duration such as PT4H or P3D.
     */
    private static function duration(mixed $value): string
    {
        try {
            $interval = is_string($value) && str_starts_with($value, 'P') ? new DateInterval($value) : null;
        } catch (Throwable) {
            $interval = null;
        }

        $from = new DateTimeImmutable('2000-01-01T00:00:00+00:00');

        if ($interval === null || $from->add($interval) <= $from) {
            throw new DomainException('A human task deadline uses ISO 8601 durations such as PT4H or P3D.');
        }

        return (string) $value;
    }
}
