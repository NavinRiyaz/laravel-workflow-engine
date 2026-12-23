import type { ReactNode } from 'react';

/** How a host shows a business record, e.g. a link to "Application #1001". */
export type SubjectLabel = (subjectType: string, subjectId: string) => ReactNode;

export const defaultSubjectLabel: SubjectLabel = (subjectType, subjectId) => `${subjectType} ${subjectId}`;
