import { formatNumber } from './format';
import { t, tn } from './i18n';

/**
 * Videos in die Galerie hochladen (Issue #350): MP4 und WebM bis 1 GB, in Stücken (jede Anfrage bleibt unter der
 * Grenze des Servers). Vorher zeichnet der Browser ein Standbild als Vorschau und liest Maße und Dauer.
 */
export const VIDEO_ACCEPT = '.mp4,.webm';
export const MAX_VIDEO_BYTES = 1024 * 1024 * 1024;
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

/** Meldung, wenn ein Video größer ist als erlaubt (MAX_VIDEO_BYTES); sonst null. */
export function tooBigMessage(file: { name: string; size: number }): string | null {
  return file.size > MAX_VIDEO_BYTES
    ? t('„{name}“ ist {size} groß, erlaubt sind höchstens 1 GB.', { name: file.name, size: sizeLabel(file.size) })
    : null;
}
