import { api, ApiError, type GalleryAdminAlbumDetail, type GallerySubmission } from './api';
import { readBase64 } from './backupFile';
import { formatNumber } from './format';
import { t, tn } from './i18n';

/**
 * Videos in die Galerie hochladen (Issue #350): MP4 und WebM bis 1 GB, in Stücken (jede Anfrage bleibt unter der
 * Grenze des Servers). Vorher zeichnet der Browser ein Standbild als Vorschau und liest Maße und Dauer.
 */
export const VIDEO_ACCEPT = '.mp4,.webm';
export const MAX_VIDEO_BYTES = 1024 * 1024 * 1024;
/** Versuche je Stück bei Netzfehlern oder Fehlern des Servers (5xx). */
const ATTEMPTS = 3;
/** Längste Kante des Standbilds */
const POSTER_EDGE = 1600;

export function isVideoFile(file: File): boolean {
  return /\.(mp4|webm)$/i.test(file.name);
}

/** „2 Bilder“, „1 Video“, „2 Bilder und 1 Video“ */
export function countFiles(files: File[]): string {
  const videos = files.filter(isVideoFile).length;
  const images = files.length - videos;
  const imageText = tn('{count} Bild', '{count} Bilder', images);
  const videoText = tn('{count} Video', '{count} Videos', videos);
  if (images > 0 && videos > 0) return t('{images} und {videos}', { images: imageText, videos: videoText });
  return images > 0 ? imageText : videos > 0 ? videoText : '';
}

export interface VideoMeta {
  /** JPEG als data:-Adresse; null, wenn der Browser das Video nicht zeichnen kann */
  poster: string | null;
  width: number;
  height: number;
  /** Sekunden */
  duration: number;
}

function once(el: HTMLVideoElement, event: string, ms = 15000): Promise<void> {
  return new Promise((resolve, reject) => {
    const timer = window.setTimeout(() => done(new Error('Zeit abgelaufen')), ms);
    const ok = () => done();
    const fail = () => done(new Error('Video nicht lesbar'));
    function done(err?: Error) {
      window.clearTimeout(timer);
      el.removeEventListener(event, ok);
      el.removeEventListener('error', fail);
      if (err) reject(err);
      else resolve();
    }
    el.addEventListener(event, ok);
    el.addEventListener('error', fail);
  });
}

/** Standbild (kurz nach dem Anfang), Maße und Dauer; was der Browser nicht lesen kann, bleibt leer. */
export async function videoMeta(file: Blob): Promise<VideoMeta> {
  const url = URL.createObjectURL(file);
  const video = document.createElement('video');
  video.muted = true;
  video.playsInline = true;
  video.preload = 'auto';
  const meta: VideoMeta = { poster: null, width: 0, height: 0, duration: 0 };
  try {
    const loaded = once(video, 'loadeddata');
    video.src = url;
    await loaded;
    meta.width = video.videoWidth;
    meta.height = video.videoHeight;
    meta.duration = Number.isFinite(video.duration) ? video.duration : 0;
    const seeked = once(video, 'seeked');
    video.currentTime = meta.duration > 0 ? Math.min(1, meta.duration / 10) : 0.1;
    await seeked;
    if (meta.width > 0 && meta.height > 0) {
      const scale = Math.min(1, POSTER_EDGE / Math.max(meta.width, meta.height));
      const canvas = document.createElement('canvas');
      canvas.width = Math.round(meta.width * scale);
      canvas.height = Math.round(meta.height * scale);
      canvas.getContext('2d')?.drawImage(video, 0, 0, canvas.width, canvas.height);
      const jpeg = canvas.toDataURL('image/jpeg', 0.85);
      meta.poster = jpeg.startsWith('data:image/jpeg') ? jpeg : null;
    }
  } catch {
    // ohne Standbild: In der Galerie erscheint eine Kachel mit ▶
  } finally {
    video.removeAttribute('src');
    video.load();
    URL.revokeObjectURL(url);
  }
  return meta;
}

