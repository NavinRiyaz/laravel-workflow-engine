<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\View\Components;

use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\View\Component;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\Clock;
use NavinPrakash\LaravelWorkflow\Application\Contracts\TaskInbox as Inbox;
use NavinPrakash\LaravelWorkflow\Application\DTOs\OpenTask;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

/**
 * <x-workflow::task-inbox />: the logged-in user's waiting tasks (ADR-085).
 */
final class TaskInbox extends Component
{
    /** The query parameter that holds the cursor of the next page. */
    public const CURSOR = 'workflow_after';

    /**
     * @param  (Closure(OpenTask): string)|null  $link  The URL of a task's screen.
     * @param  (Closure(string, string): string)|null  $subjectLabel  How to show a record.
     * @param  (Closure(string): string)|null  $actorLabel  How to show a user ID.
     */
    public function __construct(
        private readonly Inbox $inbox,
        private readonly Request $request,
        // The guard rather than the request, which may be resolved before login.
        private readonly AuthFactory $auth,
        private readonly Clock $clock,
        public ?Closure $link = null,
        public ?Closure $subjectLabel = null,
        public ?Closure $actorLabel = null,
        public int $limit = 20,
    ) {}

    public function render(): View
    {
        $user = $this->auth->guard()->user();
        $tasks = [];
        $nextPage = null;

        if ($user !== null) {
            $tasks = $this->inbox->openTasksFor((string) $user->getAuthIdentifier(), $this->limit, $this->cursor());
            $last = end($tasks);

            if ($last !== false && count($tasks) === $this->limit) {
                $nextPage = $this->request->fullUrlWithQuery([self::CURSOR => $last->assignmentId()->toString()]);
            }
        }

        return $this->view('workflow::components.task-inbox', [
            'tasks' => $tasks,
            'now' => $this->clock->now(),
            'nextPage' => $nextPage,
            'linkTo' => $this->link ?? fn (OpenTask $task): ?string => null,
            'subject' => $this->subjectLabel ?? fn (string $type, string $id): string => "{$type} {$id}",
            'actor' => $this->actorLabel ?? fn (string $id): string => "user {$id}",
        ]);
    }

    private function cursor(): ?PublicId
    {
        $after = $this->request->query(self::CURSOR);

        try {
            return is_string($after) ? PublicId::fromString($after) : null;
        } catch (InvalidArgumentException) {
            // An unknown cursor starts again from the first page.
            return null;
        }
    }
}
