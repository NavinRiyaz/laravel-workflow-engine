@props(['dueAt', 'now'])

@if ($dueAt !== null)
    <span class="{{ $dueAt <= $now ? 'wfb-overdue' : 'wfb-meta' }}">
        {{ $dueAt <= $now ? 'Overdue since' : 'Due' }}
        <time datetime="{{ $dueAt->format(DATE_ATOM) }}">{{ $dueAt->format('Y-m-d H:i') }} UTC</time>
    </span>
@endif
