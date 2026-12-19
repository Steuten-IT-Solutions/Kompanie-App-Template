/**
 * Eintritt im persönlichen Zeitstrahl (Seite einer Person, Meins, Mitgliedsdetails): als eigener Punkt zwischen den
 * Amtszeiten, nach Jahr einsortiert. Nur Logik ohne React, damit sie ohne Browser testbar ist.
 */

/**
 * Jahr eines Eintritts, wie er eingetragen ist („2005“ oder „2005-04-01“); null ohne brauchbare Angabe. Leere Texte
 * kommen bei Ehemaligen ohne Eintritt vor.
 */
export function joinYearOf(joined: string | null | undefined): number | null {
  const m = /^(\d{4})/.exec(joined ?? '');
  return m ? Number(m[1]) : null;
}

/**
 * Den Eintritt in die schon sortierte Liste setzen (laufende Amtszeiten zuerst, dann neueste oben): hinter alle laufenden
 * und alle, die im selben Jahr oder später begannen. Bei gleichem Jahr steht der Eintritt darunter, denn er kam zuerst.
 */
export function insertJoin<T extends { term: { current: boolean; start_year: number } }>(entries: T[], year: number, entry: T): T[] {
  const i = entries.findIndex((e) => !e.term.current && e.term.start_year < year);
  return i < 0 ? [...entries, entry] : [...entries.slice(0, i), entry, ...entries.slice(i)];
}
