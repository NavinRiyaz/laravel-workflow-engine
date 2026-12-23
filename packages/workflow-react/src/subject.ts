import type { ReactNode } from 'react';

/** How a host shows a business record, e.g. a link to "Application #1001". */
export type SubjectLabel = (subjectType: string, subjectId: string) => ReactNode;

/** How a host shows an actor ID from the history, e.g. a user's name. */
export type ActorLabel = (actor: string) => ReactNode;

export const defaultActorLabel: ActorLabel = (actor) => `user ${actor}`;

export const defaultSubjectLabel: SubjectLabel = (subjectType, subjectId) => `${subjectType} ${subjectId}`;
