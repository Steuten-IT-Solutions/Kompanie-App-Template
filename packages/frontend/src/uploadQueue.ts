/**
 * Hochladen in die Galerie (Einreichen, Hochladen ins Album, Geteiltes), das eine Unterbrechung übersteht.
 *
 * Jeder Auftrag (eine Auswahl von Bildern und Videos für ein Album) kommt zuerst auf das Gerät: die Dateien und ihr
 * Stand im Speicher UPLOAD_CACHE. Erst wenn alles angekommen ist, fällt er weg. Zwei Wege:
 * - Im Hintergrund (Background Fetch API, Chrome/Edge ab 74, Samsung Internet ab 11): Der Browser schickt die Anfragen
 *   selbst, zeigt den Fortschritt als Benachrichtigung und macht nach einem Funkloch weiter, auch bei geschlossener
 *   App. Was danach noch zu tun ist (Videos abschließen, Stand speichern), erledigt der Service Worker (public/sw.js,
 *   finishUploads). Was dort nicht ankam, lädt die App beim nächsten Öffnen selbst nach.
 * - Sonst (Safari/iPhone, Firefox) lädt die App selbst hoch. iOS hält eine Web-App im Hintergrund an; dann bleibt der
 *   Auftrag liegen, und die App macht beim nächsten Öffnen (oder sobald wieder Netz da ist) dort weiter, wo sie stand:
 *   fertige Bilder werden nicht noch einmal geschickt, bei Videos nur die fehlenden Stücke (der Server nimmt ein Stück,
 *   das er schon hat, ohne Fehler an; eine Sitzung hält er 24 Stunden).
 * Beim Abmelden löscht die App alle Speicher, auch offene Aufträge.
 */
import { ApiError, api, backgroundApi, backgroundRequest } from './api';
import { readBase64 } from './backupFile';
import { dataCache, dataUpdated } from './dataCache';
import { previewRole } from './preview';
import { t } from './i18n';
import { markSaved } from './unsaved';
import { countFiles, isVideoFile, tooBigMessage, videoMeta } from './videoUpload';

/** Speicher der Aufträge und ihrer Dateien (gleich in public/sw.js). */
export const UPLOAD_CACHE = 'kompanie-hochladen-v1';
/**
 * Parameter in der Adresse einer Anfrage im Hintergrund: Nummer der Datei und Anfang des Stücks eines Videos (gleich in
 * public/sw.js). Eigene Kopfzeilen gibt der Browser dem Service Worker in den Ergebnissen nicht mit.
 */
export const PART_PARAM = 'kompanie-teil';
export const OFFSET_PARAM = 'kompanie-ab';
const JOB_PARAM = 'kompanie-hochladen';
/** Nach einem Netzfehler so lange warten, bevor die App es von sich aus noch einmal versucht. */
const RETRY_MS = 30000;
/**
 * Kennt der Browser einen Auftrag im Hintergrund nicht mehr, übernimmt die App ihn erst nach dieser Zeit: Kurz nach dem
 * Ende des Hintergrund-Uploads ist er dort schon weg, während der Service Worker noch festhält, was angekommen ist
 * (höchstens 5 Minuten); sonst ginge alles doppelt hoch.
 */
const BACKGROUND_LOST_MS = 15 * 60 * 1000;
/** Aufträge, die dieses Fenster gerade dem Browser übergibt: nicht zugleich selbst hochladen. */
const preparing = new Set<string>();

export type UploadPurpose = 'album' | 'submission';

export interface QueuedFile {
  name: string;
  type: string;
  size: number;
  lastModified: number;
  video: boolean;
  state: 'open' | 'done' | 'failed';
  error?: string;
  /** Video: Sitzung beim Server und was dazu gehört */
  upload?: string;
  chunkSize?: number;
  parallel?: number;
  /** Video: Anfänge der Stücke, die der Server bestätigt hat */
  sent?: number[];
  poster?: string | null;
  width?: number;
  height?: number;
  duration?: number;
}

