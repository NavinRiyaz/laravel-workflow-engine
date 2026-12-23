import { describe as group, expect, it } from 'vitest';
import { describe, humanize } from './history';
import type { HistoryEntry } from './types';

const entry = (type: string, data: Record<string, unknown> = {}): HistoryEntry => ({
  id: 'h1',
  type,
  node_execution_id: null,
  actor: null,
  data,
  occurred_at: '2026-12-22T10:00:00+00:00',
});

group('history wording', () => {
  it('turns outcome identifiers into readable words', () => {
    expect(humanize('approved')).toBe('Approved');
    expect(humanize('send_back')).toBe('Send back');
  });

  it('describes the entries people care about', () => {
    expect(describe(entry('workflow.started'))).toBe('Workflow started');
    expect(describe(entry('human_task.completed', { outcome: 'send_back' }))).toBe('Send back');
    expect(describe(entry('human_task.returned', { reason: 'x' }))).toBe('Returned for clarification');
    expect(describe(entry('workflow.cancelled'))).toBe('Workflow cancelled');
    expect(describe(entry('human_task.voted', { outcome: 'approved' }))).toBe('Voted Approved');
    expect(describe(entry('human_task.approval_unreachable'))).toBe('Not enough assignees to reach the required approvals');
    expect(describe(entry('human_task.delegation_revoked'))).toBe('Delegation taken back');
    expect(describe(entry('human_task.assignee_added'))).toBe('Assignee added:');
    expect(describe(entry('human_task.assignee_excluded', { rule: 'exclude_starter' }))).toBe('Left out because they started the workflow:');
    expect(describe(entry('human_task.assignee_excluded', { rule: 'exclude_deciders_of' }))).toBe('Left out because they decided an earlier task:');
  });

  it('leaves out technical entries', () => {
    expect(describe(entry('transition.followed'))).toBeNull();
    expect(describe(entry('human_task.waiting'))).toBeNull();
  });
});
