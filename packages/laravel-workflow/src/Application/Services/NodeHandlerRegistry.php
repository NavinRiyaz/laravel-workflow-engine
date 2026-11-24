<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Services;

use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\NodeHandler;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\NodeHandlerNotFound;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;

final class NodeHandlerRegistry
{
    /**
     * @var array<string, NodeHandler>
     */
    private array $handlers = [];

    public function register(NodeType $type, NodeHandler $handler): void
    {
        $key = $type->value();

        if (isset($this->handlers[$key])) {
            throw new InvalidArgumentException(sprintf(
                'A handler is already registered for workflow node type "%s".',
                $key,
            ));
        }

        $this->handlers[$key] = $handler;
    }

    public function get(NodeType $type): NodeHandler
    {
        return $this->handlers[$type->value()]
            ?? throw NodeHandlerNotFound::forType($type->value());
    }

    public function has(NodeType $type): bool
    {
        return isset($this->handlers[$type->value()]);
    }
}
