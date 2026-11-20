<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects;

use InvalidArgumentException;
use JsonException;

final readonly class WorkflowConfiguration
{
    /**
     * @var array<string, mixed>
     */
    private array $values;

    /**
     * @param  array<array-key, mixed>  $values
     */
    public function __construct(array $values)
    {
        foreach ($values as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException(
                    'Workflow configuration must use string keys.'
                );
            }
        }

        $this->assertJsonCompatible($values);

        $this->values = $values;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->values;
    }

    /**
     * Return a deterministic JSON representation.
     *
     * Associative keys are sorted recursively.
     * List ordering is preserved.
     *
     * @throws InvalidArgumentException When JSON encoding fails.
     */
    public function toCanonicalJson(): string
    {
        try {
            return json_encode(
                $this->canonicalize($this->values),
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $exception) {
            throw new InvalidArgumentException(
                'Workflow configuration cannot be encoded as JSON.',
                previous: $exception,
            );
        }
    }

    private function assertJsonCompatible(mixed $value): void
    {
        if (
            $value === null
            || is_bool($value)
            || is_int($value)
        ) {
            return;
        }

        if (is_string($value)) {
            try {
                json_encode($value, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException(
                    'Workflow configuration contains an invalid string.',
                    previous: $exception,
                );
            }

            return;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new InvalidArgumentException(
                    'Workflow configuration cannot contain non-finite numbers.'
                );
            }

            return;
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException(
                'Workflow configuration can only contain JSON-compatible values.'
            );
        }

        foreach ($value as $key => $item) {

            if (! array_is_list($value) && ! is_string($key)) {
                throw new InvalidArgumentException(
                    'Workflow configuration objects must use string keys.'
                );
            }

            $this->assertJsonCompatible($item);
        }

        // Validate string encoding, including nested strings.
        try {
            json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException(
                'Workflow configuration contains invalid JSON data.',
                previous: $exception,
            );
        }
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function canonicalize(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
