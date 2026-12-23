<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\View\Components;

use Closure;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\View\Component;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\Clock;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowInstanceReader;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowSubject;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

/**
 * <x-workflow::instance id="…" />: one workflow with its waiting tasks,
 * their actions and its history (ADR-085). It is shown only to users the
 * workflow.inspect Gate allows.
 */
final class Instance extends Component
{
    /**
     * @param  (Closure(string, string): string)|null  $subjectLabel  How to show a record.
     * @param  (Closure(string): string)|null  $actorLabel  How to show a user ID.
     */
    public function __construct(
        private readonly WorkflowInstanceReader $instances,
        private readonly Gate $gate,
        private readonly Request $request,
        // The guard rather than the request, which may be resolved before login.
        private readonly AuthFactory $auth,
        private readonly Clock $clock,
        public string $id,
        public bool $allowCancel = false,
        public ?Closure $subjectLabel = null,
        public ?Closure $actorLabel = null,
    ) {}

    public function render(): View
    {
        try {
            $instance = $this->instances->find(PublicId::fromString($this->id));
        } catch (InvalidArgumentException) {
            $instance = null;
        }

        $allowed = $instance !== null && $this->gate->allows(
            'workflow.inspect',
            [new WorkflowSubject($instance->subjectType(), $instance->subjectId())],
        );
        $session = $this->request->hasSession() ? $this->request->session() : null;
        // Messages from the form routes belong to the instance they acted on.
        $ours = $instance !== null && $session?->get('workflow.instance') === $instance->id()->toString();

        return $this->view('workflow::components.instance', [
            'instance' => $allowed ? $instance : null,
            'problem' => $instance === null ? 'This workflow was not found.' : ($allowed ? null : 'You are not allowed to see this workflow.'),
            'history' => $allowed ? $this->instances->history($instance->id()) : [],
            'now' => $this->clock->now(),
            'me' => (string) $this->auth->guard()->user()?->getAuthIdentifier(),
            'status' => $ours ? $session->get('workflow.status') : null,
            'error' => $ours ? $session->get('workflow.error') : null,
            'subject' => $this->subjectLabel ?? fn (string $type, string $id): string => "{$type} {$id}",
            'actor' => $this->actorLabel ?? fn (string $id): string => "user {$id}",
        ]);
    }
}
