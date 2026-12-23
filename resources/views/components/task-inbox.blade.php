<section class="wfb-inbox" aria-label="My tasks">
    @if ($tasks === [])
        <p class="wfb-hint">No tasks are waiting for you.</p>
    @else
        <table class="wfb-table">
            <thead>
                <tr>
                    <th>Task</th>
                    <th>Record</th>
                    <th>Waiting since</th>
                    <th>Due</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($tasks as $task)
                    @php($url = $linkTo($task))
                    <tr>
                        <td>
                            @if ($url !== null)
                                <a href="{{ $url }}">{{ $task->title() ?? 'Task' }}</a>
                            @else
                                {{ $task->title() ?? 'Task' }}
                            @endif
                            @if ($task->onBehalfOf() !== null)
                                <span class="wfb-meta">on behalf of {{ $actor($task->onBehalfOf()) }}</span>
                            @endif
                        </td>
                        <td>{{ $subject($task->subjectType(), $task->subjectId()) }}</td>
                        <td><time datetime="{{ $task->assignedAt()->format(DATE_ATOM) }}">{{ $task->assignedAt()->format('Y-m-d H:i') }} UTC</time></td>
                        <td><x-workflow::due-date :due-at="$task->dueAt()" :now="$now" /></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($nextPage !== null)
        <a class="wfb-more" href="{{ $nextPage }}">Next page</a>
    @endif
</section>
