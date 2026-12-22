<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Services;

use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\ActionHandler;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ActionHandlerNotFound;

/**
 * Maps stable action identifiers, such as "documents.generate", to handlers.
 */
final class ActionHandlerRegistry
{
    /**
     * @var array<string, ActionHandler>
     */
    private array $handlers = [];

    public function register(string $action, ActionHandler $handler): void
    {
        if (preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)*$/D', $action) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'The workflow action identifier "%s" must be lowercase and dot-separated.',
                $action,
            ));
        }

        if (isset($this->handlers[$action])) {
            throw new InvalidArgumentException(sprintf(
                'A handler is already registered for workflow action "%s".',
                $action,
            ));
        }

        $this->handlers[$action] = $handler;
    }

    public function get(string $action): ActionHandler
    {
        return $this->handlers[$action]
            ?? throw ActionHandlerNotFound::forAction($action);
    }

    public function has(string $action): bool
    {
        return isset($this->handlers[$action]);
    }
}
