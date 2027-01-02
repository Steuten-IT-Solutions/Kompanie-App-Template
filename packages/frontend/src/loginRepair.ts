/**
 * Anmeldung, die auf dem Gerät nicht ankommt (z. B. nach dem Umzug auf ein neues Handy mit allen Daten samt
 * installierter App): Die Anmeldeseite meldet Erfolg, die App startet trotzdem ohne Anmeldung.
 *
 * Die App selbst speichert keine Anmeldung; die steckt nur im Cookie der Sitzung. Was stören kann, sind mitkopierte
 * Cookies, Speicher und Service Worker, die nicht zusammenpassen. Deshalb:
 *
 * 1. Nach einer erfolgreichen Anmeldung kommt die App mit `?anmeldung=1` zurück (WordPress: Ziel von wp-login.php, das
 *    nur nach Erfolg dorthin leitet; eigenständig: Anmelden.tsx). Ist die Person dann nicht angemeldet, fragt die App den
 *    Server direkt (Adresse für ein neues CSRF-Token, gilt nur mit gültigem Cookie):
 *    - Server kennt die Anmeldung: Nur die Seite war veraltet → neu laden.
 *    - Server kennt sie nicht: Das Cookie kam nicht an → Daten der App auf dem Gerät zurücksetzen (Service Worker,
 *      Zwischenspeicher, Cookies über `resetUrl` mit dem Header Clear-Site-Data, siehe core Http/DeviceReset.php).
 *      Gespeicherte Einstellungen und noch nicht gesendete Änderungen (localStorage) bleiben erhalten.
 * 2. Danach startet die App mit `?anmeldung=zurueckgesetzt` und bittet, sich noch einmal anzumelden.
 * 3. Klappt es auch dann nicht (innerhalb von RETRY_MS), liegt es nicht an den Daten der App, sondern z. B. an einer
 *    falschen Uhrzeit am Gerät oder gesperrten Cookies: Dann nur ein Hinweis, kein zweites Zurücksetzen (keine Schleife).
 */

export const LOGIN_PARAM = 'anmeldung';
/** Wert nach einer erfolgreichen Anmeldung */
export const AFTER_LOGIN = '1';
/** Wert nach dem Zurücksetzen der Daten */
export const AFTER_RESET = 'zurueckgesetzt';
/** Wert, wenn die App die Anmeldung der verbundenen Webseite nicht annehmen konnte (eigenständig: WordPressLogin.php) */
export const AFTER_FAILURE = 'fehlgeschlagen';
/** Zeitpunkt des letzten Zurücksetzens (localStorage) */
export const RESET_KEY = 'kompanie-geraet-zurueckgesetzt';
/** So lange nach einem Zurücksetzen gilt ein erneuter Fehlschlag als „liegt am Gerät“. */
export const RETRY_MS = 24 * 60 * 60 * 1000;

/** Adresse mit `?anmeldung=<value>` (Raute bleibt hinten). */
export function withLoginParam(href: string, value: string, base = 'http://localhost/'): string {
  const relative = !/^[a-z][a-z0-9+.-]*:/i.test(href);
  const u = new URL(href, base);
  u.searchParams.set(LOGIN_PARAM, value);
  return relative ? u.pathname + u.search + u.hash : u.toString();
}

/** Wert von `?anmeldung=` und die Adresse ohne ihn (für history.replaceState). */
export function takeLoginParam(href: string): { value: string | null; rest: string } {
  const u = new URL(href);
  const value = u.searchParams.get(LOGIN_PARAM);
  if (value === null) return { value: null, rest: href };
  u.searchParams.delete(LOGIN_PARAM);
  return { value, rest: u.toString() };
}

/** Was nach dem Start mit `?anmeldung=…` zu tun ist. */
export function afterStart(value: string | null, loggedIn: boolean, preview: boolean): 'none' | 'check' | 'ask-login' | 'failed' {
  if (preview) return 'none';
  if (value === AFTER_RESET) return loggedIn ? 'none' : 'ask-login';
  if (value === AFTER_FAILURE) return loggedIn ? 'none' : 'failed';
  if (value === AFTER_LOGIN && !loggedIn) return 'check';
  return 'none';
}

/**
 * Antwort des Servers auf die Frage „angemeldet?“ (Status der Adresse für ein neues CSRF-Token; null: keine Verbindung)
 * → was tun. Nur 401 und 403 heißen „nicht angemeldet“; andere Fehler (Wartung, Störung) ändern nichts.
 */
export function afterCheck(status: number | null, resetAt: number | null, now: number): 'none' | 'reload' | 'reset' | 'hint' {
  if (status === null) return 'none';
  if (status >= 200 && status < 300) return 'reload';
  if (status !== 401 && status !== 403) return 'none';
  return resetAt !== null && now - resetAt >= 0 && now - resetAt < RETRY_MS ? 'hint' : 'reset';
}

/** Gespeicherter Zeitpunkt des letzten Zurücksetzens oder null. */
export function readResetAt(storage: Pick<Storage, 'getItem'> | null | undefined): number | null {
  try {
    const v = Number(storage?.getItem(RESET_KEY) ?? '');
    return Number.isFinite(v) && v > 0 ? v : null;
  } catch {
    return null;
  }
}

/** Inhalt von localStorage festhalten (Einstellungen, noch nicht gesendete Änderungen), um ihn danach zurückzuschreiben. */
export function snapshot(storage: Pick<Storage, 'key' | 'length' | 'getItem'> | null | undefined): Record<string, string> {
  const out: Record<string, string> = {};
  try {
    if (!storage) return out;
    for (let i = 0; i < storage.length; i++) {
      const k = storage.key(i);
      const v = k === null ? null : storage.getItem(k);
      if (k !== null && v !== null) out[k] = v;
    }
  } catch {
    // nichts zu retten
  }
  return out;
}

/** Festgehaltenen Inhalt zurückschreiben (fehlende Einträge; was inzwischen da ist, bleibt). */
export function restore(storage: Pick<Storage, 'getItem' | 'setItem'> | null | undefined, saved: Record<string, string>): void {
  for (const [k, v] of Object.entries(saved)) {
    try {
      if (storage && storage.getItem(k) === null) storage.setItem(k, v);
    } catch {
      // Speicher voll oder gesperrt: weiter mit dem nächsten
    }
  }
}