export interface UploadJob {
  id: string;
  purpose: UploadPurpose;
  albumId: number;
  intern: boolean;
  files: QueuedFile[];
  /** Läuft gerade im Hintergrund (Background Fetch) */
  background: boolean;
  /** Seit wann (ms), für den Fall, dass der Browser den Auftrag verliert */
  backgroundSince?: number;
  /** Ziel in der App nach dem Antippen der Benachrichtigung */
  route: string;
  /** Texte für den Service Worker, in der Sprache der App: fertig bzw. unvollständig ({done} setzt er ein) */
  done: string;
  partly: string;
  /** Für den Service Worker: Adresse der API, CSRF-Token und wo es ein neues gibt, Sprache */
  api: NonNullable<ReturnType<typeof backgroundApi>>;
}

export interface UploadProgress {
  /** Aufträge, die noch nicht fertig sind */
  jobs: number;
  /** Dateien darin, davon schon angekommen */
  files: number;
  doneFiles: number;
  /** Anteil 0 bis 1 der Datei, die gerade läuft (Videos), sonst null */
  share: number | null;
  /** läuft gerade (sonst: wartet auf Netz bzw. auf das nächste Öffnen) */
  running: boolean;
  background: boolean;
}

export interface UploadResult {
  /** läuft im Hintergrund weiter (Background Fetch) */
  background: boolean;
  /** unterbrochen (kein Netz): geht später von selbst weiter */
  paused: boolean;
  done: number;
  failed: { name: string; error: string }[];
}

const base = () => new URL(window.KOMPANIE_CONFIG?.appUrl ?? '.', location.href).href;
const jobKey = (id: string) => `${base()}${base().includes('?') ? '&' : '?'}${JOB_PARAM}=${encodeURIComponent(id)}`;
const fileKey = (id: string, index: number) => `${jobKey(id)}&datei=${index}`;
const hasCaches = () => typeof caches !== 'undefined';

async function saveJob(job: UploadJob): Promise<void> {
  const cache = await caches.open(UPLOAD_CACHE);
  await cache.put(jobKey(job.id), new Response(JSON.stringify(job), { headers: { 'Content-Type': 'application/json' } }));
}

async function deleteJob(job: UploadJob): Promise<void> {
  const cache = await caches.open(UPLOAD_CACHE);
  await Promise.all([cache.delete(jobKey(job.id)), ...job.files.map((_, i) => cache.delete(fileKey(job.id, i)))]);
}

/** Alle Aufträge auf dem Gerät, ältere zuerst. */
export async function pendingJobs(): Promise<UploadJob[]> {
  if (!hasCaches() || !(await caches.has(UPLOAD_CACHE))) return [];
  const cache = await caches.open(UPLOAD_CACHE);
  const out: UploadJob[] = [];
  for (const key of await cache.keys()) {
    const url = new URL(key.url);
    if (!url.searchParams.has(JOB_PARAM) || url.searchParams.has('datei')) continue;
    const res = await cache.match(key);
    const job = res ? ((await res.json().catch(() => null)) as UploadJob | null) : null;
    if (job?.id) out.push(job);
  }
  return out.sort((a, b) => (a.id < b.id ? -1 : 1));
}

async function storedFile(job: UploadJob, index: number): Promise<File | null> {
  const res = await (await caches.open(UPLOAD_CACHE)).match(fileKey(job.id, index));
  if (!res) return null;
  const f = job.files[index];
  return new File([await res.blob()], f.name, { type: f.type, lastModified: f.lastModified });
}

// ---- Fortschritt und Meldungen ----

type ProgressListener = (p: UploadProgress | null) => void;
type DoneListener = (message: string) => void;
const progressListeners = new Set<ProgressListener>();
const doneListeners = new Set<DoneListener>();
let lastProgress: UploadProgress | null = null;

function report(p: UploadProgress | null): void {
  lastProgress = p;
  for (const fn of progressListeners) fn(p);
}

/** Stand aller Aufträge (null: keiner offen); meldet sofort den aktuellen. */
export function onUploadProgress(fn: ProgressListener): () => void {
  progressListeners.add(fn);
  fn(lastProgress);
  return () => progressListeners.delete(fn);
}

