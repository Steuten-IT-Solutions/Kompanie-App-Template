/**
 * Links auf „Was ist neu“ (#/einstellungen/neuerungen/<Ziel>): auf einen einzelnen Eintrag oder eine Version.
 * Ohne Abhängigkeit von api.ts, damit die Tests es ohne Browser laden.
 */

/** Ein Unterabschnitt (Neu, Behoben …) einer Version, wie scripts/changelog.php ihn für die App ausgibt. */
export interface ChangelogSection {
  art: string;
  /**
   * id: Kennung aus dem Text des Eintrags (e + 8 Zeichen, bei gleichem Text -2, -3 …); titel: der fette Titel vom
   * Anfang des Eintrags (eingeklappt steht nur er da), null bei einem Eintrag ohne Titel; titel und html beim Bauen maskiert
   */
  eintraege: { id: string; titel: string | null; html: string }[];
}

export interface ChangelogFocus {
  /** Version, die aufgeklappt sein soll; null = die Vorabversion (steht immer offen); undefined = wie ohne Link */
  version?: string | null;
  /** Der Eintrag aus dem Link wurde gefunden (hinscrollen, hervorheben). */
  entry?: boolean;
  /** Der Link zeigt auf einen Eintrag, den es (so) nicht mehr gibt. */
  missing?: boolean;
}

const ENTRY = /^e[0-9a-f]{8}(-\d+)?$/;
const VERSION = /^\d+\.\d+\.\d+$/;

/** Adresse eines Eintrags in der App, zum Teilen. */
export function changelogUrl(appUrl: string, id: string): string {
  return appUrl.split('#')[0] + '#/einstellungen/neuerungen/' + id;
}

/** Was der Teil der Adresse nach „neuerungen/“ öffnet; ein unbekanntes Ziel ändert nichts. */
export function changelogFocus(
  segment: string | undefined,
  versionen: { version: string; abschnitte: ChangelogSection[] }[],
  vorab: ChangelogSection[] | null,
): ChangelogFocus {
  if (!segment) return {};
  const has = (abschnitte: ChangelogSection[]) => abschnitte.some((a) => a.eintraege.some((e) => e.id === segment));
  if (ENTRY.test(segment)) {
    if (vorab && has(vorab)) return { version: null, entry: true };
    const v = versionen.find((x) => has(x.abschnitte));
    return v ? { version: v.version, entry: true } : { missing: true };
  }
  if (VERSION.test(segment) && versionen.some((v) => v.version === segment)) return { version: segment };
  return {};
}
