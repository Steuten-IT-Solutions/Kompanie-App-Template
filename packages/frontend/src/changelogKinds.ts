/**
 * Arten der Änderungen in „Was ist neu“ (die Unterabschnitte ### Neu, ### Behoben … im CHANGELOG.md). Die App hebt sie
 * farbig ab und zählt sie je Version, damit Neues und Fehlerbehebungen auf einen Blick getrennt sind. Ohne Abhängigkeit
 * von api.ts, damit die Tests es ohne Browser laden.
 */
import type { ChangelogSection } from './changelogFocus';

/** Die Arten in der festen Reihenfolge (wie KINDS in scripts/changelog.php); der Schlüssel bestimmt Farbe und Text. */
export const CHANGELOG_KINDS = [
  { art: 'Neu', key: 'neu' },
  { art: 'Geändert', key: 'geaendert' },
  { art: 'Behoben', key: 'behoben' },
  { art: 'Entfernt', key: 'entfernt' },
  { art: 'Sicherheit', key: 'sicherheit' },
] as const;

export type ChangelogKind = (typeof CHANGELOG_KINDS)[number]['key'];

/** Schlüssel einer Art; eine unbekannte (scripts/changelog.php lässt sie nicht zu) bekommt null und keine Farbe. */
export function kindKey(art: string): ChangelogKind | null {
  return CHANGELOG_KINDS.find((k) => k.art === art)?.key ?? null;
}

/**
 * Die Unterabschnitte in der festen Reihenfolge Neu, Geändert, Behoben, Entfernt, Sicherheit, egal in welcher
 * Reihenfolge sie im Changelog stehen; unbekannte Arten ans Ende. Leere Unterabschnitte fallen weg.
 */
export function sortSections(abschnitte: ChangelogSection[]): ChangelogSection[] {
  const rank = (art: string) => {
    const i = CHANGELOG_KINDS.findIndex((k) => k.art === art);
    return i < 0 ? CHANGELOG_KINDS.length : i;
  };
  return abschnitte.filter((a) => a.eintraege.length > 0).sort((a, b) => rank(a.art) - rank(b.art));
}

/** Anzahl der Einträge je bekannter Art, in der festen Reihenfolge, nur Arten mit Einträgen (für die Zeile unter der Version). */
export function kindCounts(abschnitte: ChangelogSection[]): { key: ChangelogKind; count: number }[] {
  const counts = new Map<ChangelogKind, number>();
  for (const a of abschnitte) {
    const key = kindKey(a.art);
    if (key) counts.set(key, (counts.get(key) ?? 0) + a.eintraege.length);
  }
  return CHANGELOG_KINDS.flatMap(({ key }) => (counts.get(key) ? [{ key, count: counts.get(key) as number }] : []));
}
