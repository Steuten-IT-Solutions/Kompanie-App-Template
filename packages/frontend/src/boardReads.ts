// Lesebestätigung am Schwarzen Brett (Issue #576).
//
// Gelesen ist eine Nachricht, sobald sie auf der Seite des Bretts ganz zu sehen war (oben und unten, bei langen
// Nachrichten nacheinander beim Scrollen). Über das Banner geöffnet heißt: Die App springt zur Nachricht auf der
// Seite des Bretts, dort zählt dieselbe Regel. Die App merkt sich gelesene Nachrichten auf dem Gerät und meldet sie dem
// Server; ohne Netz bleiben sie vorgemerkt und gehen mit, sobald wieder Verbindung besteht.

import { useEffect, type RefObject } from 'react';
import { api, ApiError, config } from './api';
import { previewRole } from './preview';

const KEY = 'kompanie-board-read';
/** So viele IDs nimmt der Server je Anfrage an. */
const BATCH = 200;

interface Pending {
  user: number;
  ids: number[];
}

/** Ersatz, wenn das Gerät nichts speichern darf (privater Modus o. ä.) */
let memory: Pending | null = null;
let sending: Promise<void> | null = null;
/** In dieser Sitzung schon gemeldet */
const done = new Set<number>();

function readPending(): Pending | null {
  try {
    const raw = JSON.parse(localStorage.getItem(KEY) ?? 'null');
    if (raw && typeof raw.user === 'number' && Array.isArray(raw.ids)) {
      return { user: raw.user, ids: raw.ids.filter((id: unknown): id is number => typeof id === 'number') };
    }
    return null;
  } catch {
    return memory;
  }
}

function writePending(pending: Pending | null): void {
  memory = pending;
  try {
    if (pending === null || pending.ids.length === 0) localStorage.removeItem(KEY);
    else localStorage.setItem(KEY, JSON.stringify(pending));
  } catch {
    // nur im Speicher
  }
}

/** Angemeldetes Konto, das gerade nicht die Vorschau „als Person ansehen“ nutzt (dort wird nichts gemeldet). */
function currentUser(): number | null {
  const id = config?.user?.id;
  return id && id > 0 && !previewRole() ? id : null;
}

/** Nachricht als gelesen vormerken und gleich melden. */
export function markBoardRead(id: number): void {
  const user = currentUser();
  if (user === null || done.has(id)) return;
  done.add(id);
  const pending = readPending();
  const ids = pending?.user === user ? pending.ids : [];
  if (!ids.includes(id)) writePending({ user, ids: [...ids, id] });
  void flushBoardReads();
}

/** Vorgemerkte Meldungen senden (beim Start, wenn wieder Netz da ist, nach einem neuen Eintrag). */
export function flushBoardReads(): Promise<void> {
  sending ??= send().finally(() => {
    sending = null;
  });
  return sending;
}

async function send(): Promise<void> {
  const user = currentUser();
  for (;;) {
    const pending = readPending();
    if (user === null || pending === null || pending.ids.length === 0) return;
    // Von einem anderen Konto auf diesem Gerät: verwerfen (der Server nimmt sie nur für das angemeldete Konto an).
    if (pending.user !== user) return writePending(null);
    const batch = pending.ids.slice(0, BATCH);
    try {
      await api.markBoardRead(batch);
    } catch (err) {
      // Ohne Netz oder Server gerade nicht erreichbar: später noch einmal. Abgelehnt (z. B. abgemeldet): verwerfen.
      if (!(err instanceof ApiError) || err.status === 0 || err.status >= 500) return;
    }
    const rest = (readPending()?.ids ?? []).filter((id) => !batch.includes(id));
    writePending(rest.length > 0 ? { user, ids: rest } : null);
  }
}

if (typeof window !== 'undefined') {
  window.addEventListener('online', () => void flushBoardReads());
}

/**
 * Meldet die Nachricht als gelesen, sobald das Element ganz zu sehen war, während die App im Vordergrund ist.
 * $active: nur für Nachrichten, bei denen der Server read: false liefert.
 */
export function useReadWhenSeen(ref: RefObject<HTMLElement | null>, id: number, active: boolean): void {
  useEffect(() => {
    const el = ref.current;
    if (!active || !el || typeof IntersectionObserver === 'undefined') return;
    let top = false;
    let bottom = false;
    const observer = new IntersectionObserver(
      (entries) => {
        if (document.visibilityState !== 'visible') return;
        for (const entry of entries) {
          if (!entry.isIntersecting) continue;
          const rect = entry.boundingClientRect;
          const height = entry.rootBounds?.height ?? window.innerHeight;
          top ||= rect.top >= 0;
          bottom ||= rect.bottom <= height;
          if (top && bottom) {
            observer.disconnect();
            markBoardRead(id);
          }
        }
      },
      // Fein gestuft, damit auch lange Nachrichten beim Scrollen bis zum Ende gemeldet werden.
      { threshold: Array.from({ length: 21 }, (_, i) => i / 20) },
    );
    observer.observe(el);
    return () => observer.disconnect();
  }, [ref, id, active]);
}
