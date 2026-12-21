// Hilfen für die Offline-Verfügbarkeit über den Service Worker.

/**
 * Wartet, bis der Service Worker die Seite steuert. Beim allerersten Aufruf der App
 * dauert das einen Moment; ohne ihn landet die Datei nicht im Offline-Speicher.
 */
export async function whenControlled(timeoutMs = 3000): Promise<void> {
  if (!('serviceWorker' in navigator) || navigator.serviceWorker.controller) return;
  await new Promise<void>((resolve) => {
    const timer = setTimeout(resolve, timeoutMs);
    navigator.serviceWorker.addEventListener(
      'controllerchange',
      () => {
        clearTimeout(timer);
        resolve();
      },
      { once: true },
    );
  });
}

/** Name des Speichers für Dokumente im Service Worker (public/sw.js). */
const DOCS_CACHE = 'kompanie-docs-v1';

/**
 * Gespeicherte Dokumente entfernen, die es nicht mehr gibt oder die man nicht mehr sehen darf (nicht mehr in der Liste),
 * und ältere Fassungen. Sonst blieben sie bis zum Abmelden auf dem Gerät.
 */
export async function pruneDocumentCache(urls: string[]): Promise<void> {
  try {
    if (!('caches' in window) || !(await caches.has(DOCS_CACHE))) return;
    const keep = new Set(urls.map((u) => new URL(u, location.href).href));
    const cache = await caches.open(DOCS_CACHE);
    await Promise.all((await cache.keys()).filter((r) => !keep.has(r.url)).map((r) => cache.delete(r)));
  } catch {
    // Speicher nicht verfügbar: nichts zu tun.
  }
}

/** Name des Speichers für Anhänge an Terminen aus Google Kalender im Service Worker (public/sw.js). */
const EVENT_FILES_CACHE = 'kompanie-terminanhaenge-v1';

/**
 * Gespeicherte Anhänge an Terminen entfernen, die an keinem kommenden Termin mehr hängen (vergangen, entfernt, Termin
 * nicht mehr sichtbar). Sonst blieben sie bis zum Abmelden auf dem Gerät.
 */
export async function pruneEventFileCache(urls: string[]): Promise<void> {
  try {
    if (!('caches' in window) || !(await caches.has(EVENT_FILES_CACHE))) return;
    const keep = new Set(urls.map((u) => new URL(u, location.href).href));
    const cache = await caches.open(EVENT_FILES_CACHE);
    await Promise.all((await cache.keys()).filter((r) => !keep.has(r.url)).map((r) => cache.delete(r)));
  } catch {
    // Speicher nicht verfügbar: nichts zu tun.
  }
}

/**
 * Liegt der Anhang eines Termins schon im Speicher des Service Workers (also offline verfügbar)? Verknüpfte Dokumente
 * (dokument/<id>) liegen im Speicher der Dokumente.
 */
export async function isEventFileCached(url: string): Promise<boolean> {
  try {
    if (!('caches' in window)) return false;
    // ignoreVary wie bei Dokumenten (Hoster mit „Vary: accept“)
    for (const name of [EVENT_FILES_CACHE, DOCS_CACHE]) {
      if (await (await caches.open(name)).match(url, { ignoreVary: true })) return true;
    }
    return false;
  } catch {
    return false;
  }
}
