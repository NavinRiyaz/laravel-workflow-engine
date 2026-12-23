/**
 * JSON shapes returned by the package REST API (see the PHP API Resources).
 * The backend decides all workflow behavior; these types only describe data.
 */

export type NodeType = 'core.start' | 'core.human_task' | 'core.action' | 'core.end' | 'core.parallel' | 'core.join' | 'core.decision';

export type TransitionType = 'exclusive' | 'inclusive' | 'parallel' | 'default';

export type VersionStatus = 'draft' | 'published' | 'retired';

export type Configuration = Record<string, unknown>;

export interface WorkflowNode {
  id: string;
  type: NodeType;
  configuration: Configuration;
}

export interface WorkflowTransition {
  id: string;
  source: string;
  target: string;
  type: TransitionType;
  configuration: Configuration;
}

export interface WorkflowSummary {
  id: string;
  key: string;
  name: string;
  status: 'active' | 'retired';
}

export interface VersionSummary {
  id: string;
  number: number;
  status: VersionStatus;
  revision: number;
  created_at: string;
  updated_at: string;
}

/** One page of a cursor-paged list. */
export interface Page<T> {
  items: T[];
  nextCursor: string | null;
}

export interface WorkflowVersion {
  id: string;
  workflow_id: string;
  number: number;
  status: VersionStatus;
  revision: number;
  nodes: WorkflowNode[];
  transitions: WorkflowTransition[];
}

export interface Position {
  x: number;
  y: number;
}

export interface Viewport extends Position {
  zoom: number;
}

export interface WorkflowLayout {
  nodes: Record<string, Position>;
  viewport: Viewport;
}

/** An RFC 9457 Problem Details error body. */
export interface Problem {
  title: string;
  status: number;
  detail: string;
  code: string;
  correlation_id?: string;
  errors?: Record<string, string[]>;
}

/** A role from the host's roles table, offered as an assignee (ADR-088). */
export interface RoleOption {
  id: string;
  label: string;
}