/** Meldung, wenn ein Auftrag fertig ist (in der App oder im Hintergrund). */
export function onUploadDone(fn: DoneListener): () => void {
  doneListeners.add(fn);
  return () => doneListeners.delete(fn);
}

function announceDone(message: string): void {
  dataCache.clear();
  dataUpdated();
  for (const fn of doneListeners) fn(message);
}

async function refreshProgress(running: boolean, share: number | null = null): Promise<void> {
  const jobs = (await pendingJobs()).filter((j) => j.files.some((f) => f.state === 'open'));
  if (jobs.length === 0) return report(null);
  const files = jobs.reduce((n, j) => n + j.files.length, 0);
  const doneFiles = jobs.reduce((n, j) => n + j.files.filter((f) => f.state !== 'open').length, 0);
  report({ jobs: jobs.length, files, doneFiles, share, running, background: jobs.every((j) => j.background) });
}

/** Aufträge, die der Browser schon fertig hat (kleine Dateien sind fertig, bevor queueUpload antwortet). */
const finishedInBackground = new Set<string>();

/** Der Service Worker hat einen Auftrag im Hintergrund abgeschlossen (main.tsx): melden, Reste selbst hochladen. */
export function backgroundUploadFinished(message: string, id = ''): void {
  if (id) finishedInBackground.add(id);
  announceDone(message);
  void resumeUploads();
}

// ---- Hochladen im Hintergrund ----

interface BackgroundFetchManagerLike {
  fetch(
    id: string,
    requests: Request[],
    options?: { title?: string; icons?: { src: string; sizes?: string; type?: string }[] },
  ): Promise<unknown>;
  get(id: string): Promise<unknown>;
}

async function backgroundManager(): Promise<BackgroundFetchManagerLike | null> {
  if (typeof window === 'undefined' || !('BackgroundFetchManager' in window) || !navigator.serviceWorker?.controller || previewRole()) {
    return null;
  }
  const reg = await navigator.serviceWorker.ready;
  return (reg as unknown as { backgroundFetch?: BackgroundFetchManagerLike }).backgroundFetch ?? null;
}

/** {…head, "<field>": "<data>"} in Teilen: der große Base64-Text ohne weitere Kopie. */
function jsonParts(head: Record<string, unknown>, field: string, data: string): BlobPart[] {
  return [JSON.stringify(head).slice(0, -1) + ',' + JSON.stringify(field) + ':"', data, '"}'];
}

/** Sitzung für ein Video beginnen (Standbild, Maße), falls es noch keine hat. */
async function ensureSession(job: UploadJob, f: QueuedFile, file: File): Promise<void> {
  if (f.upload) return;
  const meta = await videoMeta(file);
  const session = await api.startVideoUpload({ album_id: job.albumId, name: f.name, size: f.size, purpose: job.purpose });
  Object.assign(f, {
    upload: session.id,
    chunkSize: session.chunk_size,
    parallel: session.parallel ?? 1,
    sent: [],
    poster: meta.poster,
    width: meta.width,
    height: meta.height,
    duration: meta.duration,
  });
  await saveJob(job);
}

function offsets(f: QueuedFile): number[] {
  const out: number[] = [];
  for (let at = 0; at < f.size; at += f.chunkSize!) if (!f.sent?.includes(at)) out.push(at);
  return out;
}

