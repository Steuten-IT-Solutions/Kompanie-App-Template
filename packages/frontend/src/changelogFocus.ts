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

/** Eine Version in der Liste; bei einer noch nicht installierten Vorabversion mit voller Nummer (1.4.0.28), sonst Kern-Version. */
export interface ChangelogVersion {
  version: string;
  /** JJJJ-MM-TT, bei einer Vorabversion leer */
  datum: string;
  abschnitte: ChangelogSection[];
  vorab?: boolean;
}

/** Antwort von GET /admin/update/changelog: Änderungen, die noch nicht installiert sind. */
export interface NewerChanges {
  versionen: ChangelogVersion[];
  vorab: { version: string; abschnitte: ChangelogSection[] } | null;
}

/**
 * Noch nicht installierte Versionen für die Liste, neueste zuerst. Weg fällt, was schon in der installierten App steckt:
 * ihre Versionen und einzelne Einträge (eine Vorabversion hat oft schon einen Teil der nächsten). Verweise in die App
 * werden Text, denn die Seite gibt es hier vielleicht noch nicht.
 */
export function notInstalled(newer: NewerChanges, versionen: ChangelogVersion[], vorab: ChangelogSection[] | null): ChangelogVersion[] {
  const known = new Set(versionen.map((v) => v.version));
  const ids = new Set([...(vorab ?? []), ...versionen.flatMap((v) => v.abschnitte)].flatMap((a) => a.eintraege.map((e) => e.id)));
  const plain = (html: string) => html.replace(/<a href="#\/[^"]*">(.*?)<\/a>/g, '$1');
  const list: ChangelogVersion[] = [
    ...(newer.vorab ? [{ ...newer.vorab, datum: '', vorab: true }] : []),
    ...newer.versionen.filter((v) => !known.has(v.version)),
  ];
  return list
    .map((v) => ({
      ...v,
      abschnitte: v.abschnitte
        .map((a) => ({
          ...a,
          eintraege: a.eintraege
            .filter((e) => !ids.has(e.id))
            .map((e) => ({ ...e, titel: e.titel === null ? null : plain(e.titel), html: plain(e.html) })),
        }))
        .filter((a) => a.eintraege.length > 0),
    }))
    .filter((v) => v.abschnitte.length > 0);
}
