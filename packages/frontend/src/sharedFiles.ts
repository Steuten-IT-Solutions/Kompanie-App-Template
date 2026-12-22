/**
 * Bilder und Videos, die jemand an die installierte App geteilt hat (Teilen-Menü des Handys, share_target im Manifest).
 * Der Service Worker (public/sw.js, receiveShare) legt sie im Speicher SHARE_CACHE ab und öffnet #/galerie/geteilt:
 * Verwalter laden sie dort direkt hoch (views/GalerieGeteilt.tsx), alle anderen reichen sie ein
 * (views/GalerieEinreichungen.tsx). Sie bleiben liegen, bis sie hochgeladen oder eingereicht sind oder die Person beim
 * Einreichen andere Dateien wählt; beim Abmelden löscht die App sie wie alle Speicher.
 */

export const SHARE_CACHE = 'kompanie-geteilt-v1';

/** Endungen, die die Galerie annimmt (wie das Formular), je Typ die übliche, falls der Name keine hat. */
const EXTENSIONS: Record<string, string> = {
  'image/jpeg': 'jpg',
  'image/png': 'png',
  'image/webp': 'webp',
  'video/mp4': 'mp4',
  'video/webm': 'webm',
};
const ACCEPTED = /\.(jpe?g|png|webp|mp4|webm)$/i;

/**
 * Name, unter dem die Datei eingereicht wird: Manche Apps teilen Dateien ohne passende Endung (z. B. „image“ oder
 * „12345“). Die Galerie erkennt Videos und Bilder an der Endung, also bei bekanntem Typ die Endung ergänzen.
 * null: Die Galerie nimmt die Datei nicht an.
 */
export function sharedName(name: string, type: string): string | null {
  const base = name.trim() || 'geteilt';
  if (ACCEPTED.test(base)) return base;
  const ext = EXTENSIONS[type.toLowerCase().split(';')[0].trim()];
  return ext ? `${base}.${ext}` : null;
}

export interface SharedFiles {
  /** Dateien, die die Galerie annimmt, in der Reihenfolge des Teilens */
  files: File[];
  /** So viele geteilte Dateien nimmt die Galerie nicht an (anderes Format). */
  skipped: number;
}

/** Geteilte Dateien lesen (ohne sie zu löschen); keine oder kein Speicher: leer. */
export async function readSharedFiles(): Promise<SharedFiles> {
  const empty = { files: [], skipped: 0 };
  if (typeof caches === 'undefined' || !(await caches.has(SHARE_CACHE))) return empty;
  const cache = await caches.open(SHARE_CACHE);
  const keys = [...(await cache.keys())].sort((a, b) => (a.url < b.url ? -1 : a.url > b.url ? 1 : 0));
  const out: SharedFiles = { files: [], skipped: 0 };
  for (const key of keys) {
    const res = await cache.match(key);
    if (!res) continue;
    const type = res.headers.get('Content-Type') ?? '';
    let raw = '';
    try {
      raw = decodeURIComponent(res.headers.get('X-Kompanie-Name') ?? '');
    } catch {
      raw = '';
    }
    const name = sharedName(raw, type);
    if (name === null) {
      out.skipped++;
      continue;
    }
    const modified = Number(res.headers.get('X-Kompanie-Modified')) || Date.now();
    out.files.push(new File([await res.blob()], name, { type, lastModified: modified }));
  }
  return out;
}

/** Geteilte Dateien wegwerfen (eingereicht oder durch andere ersetzt). */
export async function clearSharedFiles(): Promise<void> {
  if (typeof caches !== 'undefined') await caches.delete(SHARE_CACHE);
}
