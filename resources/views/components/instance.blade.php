@use('NavinPrakash\LaravelWorkflow\View\HistoryText')

@if ($instance === null)
    <p class="wfb-error" role="alert">{{ $problem }}</p>
@else
    @php($id = $instance->id()->toString())
    <section class="wfb-instance" aria-label="Workflow">
        <header class="wfb-instance-header">
            <h2>{{ $subject($instance->subjectType(), $instance->subjectId()) }}</h2>
            <span class="wfb-meta">{{ $instance->workflowKey() }} · version {{ $instance->versionNumber() }}</span>
            <span class="wfb-status wfb-status-{{ $instance->status()->value }}">{{ $instance->status()->value }}</span>
        </header>

        @if ($status !== null)
            <p class="wfb-success" role="status">{{ $status }}</p>
        @endif

        @if ($error !== null)
            <p class="wfb-error" role="alert">{{ $error }}</p>
        @endif

        @if (isset($errors) && $errors->any())
            <p class="wfb-error" role="alert">{{ $errors->first() }}</p>
        @endif

        @foreach ($instance->waitingTasks() as $task)
            <div class="wfb-task">
                <h3>{{ $task->title ?? 'Task' }}</h3>
                <x-workflow::due-date :due-at="$task->dueAt" :now="$now" />

                @if ($task->approvals !== null)
                    <p class="wfb-meta">{{ $task->approvals['received'] }} of {{ $task->approvals['required'] }} approvals</p>
                @endif

                @if (in_array($me, $task->assignees, true))
                    @isset($task->onBehalfOf[$me])
                        <p class="wfb-meta">On behalf of {{ $actor($task->onBehalfOf[$me]) }}</p>
                    @endisset

                    <form method="POST" action="{{ route('laravel-workflow-web.instances.complete', $id) }}" class="wfb-actions">
                        @csrf
                        <input type="hidden" name="node_id" value="{{ $task->nodeId->toString() }}">
                        @foreach ($task->outcomes as $outcome)
                            <button type="submit" name="outcome" value="{{ $outcome }}">{{ HistoryText::humanize($outcome) }}</button>
                        @endforeach
                    </form>

                    <details class="wfb-details">
                        <summary>Return for clarification</summary>
                        <form method="POST" action="{{ route('laravel-workflow-web.instances.return', $id) }}" class="wfb-reason">
                            @csrf
                            <input type="hidden" name="node_id" value="{{ $task->nodeId->toString() }}">
                            <label>
                                Why is it returned?
                                <textarea name="reason" maxlength="1000" required></textarea>
                            </label>
                            <button type="submit">Return</button>
                        </form>
                    </details>
                @else
                    <p class="wfb-hint">This task is waiting for someone else.</p>
                @endif
            </div>
        @endforeach

        @if ($instance->status()->value === 'returned')
            <div class="wfb-task">
                <h3>Returned for clarification</h3>
                <form method="POST" action="{{ route('laravel-workflow-web.instances.resubmit', $id) }}" class="wfb-actions">
                    @csrf
                    <button type="submit">Resubmit</button>
                </form>
            </div>
        @endif

        @if ($allowCancel && ! in_array($instance->status()->value, ['completed', 'failed', 'cancelled'], true))
            <details class="wfb-details">
                <summary>Cancel workflow</summary>
                <form method="POST" action="{{ route('laravel-workflow-web.instances.cancel', $id) }}" class="wfb-reason">
                    @csrf
                    <label>
                        Why is it cancelled?
                        <textarea name="reason" maxlength="1000" required></textarea>
                    </label>
                    <button type="submit" class="wfb-danger">Cancel workflow</button>
                </form>
            </details>
        @endif

        <h3>History</h3>
        <ol class="wfb-history">
            @foreach ($history as $entry)
                @php($text = HistoryText::describe($entry))
                @if ($text !== null)
                    <li>
                        <span>{{ $text }}{{ HistoryText::people($entry, $actor) }}</span>
                        <time datetime="{{ $entry->occurredAt()->format(DATE_ATOM) }}">{{ $entry->occurredAt()->format('Y-m-d H:i') }} UTC</time>
                        @if (is_string($entry->data()['reason'] ?? null))
                            <q>{{ $entry->data()['reason'] }}</q>
                        @endif
                    </li>
                @endif
            @endforeach
        </ol>
    </section>
@endif
