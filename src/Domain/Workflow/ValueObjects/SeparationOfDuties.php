<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects;

use DomainException;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

/**
 * Who must not decide a human task (ADR-026, ADR-083): the person who
 * started the workflow, and the people who decided earlier tasks.
 */
final readonly class SeparationOfDuties
{
    /**
     * @param  list<PublicId>  $excludeDecidersOf
     */
    public function __construct(
        private bool $excludeStarter = false,
        private array $excludeDecidersOf = [],
    ) {}

    public static function none(): self
    {
        return new self;
    }

    /**
     * @throws DomainException When the rules are malformed.
     */
    public static function fromConfiguration(mixed $configuration): self
    {
        if (! is_array($configuration) || array_is_list($configuration) && $configuration !== []) {
            throw new DomainException('Human task separation of duties must be an object.');
        }

        $unknown = array_diff(array_keys($configuration), ['exclude_starter', 'exclude_deciders_of']);
        $excludeStarter = $configuration['exclude_starter'] ?? false;
        $decidersOf = $configuration['exclude_deciders_of'] ?? [];

        if ($unknown !== [] || ! is_bool($excludeStarter) || ! is_array($decidersOf) || ! array_is_list($decidersOf)) {
            throw new DomainException(
                'Human task separation of duties allows exclude_starter (true or false) and exclude_deciders_of (a list of task IDs).'
            );
        }

        $nodeIds = [];

        foreach ($decidersOf as $nodeId) {
            try {
                $nodeIds[] = PublicId::fromString(is_string($nodeId) ? $nodeId : '');
            } catch (InvalidArgumentException) {
                throw new DomainException('Human task separation of duties must name tasks by their IDs.');
            }
        }

        return new self($excludeStarter, $nodeIds);
    }

    public function excludeStarter(): bool
    {
        return $this->excludeStarter;
    }

    /**
     * @return list<PublicId>
     */
    public function excludeDecidersOf(): array
    {
        return $this->excludeDecidersOf;
    }
}
