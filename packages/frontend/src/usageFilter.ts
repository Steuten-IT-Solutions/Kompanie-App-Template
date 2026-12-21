// Filter der Personenliste unter Einstellungen → Nutzung: nach Kontoart (aktiv, ohne Zugang, ehemalig) und Rolle
// (Grund- oder Zusatzrolle). Reine Logik ohne Anzeige, damit sie sich ohne Browser testen lässt.

/** Was die Liste je Person braucht (Teil von ActivityOverview['members']). */
export interface UsageMember {
  role: string;
  extra_roles: string[];
  former: boolean;
  no_access: boolean;
}

export type UsageKind = 'active' | 'no_access' | 'former';
/** 'all' = alle Kontoarten */
export type UsageKindFilter = UsageKind | 'all';

export const USAGE_KINDS: UsageKind[] = ['active', 'no_access', 'former'];

/**
 * Kontoart einer Person. Ehemalige zuerst: Wer ausgeschieden ist, zählt als ehemalig, auch wenn er nie einen Zugang hatte.
 * Ältere Server schicken die Felder noch nicht: dann gilt jede Person als aktiv (wie die Liste bisher).
 */
export function usageKind(m: Partial<UsageMember>): UsageKind {
  if (m.former) return 'former';
  if (m.no_access) return 'no_access';
  return 'active';
}

/** Rollen, nach denen sich filtern lässt: alle Grund- und Zusatzrollen der Personen dieser Kontoart, ohne Doppel. */
export function usageRoles(members: Partial<UsageMember>[], kind: UsageKindFilter): string[] {
  const keys = new Set<string>();
  for (const m of members) {
    if (kind !== 'all' && usageKind(m) !== kind) continue;
    // Ehemalige haben als Grundrolle „Gast“; die sagt nichts über die Person und taugt nicht als Filter.
    if (m.role && !m.former) keys.add(m.role);
    for (const r of m.extra_roles ?? []) keys.add(r);
  }
  return [...keys];
}

/** Passt die Person zu Kontoart und Rolle? role '' = alle Rollen. */
export function matchesUsageFilter(m: Partial<UsageMember>, kind: UsageKindFilter, role: string): boolean {
  if (kind !== 'all' && usageKind(m) !== kind) return false;
  if (role === '') return true;
  return (!m.former && m.role === role) || (m.extra_roles ?? []).includes(role);
}