function sizeLabel(bytes: number): string {
  return bytes >= 1024 * 1024 * 1024
    ? `${formatNumber(bytes / 1024 / 1024 / 1024, { minimumFractionDigits: 1, maximumFractionDigits: 1 })} GB`
    : `${formatNumber(Math.round(bytes / 1024 / 1024), { useGrouping: false })} MB`;
}

const wait = (ms: number) => new Promise((r) => window.setTimeout(r, ms));

interface Options {
  albumId: number;
  intern?: boolean;
  /** Anteil 0 bis 1 */
  onProgress?: (share: number) => void;
}

async function upload<T extends GalleryAdminAlbumDetail | GallerySubmission>(
  file: File,
  purpose: 'album' | 'submission',
  { albumId, intern, onProgress }: Options,
): Promise<T> {
  if (file.size > MAX_VIDEO_BYTES) {
    throw new Error(t('„{name}“ ist {size} groß, erlaubt sind höchstens 1 GB.', { name: file.name, size: sizeLabel(file.size) }));
  }
  const meta = await videoMeta(file);
  const session = await api.startVideoUpload({ album_id: albumId, name: file.name, size: file.size, purpose });
  try {
    onProgress?.(0);
    // Ein Stück schicken, bei Netzproblemen oder überlastetem Server noch einmal (der Server nimmt es nur einmal).
    const send = async (offset: number, data: string) => {
      for (let attempt = 1; ; attempt++) {
        try {
          return (await api.videoUploadChunk(session.id, offset, data)).received;
        } catch (e) {
          const retry = e instanceof ApiError && (e.status === 0 || e.status >= 500);
          if (!retry || attempt >= ATTEMPTS) throw e;
          await wait(1000 * attempt);
        }
      }
    };
    if (session.parallel && session.parallel > 1) {
      // Mehrere Stücke zugleich: Jede Anfrage kostet auf langsamem Webspace rund eine Sekunde, bevor PHP überhaupt
      // läuft; nacheinander wartet das Hochladen die meiste Zeit darauf. Jedes Stück beginnt an einer Grenze von
      // chunk_size, der Server setzt sie an der richtigen Stelle zusammen.
      const offsets: number[] = [];
      for (let at = 0; at < file.size; at += session.chunk_size) offsets.push(at);
      let next = 0;
      let sent = 0;
      let failed = false;
      const worker = async () => {
        while (next < offsets.length && !failed) {
          const at = offsets[next++];
          const piece = file.slice(at, at + session.chunk_size);
          try {
            await send(at, await readBase64(piece));
          } catch (e) {
            failed = true; // die anderen schicken nichts Neues mehr los
            throw e;
          }
          sent += piece.size;
          onProgress?.(sent / file.size);
        }
      };
      await Promise.all(Array.from({ length: Math.min(session.parallel, offsets.length) }, worker));
    } else {
      // Ältere Server: nur in Reihenfolge
      let offset = 0;
      while (offset < file.size) {
        offset = await send(offset, await readBase64(file.slice(offset, offset + session.chunk_size)));
        onProgress?.(offset / file.size);
      }
    }
    return await api.finishVideoUpload<T>({
      upload: session.id,
      poster: meta.poster,
      width: meta.width,
      height: meta.height,
      duration: meta.duration,
      intern,
      consent: purpose === 'submission',
    });
  } catch (e) {
    void api.cancelVideoUpload(session.id).catch(() => undefined);
    throw e;
  }
}

/** Video direkt in ein Album (manage_settings); Antwort wie beim Hochladen von Bildern */
export const uploadAlbumVideo = (file: File, options: Options) => upload<GalleryAdminAlbumDetail>(file, 'album', options);

/** Video einreichen (submit_gallery); das Einverständnis ist im Formular bestätigt */
export const submitVideo = (file: File, options: Options) => upload<GallerySubmission>(file, 'submission', options);
