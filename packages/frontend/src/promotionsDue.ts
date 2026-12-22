import { useEffect, useState } from 'react';
import { api, can, config, type Promotion } from './api';
import { dataCache } from './dataCache';
import { dueCount, soonCount, type NewlyDue } from './promotionCheck';

/**
 * Zahl der Mitglieder, die zur Beförderung bereit sind (und die bald bereit sind), für die Kachel „Beförderungen“. Nur im Speicher; nach
 * einer eigenen Änderung (siehe dataCache.generation) lädt der nächste Aufruf neu.
 */
let count: number | null = null;
/** Bald bereit (zweiter Kreis); kommt mit derselben Liste. */
let soon: number | null = null;
let loadedAt = -1;
let pending: Promise<Promotion[] | null> | null = null;
let pendingAt = -1;
const listeners = new Set<(n: PromotionCounts) => void>();

export type PromotionCounts = { due: number | null; soon: number | null };
const counts = (): PromotionCounts => ({ due: count, soon });

/** Beförderungsübersicht sichtbar: Beförderungen sehen (view_promotions), mit den Bereichen Dienstgrade und Punkte. */
export const promotionsAllowed = (): boolean => !!config?.features.ranks && !!config?.features.points && can('view_promotions');

/** Zahl aus einer frisch geladenen Beförderungsliste übernehmen. */
export function notePromotions(list: Promotion[], since = dataCache.generation()) {
  if (since !== dataCache.generation()) return;
  count = dueCount(list);
  soon = soonCount(list);
  loadedAt = since;
  listeners.forEach((l) => l(counts()));
}

/** Beförderungsliste neu laden und die Zahl aktualisieren; null ohne Recht oder bei einem Fehler. */
export function refreshPromotions(): Promise<Promotion[] | null> {
  if (!promotionsAllowed()) return Promise.resolve(null);
  const since = dataCache.generation();
  // Eine laufende Anfrage nur mitnehmen, wenn sie nach der letzten eigenen Änderung begann (sonst ist sie veraltet).
  if (pending && pendingAt === since) return pending;
  pendingAt = since;
  const request: Promise<Promotion[] | null> = api
    .promotions()
    .then((list) => {
      notePromotions(list, since);
      return list;
    })
    .catch(() => {
      // Nicht bei jedem Anzeigen erneut versuchen; die nächste eigene Änderung lädt wieder.
      loadedAt = since;
      return null;
    })
    .finally(() => {
      if (pending === request) pending = null;
    });
  pending = request;
  return request;
}

/* Wer nach dem Vergeben von Punkten neu eine Schwelle erreicht hat: Hinweis oben in der Verwaltung, bis er geschlossen
 * wird (das Formular steht auf mehreren Seiten, nach dem Speichern geht es teils woandershin). */
let reached: NewlyDue[] = [];
const reachedListeners = new Set<(r: NewlyDue[]) => void>();

export function setReached(next: NewlyDue[]) {
  reached = next;
  reachedListeners.forEach((l) => l(reached));
}

export function useReached(): NewlyDue[] {
  const [r, setR] = useState(reached);
  useEffect(() => {
    reachedListeners.add(setR);
    setR(reached);
    return () => {
      reachedListeners.delete(setR);
    };
  }, []);
  return r;
}

/** Zahlen für die Kachel (bereit, bald bereit); lädt beim ersten Mal und nach eigenen Änderungen neu. */
export function usePromotionsDue(): PromotionCounts {
  const allowed = promotionsAllowed();
  const [n, setN] = useState<PromotionCounts>(allowed ? counts() : { due: null, soon: null });
  // Nach jedem Zeichnen, damit eigene Änderungen gleich neu laden; setN mit demselben Wert zeichnet nicht neu.
  // eslint-disable-next-line react-hooks/exhaustive-deps -- ohne Liste gewollt
  useEffect(() => {
    if (!allowed) return;
    listeners.add(setN);
    setN(counts());
    if (loadedAt !== dataCache.generation()) void refreshPromotions();
    return () => {
      listeners.delete(setN);
    };
  });
  return allowed ? n : { due: null, soon: null };
}
