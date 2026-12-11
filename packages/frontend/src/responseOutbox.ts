/**
 * Offline vorgemerkte Zu- und Absagen bei Terminen (Warteschlange auf dem Gerät, allgemeiner Teil: offlineQueue.ts).
 *
 * Ohne Verbindung scheitert „Zusagen“/„Absagen“ (und das Zurücknehmen oder der Hinweis dazu). Die App merkt sich dann je
 * Termin die gewünschte Antwort, zeigt sie gleich an und sendet sie, sobald wieder Netz da ist (responseSync.ts). Jede
 * Antwort setzt den Stand (kein Hinzufügen): Zweimal gesendet ist sie dieselbe; je Termin zählt nur die letzte.
 *
 * Reine Logik ohne API, damit sie sich ohne Browser testen lässt.
 */
import type { EventResponses, ResponseStatus } from './api';

/** Bereich in der allgemeinen Warteschlange (Speicher `kompanie-offline/zusagen`) */
export const RESPONSES_AREA = 'zusagen';
/** Ereignis nach jeder Änderung der Warteschlange: Ansichten zeigen den neuen Stand. */
export const RESPONSES_CHANGED = 'kompanie-zusagen-offline-changed';

export interface PendingResponse {
  /** Gewünschte Antwort; null: zurücknehmen */
  status: ResponseStatus | null;
  /** Hinweis zur Antwort */
  note: string;
  /** Titel des Termins, für Meldungen */
  label: string;
  /** Zuletzt geändert (ms) */
  at: number;
}

/**
 * Stabile Kennung eines Termins für Zu- und Absagen (`responses.key` vom Server): Bei iCal hängt die id am Beginn und
 * ändert sich beim Verschieben, die Kennung nicht. Ältere Server liefern sie nicht, dann die id.
 */
export function responseKey(ev: { id: string; responses?: { key?: string } }): string {
  return ev.responses?.key || ev.id;
}

export function validResponse(raw: unknown): PendingResponse | null {
  if (!raw || typeof raw !== 'object') return null;
  const p = raw as Record<string, unknown>;
  if (p.status !== null && p.status !== 'yes' && p.status !== 'no') return null;
  if (typeof p.note !== 'string' || typeof p.label !== 'string' || typeof p.at !== 'number') return null;
  return { status: p.status, note: p.note, label: p.label, at: p.at };
}

/** Stand vom Server mit der vorgemerkten Antwort: eigene Antwort, Hinweis und Zähler wie nach dem Senden. */
export function applyPendingResponse(r: EventResponses, p: PendingResponse | null): EventResponses {
  if (!p) return r;
  // Wer auf der Warteliste steht (wait), zählt nicht als Zusage; eine vorgemerkte Zusage zeigt die App als Zusage, der
  // Server entscheidet beim Senden, ob ein Platz frei ist.
  if (p.status === 'yes' && r.mine === 'wait') return { ...r, note: p.note };
  const next = { ...r, mine: p.status, note: p.status === null ? '' : p.note };
  if (r.mine === 'yes') next.yes = Math.max(0, next.yes - 1);
  if (r.mine === 'no') next.no = Math.max(0, next.no - 1);
  if (p.status === 'yes') next.yes++;
  if (p.status === 'no') next.no++;
  return next;
}

/**
 * Was vormerken, wenn eine Antwort ohne Verbindung scheitert: null, wenn sie dem Stand auf dem Server entspricht (dann
 * gibt es nichts zu senden, z. B. offline zugesagt und wieder zurückgenommen).
 */
export function pendingFor(
  server: EventResponses,
  status: ResponseStatus | null,
  note: string,
  label: string,
  now: number,
): PendingResponse | null {
  // Auf der Warteliste gilt eine Zusage als derselbe Stand
  const mine = server.mine === 'wait' ? 'yes' : server.mine;
  const same = mine === status && (status === null || server.note === note);
  return same ? null : { status, note: status === null ? '' : note, label, at: now };
}
