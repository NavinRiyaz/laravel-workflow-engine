/** "Due …", or "Overdue since …" once the time has passed (ADR-086). */
export function DueDate({ dueAt }: { dueAt: string | null }) {
  if (dueAt === null) {
    return null;
  }

  const overdue = new Date(dueAt).getTime() <= Date.now();

  return (
    <span className={overdue ? 'wfr-overdue' : 'wfr-meta'}>
      {overdue ? 'Overdue since ' : 'Due '}
      <time dateTime={dueAt}>{new Date(dueAt).toLocaleString()}</time>
    </span>
  );
}
