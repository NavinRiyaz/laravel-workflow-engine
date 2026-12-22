/**
 * Suggest a workflow key from its name, e.g. "Licence application" →
 * "licence_application". Only a typing aid: the backend checks the key.
 */
export function suggestKey(name: string): string {
  return name
    .toLowerCase()
    .normalize('NFKD')
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^[^a-z]+/, '')
    .replace(/_+$/, '')
    .slice(0, 100);
}