/** Auftrag dem Browser übergeben. false: geht hier nicht (dann lädt die App selbst hoch). */
async function startBackground(job: UploadJob, onPrepare?: (share: number) => void): Promise<boolean> {
  const bf = await backgroundManager();
  if (!bf) return false;
  const requests: Request[] = [];
  const open = job.files.map((f, i) => ({ f, i })).filter(({ f }) => f.state === 'open');
  const total = open.reduce((n, { f }) => n + f.size, 0) || 1;
  let read = 0;
  try {
    for (const { f, i } of open) {
      const file = await storedFile(job, i);
      if (!file) {
        Object.assign(f, { state: 'failed', error: t('Die Datei ist auf dem Gerät nicht mehr da.') });
        continue;
      }
      const part = { [PART_PARAM]: String(i) };
      if (f.video) {
        await ensureSession(job, f, file);
        for (const at of offsets(f)) {
          const data = await readBase64(file.slice(at, at + f.chunkSize!));
          requests.push(
            await backgroundRequest('/gallery/video-uploads/chunk', jsonParts({ upload: f.upload, offset: at }, 'data', data), {
              ...part,
              [OFFSET_PARAM]: String(at),
            }),
          );
          read += Math.min(f.chunkSize!, f.size - at);
          onPrepare?.(read / total);
        }
      } else {
        const data = await readBase64(file);
        const head = job.purpose === 'submission' ? { album_id: job.albumId, consent: true } : { intern: job.intern };
        const path = job.purpose === 'submission' ? '/gallery/submissions' : `/admin/gallery/albums/${job.albumId}/photos`;
        const start = JSON.stringify(head).slice(0, -1) + ',"file":{"name":' + JSON.stringify(f.name) + ',"data":"';
        requests.push(await backgroundRequest(path, [start, data, '"}}'], part));
        read += f.size;
        onPrepare?.(read / total);
      }
    }
    if (requests.length === 0) return false;
    job.background = true;
    job.backgroundSince = Date.now();
    job.api = backgroundApi() ?? job.api;
    await saveJob(job);
    const icon = document.querySelector<HTMLLinkElement>('link[rel="apple-touch-icon"]')?.href;
    const what = countFiles(open.map(({ f }) => new File([], f.name)));
    await bf.fetch(job.id, requests, {
      title:
        job.purpose === 'submission' ? t('Galerie: {files} einreichen', { files: what }) : t('Galerie: {files} hochladen', { files: what }),
      ...(icon ? { icons: [{ src: icon, sizes: '180x180', type: 'image/png' }] } : {}),
    });
    return true;
  } catch {
    // z. B. Downloads in Chrome gesperrt oder kein Platz: dann lädt die App selbst hoch
    job.background = false;
    await saveJob(job).catch(() => undefined);
    return false;
  }
}

// ---- Hochladen durch die App ----

let running: Promise<void> | null = null;
let retryTimer: ReturnType<typeof setTimeout> | null = null;
/** Ergebnis je Auftrag für den, der ihn begonnen hat */
const waiters = new Map<string, (r: UploadResult) => void>();

const retryable = (e: unknown) => !(e instanceof ApiError) || e.status === 0 || e.status >= 500;

const wait = (ms: number) => new Promise((r) => setTimeout(r, ms));

/** Ein Stück eines Videos; bei Netzproblemen oder überlastetem Server gleich noch zweimal (der Server nimmt es nur einmal). */
async function sendChunk(upload: string, offset: number, data: string): Promise<void> {
  for (let attempt = 1; ; attempt++) {
    try {
      await api.videoUploadChunk(upload, offset, data);
      return;
    } catch (e) {
      if (!retryable(e) || attempt >= 3) throw e;
      await wait(1000 * attempt);
    }
  }
}

/** Ein Bild hochladen bzw. ein Video zu Ende bringen. Wirft bei Netzfehlern (dann später weiter). */
async function sendFile(job: UploadJob, index: number, onShare: (share: number) => void): Promise<void> {
  const f = job.files[index];
  const file = await storedFile(job, index);
  if (!file) {
    Object.assign(f, { state: 'failed', error: t('Die Datei ist auf dem Gerät nicht mehr da.') });
    return;
  }
  try {
    if (!f.video) {
      if (job.purpose === 'submission') await api.submitGalleryPhoto(job.albumId, file);
      else await api.uploadGalleryPhoto(job.albumId, file, job.intern);
    } else {
      const tooBig = tooBigMessage(file);
      if (tooBig) throw new ApiError(tooBig, 400);
      for (let attempt = 0; ; attempt++) {
        await ensureSession(job, f, file);
        try {
          const todo = offsets(f);
          let next = 0;
          const worker = async () => {
            while (next < todo.length) {
              const at = todo[next++];
              await sendChunk(f.upload!, at, await readBase64(file.slice(at, at + f.chunkSize!)));
              f.sent = [...(f.sent ?? []), at];
              await saveJob(job);
              onShare((f.sent.length * f.chunkSize!) / f.size);
            }
          };
          await Promise.all(Array.from({ length: Math.max(1, Math.min(f.parallel ?? 1, todo.length)) }, worker));
          break;
        } catch (e) {
          // Sitzung abgelaufen (24 Stunden ohne Stück): einmal neu beginnen
          if (e instanceof ApiError && e.status === 404 && attempt === 0) {
            Object.assign(f, { upload: undefined, sent: [] });
            continue;
          }
          throw e;
        }
      }
      await api.finishVideoUpload({
        upload: f.upload!,
        poster: f.poster ?? null,
        width: f.width ?? 0,
        height: f.height ?? 0,
        duration: f.duration ?? 0,
        intern: job.intern,
        consent: job.purpose === 'submission',
      });
    }
    f.state = 'done';
  } catch (e) {
    if (retryable(e)) throw e;
    Object.assign(f, { state: 'failed', error: (e as Error).message });
    if (f.upload) void api.cancelVideoUpload(f.upload).catch(() => undefined);
  }
}

