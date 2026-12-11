// Schwarzes Brett (Issue #5): zuletzt geladene Einträge (Nachrichten und für Mitglieder laufende Umfragen, Issue #4),
// Ablauf und „auf diesem Gerät ausgeblendet“.
//
// Die App lädt das Brett beim Öffnen, wenn sie wieder in den Vordergrund kommt und wenn eine Benachrichtigung
// angetippt wird (Ziel #/brett). Ohne Netz liefert der Service Worker die zuletzt geladene Antwort; abgelaufene
// Einträge blendet die App anhand von expires_at selbst aus.

import { useEffect, useState } from 'react';
import { api, can, config, type BoardItem } from './api';
import { DATA_UPDATED } from './dataCache';
import { flushBoardReads } from './boardReads';

export const BOARD_CHANGED = 'kompanie-board-changed';
/** Nach dem Einrichten der Signatur (Konto) zurück zum Brett bzw. zur E-Mail, wo der Entwurf wartet (Issue #172). */
export const SIGNATURE_RETURN_KEY = 'kompanie-signature-return';
const DISMISSED_KEY = 'kompanie-board-dismissed';

let items: BoardItem[] | null = null;
/** Zuletzt gestartete Ladeanfrage: Eine ältere, die später ankommt, überschreibt keinen neueren Stand. */
let latestRequest = 0;

/** Wer das Brett mit allen internen Nachrichten sieht (und in der Navigation hat): Bereich an und Recht view_board (wie BoardService::isRecipient im Kern). */
export function boardVisible(): boolean {
  return !!config?.features.board && can('view_board');
}

/**
 * Wer das Brett überhaupt lädt: bei eingeschaltetem Bereich alle, auch ohne Anmeldung. Ohne view_board liefert der
 * Server nur die öffentlichen Nachrichten (BoardService::canRead); Banner und Seite erscheinen dann nur mit solchen.
 */
export function boardReadable(): boolean {
  return !!config?.features.board;
}

/** Alle Nachrichten sehen, auch für andere, mit letzter Änderung, Mailversand und Verlauf (post_board setzt es voraus). */
export function boardSeesAll(): boolean {
  return !!config?.features.board && can('view_board_history');
}

/** Schreiben, ändern und löschen. */
export function canPostBoard(): boolean {
  return !!config?.features.board && can('post_board');
}

/** Umfragen (Issue #4): wer das Recht vote_polls und ein Konto hat, nimmt teil (wie PollService::isParticipant im Kern). */
export function pollsVisible(): boolean {
  return !!config?.features.polls && !!config.user && can('vote_polls');
}

/** Umfragen anlegen, ändern, beenden, löschen. */
export function canManagePolls(): boolean {
  return !!config?.features.polls && can('manage_polls');
}

/**
 * Lädt das Brett neu; ohne Verbindung (und ohne gespeicherte Antwort) bleibt der letzte Stand. Gibt die Fehlermeldung
 * zurück oder null.
 */
export async function refreshBoard(): Promise<string | null> {
  if (!boardReadable()) return null;
  const request = ++latestRequest;
  let loaded: BoardItem[];
  try {
    loaded = (await api.board()).items;
  } catch (err) {
    return (err as Error).message;
  }
  // Ohne Netz gelesene Nachrichten nachmelden (Issue #576), sobald das Brett wieder lädt
  void flushBoardReads();
  if (request !== latestRequest) return null;
  items = loaded;
  window.dispatchEvent(new Event(BOARD_CHANGED));
  return null;
}

/** Wurde das Brett schon einmal geladen? */
export const boardLoaded = (): boolean => items !== null;

const isValid = (item: BoardItem, now: number): boolean => item.expires_at === null || Date.parse(item.expires_at) > now;

/**
 * Kennung für „ausgeblendet“: Nach einer Änderung (neues updated_at) erscheint der Eintrag wieder – bei Umfragen z. B.
 * nach einer neuen Frage oder einem neuen Ende.
 */
const dismissKey = (item: BoardItem): string => `${item.kind}:${item.id}@${item.updated_at}`;

function readDismissed(): string[] {
  try {
    const raw = JSON.parse(localStorage.getItem(DISMISSED_KEY) ?? '[]');
    return Array.isArray(raw) ? raw.filter((k): k is string => typeof k === 'string') : [];
  } catch {
    return [];
  }
}

export function isDismissed(item: BoardItem): boolean {
  return readDismissed().includes(dismissKey(item));
}

/** Auf diesem Gerät ausblenden; vergisst dabei Einträge, die es nicht mehr gibt. */
export function dismiss(item: BoardItem): void {
  const current = new Set((items ?? []).map(dismissKey));
  const next = [...readDismissed().filter((k) => current.has(k)), dismissKey(item)];
  try {
    localStorage.setItem(DISMISSED_KEY, JSON.stringify(next));
  } catch {
    // privater Modus o. ä.: nur bis zum nächsten Laden ausgeblendet
    dismissedInMemory.add(dismissKey(item));
  }
  window.dispatchEvent(new Event(BOARD_CHANGED));
}

const dismissedInMemory = new Set<string>();

/**
 * Gültige Einträge, neueste zuerst; aktualisiert sich bei neuen Daten und sobald einer abläuft. Lädt beim ersten
 * Aufruf und wenn die App wieder sichtbar wird.
 */
export function useBoard(): { items: BoardItem[]; dismissed: (item: BoardItem) => boolean } {
  const [, setTick] = useState(0);
  useEffect(() => {
    const changed = () => setTick((t) => t + 1);
    const visible = () => {
      if (document.visibilityState === 'visible') void refreshBoard();
    };
    const updated = () => void refreshBoard();
    window.addEventListener(BOARD_CHANGED, changed);
    window.addEventListener(DATA_UPDATED, updated);
    document.addEventListener('visibilitychange', visible);
    if (items === null) void refreshBoard();
    return () => {
      window.removeEventListener(BOARD_CHANGED, changed);
      window.removeEventListener(DATA_UPDATED, updated);
      document.removeEventListener('visibilitychange', visible);
    };
  }, []);

  const now = Date.now();
  const valid = (items ?? []).filter((i) => isValid(i, now));
  // Neu zeichnen, sobald der nächste Eintrag abläuft.
  const ends = valid.flatMap((i) => (i.expires_at === null ? [] : [Date.parse(i.expires_at)]));
  const nextAt = ends.length > 0 ? Math.min(...ends) : null;
  useEffect(() => {
    if (nextAt === null) return;
    const t = setTimeout(() => setTick((v) => v + 1), Math.min(Math.max(0, nextAt - Date.now()) + 50, 2 ** 31 - 1));
    return () => clearTimeout(t);
  }, [nextAt]);

  return { items: valid, dismissed: (item) => dismissedInMemory.has(dismissKey(item)) || isDismissed(item) };
}
