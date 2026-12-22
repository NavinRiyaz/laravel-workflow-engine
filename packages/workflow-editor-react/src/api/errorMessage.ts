import { ApiError } from './client';

/** The backend's own words for an error, including field messages. */
export function errorMessage(error: unknown): string {
  if (!(error instanceof ApiError)) {
    return 'The request failed. Check your connection and try again.';
  }

  const fieldMessages = Object.values(error.problem.errors ?? {}).flat();

  return fieldMessages.length > 0 ? fieldMessages.join(' ') : error.problem.detail;
}