function result(job: UploadJob, extra: Partial<UploadResult> = {}): UploadResult {
  return {
    background: false,
    paused: false,
    done: job.files.filter((f) => f.state === 'done').length,
    failed: job.files.filter((f) => f.state === 'failed').map((f) => ({ name: f.name, error: f.error ?? '' })),
    ...extra,
  };
}

/** Text, wenn ein Auftrag fertig ist (wie in public/sw.js). */
function doneMessage(job: UploadJob): string {
  const done = job.files.filter((f) => f.state === 'done').length;
  return done === job.files.length ? job.done : job.partly.replace('{done}', String(done));
}

async function runQueue(): Promise<void> {
  for (const job of await pendingJobs()) {
    if (preparing.has(job.id)) continue;
    if (job.background) {
      // Läuft im Hintergrund, solange der Browser den Auftrag noch kennt; hat er ihn verloren (z. B. Browser-Daten
      // gelöscht), lädt die App selbst hoch, aber erst nach BACKGROUND_LOST_MS (siehe dort).
      const bf = await backgroundManager();
      if (!bf || (await bf.get(job.id).catch(() => null))) continue;
      if (Date.now() - (job.backgroundSince ?? 0) < BACKGROUND_LOST_MS) continue;
      job.background = false;
    }
    try {
      for (const [i, f] of job.files.entries()) {
        if (f.state !== 'open') continue;
        await refreshProgress(true, f.video ? 0 : null);
        await sendFile(job, i, (share) => void refreshProgress(true, share));
        await saveJob(job);
      }
    } catch {
      // Kein Netz oder Server überlastet: später weiter
      await saveJob(job).catch(() => undefined);
      waiters.get(job.id)?.(result(job, { paused: true }));
      waiters.delete(job.id);
      if (retryTimer === null) {
        retryTimer = setTimeout(() => {
          retryTimer = null;
          void resumeUploads();
        }, RETRY_MS);
      }
      return;
    }
    await deleteJob(job);
    const waiter = waiters.get(job.id);
    waiters.delete(job.id);
    announceDone(doneMessage(job));
    waiter?.(result(job));
  }
}

/** Offene Aufträge weiterführen: beim Start der App, wenn wieder Netz da ist, wenn sie wieder in den Vordergrund kommt. */
export function resumeUploads(): Promise<void> {
  if (!hasCaches() || previewRole()) return Promise.resolve();
  if (!running) {
    const run = async (): Promise<void> => {
      await runQueue();
      await refreshProgress(false);
    };
    // Nur ein Fenster zugleich (sonst ginge jede Datei doppelt hoch); ältere Browser ohne Web Locks: ohne Sperre
    const started: Promise<void> = (navigator.locks ? navigator.locks.request('kompanie-hochladen', run) : run()).then(() => undefined);
    running = started
      .catch(() => undefined)
      .finally(() => {
        running = null;
      });
  }
  return running ?? Promise.resolve();
}

