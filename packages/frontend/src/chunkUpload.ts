import { readBase64 } from './backupFile';

/** Versuche je Stück bei Netzfehlern oder Fehlern des Servers (5xx). */
const ATTEMPTS = 3;
/** Kleiner werden die Stücke nicht, wenn der Webserver sie ablehnt (413). */
const CHUNK_MIN = 64 * 1024;

/** HTTP-Status eines Fehlers der API (ApiError; hier ohne Import, damit die Tests ohne api.ts auskommen); 0 = Netz weg. */
const statusOf = (e: unknown) => (e as { status?: unknown } | null)?.status;

const wait = (ms: number) => new Promise((r) => window.setTimeout(r, ms));

export interface ChunkApi {
  start: (size: number) => Promise<{ id: string; chunk_size: number }>;
  chunk: (upload: string, offset: number, data: string) => Promise<{ received: number }>;
  cancel: (upload: string) => Promise<unknown>;
}

/**
 * Datei in Stücken hochladen (jede Anfrage bleibt unter der Grenze des Servers); gibt die Kennung der Sitzung zurück.
 * Bei einem Fehler ist die Sitzung gelöscht.
 *
 * @param onProgress Anteil 0 bis 1
 */
export async function uploadInChunks(file: Blob, server: ChunkApi, onProgress?: (share: number) => void): Promise<string> {
  const session = await server.start(file.size);
  let size = session.chunk_size;
  try {
    let offset = 0;
    onProgress?.(0);
    while (offset < file.size) {
      let data = await readBase64(file.slice(offset, offset + size));
      for (let attempt = 1; ; attempt++) {
        try {
          offset = (await server.chunk(session.id, offset, data)).received;
          break;
        } catch (e) {
          // Der Webserver erlaubt weniger als PHP (die Größe der Stücke kennt nur dessen Grenze): kleinere Stücke
          if (statusOf(e) === 413 && size > CHUNK_MIN) {
            size = Math.max(CHUNK_MIN, Math.floor(size / 2));
            data = await readBase64(file.slice(offset, offset + size));
            attempt = 0;
            continue;
          }
          // Netz weg oder Server überlastet: dasselbe Stück noch einmal (der Server nimmt es nur einmal)
          const status = statusOf(e);
          const retry = typeof status === 'number' && (status === 0 || status >= 500);
          if (!retry || attempt >= ATTEMPTS) throw e;
          await wait(1000 * attempt);
        }
      }
      onProgress?.(offset / file.size);
    }
    return session.id;
  } catch (e) {
    void server.cancel(session.id).catch(() => undefined);
    throw e;
  }
}