/** Beim Start der App: offene Aufträge weiterführen und dafür auf Netz und Vordergrund achten. */
let started = false;
export function startUploadQueue(): void {
  if (!hasCaches()) return;
  void resumeUploads();
  if (started) return;
  started = true;
  window.addEventListener('online', () => void resumeUploads());
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') void resumeUploads();
  });
}

export interface NewUpload {
  files: File[];
  albumId: number;
  purpose: UploadPurpose;
  intern?: boolean;
  /** Vorbereiten (Dateien auf dem Gerät ablegen, für den Hintergrund lesen): Anteil 0 bis 1 */
  onPrepare?: (share: number) => void;
}

/**
 * Bilder und Videos hochladen bzw. einreichen. Erst auf dem Gerät ablegen, dann im Hintergrund oder durch die App.
 * Antwortet, sobald der Browser übernommen hat (background), der Auftrag fertig ist oder pausiert (kein Netz).
 */
export async function queueUpload({ files, albumId, purpose, intern = false, onPrepare }: NewUpload): Promise<UploadResult> {
  const info = backgroundApi();
  if (!hasCaches() || !info) throw new Error(t('Die App muss über ihre Adresse auf der Webseite geöffnet werden.'));
  const tooBig = files
    .filter(isVideoFile)
    .map(tooBigMessage)
    .find((m) => m !== null);
  if (tooBig) throw new Error(tooBig);
  const what = countFiles(files);
  const job: UploadJob = {
    id: `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`,
    purpose,
    albumId,
    intern,
    background: false,
    route: purpose === 'submission' ? 'galerie/einreichen' : `galerie/${albumId}`,
    done: purpose === 'submission' ? t('{files} eingereicht', { files: what }) : t('{files} hochgeladen', { files: what }),
    partly: t('Hochladen unvollständig: {done} von {total} angekommen', { done: '{done}', total: files.length }),
    api: info,
    files: files.map((f) => ({
      name: f.name,
      type: f.type,
      size: f.size,
      lastModified: f.lastModified,
      video: isVideoFile(f),
      state: 'open',
    })),
  };
  preparing.add(job.id);
  const cache = await caches.open(UPLOAD_CACHE);
  try {
    for (const [i, f] of files.entries()) await cache.put(fileKey(job.id, i), new Response(f));
    await saveJob(job);
  } catch {
    preparing.delete(job.id);
    await deleteJob(job).catch(() => undefined);
    throw new Error(t('Auf dem Gerät ist nicht genug Platz für die Dateien.'));
  }
  // Liegt auf dem Gerät und geht von dort aus hoch: Die Eingaben gelten als gespeichert (sonst fragte die Ansicht beim
  // Weitergehen nach, weil im Hintergrund keine Anfrage der App beim Server ankommt).
  markSaved();
  let background = false;
  try {
    background = await startBackground(job, onPrepare);
  } finally {
    preparing.delete(job.id);
  }
  if (background) {
    void refreshProgress(false);
    // Schon fertig: Die Meldung kam bereits (announceDone); die Ansicht soll sie nicht mit „lädt im Hintergrund“ überdecken.
    if (finishedInBackground.delete(job.id)) return { background: false, paused: false, done: job.files.length, failed: [] };
    return { background: true, paused: false, done: 0, failed: [] };
  }
  const finished = new Promise<UploadResult>((resolve) => waiters.set(job.id, resolve));
  // Läuft schon ein Durchgang (anderer Auftrag), holt er diesen danach dazu.
  void resumeUploads().then(() => {
    if (waiters.has(job.id)) void resumeUploads();
  });
  return finished;
}

/** Was eine Ansicht nach queueUpload meldet: null, wenn alles angekommen ist (die Meldung kommt dann global). */
export function uploadResultText(r: UploadResult): string | null {
  if (r.background) return t('Lädt im Hintergrund hoch. Du kannst die App schließen; den Fortschritt zeigt die Benachrichtigung.');
  if (r.paused)
    return t('Keine Verbindung: Das Hochladen geht weiter, sobald die App wieder Netz hat, auch nach dem Schließen und erneuten Öffnen.');
  if (r.failed.length === 0) return null;
  return r.failed.map((f) => `${f.name}: ${f.error}`).join(' · ');
}
