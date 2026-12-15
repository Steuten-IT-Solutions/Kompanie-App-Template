// Anhänge an Terminen aus Google Kalender (Dateien in Google Drive): Liste am Termin und Fenster zum Ansehen.
//
// Die App holt die Datei über ihre eigene Adresse (url): Der Server lädt sie mit dem Google-Zugang aus Drive, so braucht
// niemand ein Google-Konto oder eine Freigabe in Drive. Geht das nicht (url null: Google-eigene Datei, kein
// Google-Zugang), führt der Eintrag direkt zu Google (drive_url). Im Fenster steht der Link zu Google immer als Rückfall.

import { Suspense, useEffect, useState } from 'react';
import type { CalendarEvent, EventAttachment } from './api';
import { isEventFileCached, whenControlled } from './offline';
import { safeFileName } from './downloadFiles';
import { saveFile } from './saveFile';
import { Loading, lazyView, Sheet } from './ui';
import { t } from './i18n';
import { attachmentKind, attachmentType } from './eventAttachmentTypes';

const PdfViewer = lazyView(() => import('./views/PdfViewer'));

/** Fehlertext zum Status der Auslieferung (EventAttachmentService::forDelivery). */
function statusMessage(status: number): string {
  if (status === 404) return t('Die App kann diese Datei in Google Drive nicht lesen (gelöscht oder nicht freigegeben).');
  if (status === 413) return t('Die Datei ist zu groß, um sie über die App zu öffnen.');
  if (status === 502 || status === 503) return t('Google Drive ist gerade nicht erreichbar.');
  return t('Fehler {status}', { status });
}

async function fetchAttachment(url: string): Promise<Blob> {
  await whenControlled();
  let res: Response;
  try {
    res = await fetch(url, { credentials: 'same-origin' });
  } catch {
    throw new Error(t('Keine Verbindung.'));
  }
  if (!res.ok) throw new Error(statusMessage(res.status));
  return res.blob();
}

/** Liste der Anhänge am geöffneten Termin; nichts, wenn es keine gibt. */
export function EventAttachments({ ev }: { ev: CalendarEvent }) {
  const [open, setOpen] = useState<EventAttachment | null>(null);
  const [offline, setOffline] = useState<ReadonlySet<string>>(new Set());
  const items = ev.attachments ?? [];
  // Welche Anhänge schon offline liegen; auch nach dem Schließen des Fensters neu prüfen (Geöffnetes liegt jetzt dort).
  useEffect(() => {
    let alive = true;
    const urls = (ev.attachments ?? []).flatMap((a) => (a.url ? [a.url] : []));
    void Promise.all(urls.map(async (u) => ((await isEventFileCached(u)) ? u : null))).then(
      (found) => alive && setOffline(new Set(found.filter((u): u is string => u !== null))),
    );
    return () => {
      alive = false;
    };
  }, [ev.attachments, open]);
  if (items.length === 0) return null;
  return (
    <>
      <ul className="attachment-list event-attachments" aria-label={t('Anhänge')}>
        {items.map((a, i) => {
          const type = attachmentType(a.mime);
          const label = (
            <>
              <span className="attachment-icon" aria-hidden="true">
                📎
              </span>
              <span className="attachment-name">{a.title}</span>
              {type && <span className="muted small"> ({type})</span>}
            </>
          );
          return (
            <li key={`${i}-${a.title}`}>
              {a.url ? (
                <button type="button" className="attachment-link" onClick={() => setOpen(a)}>
                  {label}
                  {offline.has(a.url) && <span className="muted small"> · {t('offline verfügbar')}</span>}
                </button>
              ) : a.drive_url ? (
                <a className="attachment-link" href={a.drive_url} target="_blank" rel="noreferrer">
                  {label}
                </a>
              ) : (
                <span className="attachment-link">{label}</span>
              )}
            </li>
          );
        })}
      </ul>
      {open && open.url && <AttachmentSheet attachment={open} url={open.url} onClose={() => setOpen(null)} />}
    </>
  );
}

/** Fenster mit der Datei: PDF und Bilder angezeigt, sonst „Herunterladen“; darunter der Link zu Google. */
function AttachmentSheet({ attachment, url, onClose }: { attachment: EventAttachment; url: string; onClose: () => void }) {
  const kind = attachmentKind(attachment.mime);
  return (
    <Sheet title={attachment.title} onClose={onClose}>
      {kind === 'pdf' ? (
        <Suspense fallback={<Loading shape="text" chunk />}>
          <PdfViewer url={url} title={attachment.title} />
        </Suspense>
      ) : kind === 'image' ? (
        <ImageView url={url} title={attachment.title} />
      ) : (
        <DownloadButton attachment={attachment} url={url} />
      )}
      {attachment.drive_url && (
        <p className="small muted event-attachment-drive">
          <a href={attachment.drive_url} target="_blank" rel="noreferrer">
            {t('In Google Drive öffnen')}
          </a>
        </p>
      )}
    </Sheet>
  );
}

function ImageView({ url, title }: { url: string; title: string }) {
  const [src, setSrc] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    let objectUrl: string | null = null;
    let alive = true;
    fetchAttachment(url)
      .then((blob) => {
        objectUrl = URL.createObjectURL(blob);
        if (alive) setSrc(objectUrl);
      })
      .catch((e: Error) => alive && setError(e.message));
    return () => {
      alive = false;
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    };
  }, [url]);
  if (error) return <p className="error">{error}</p>;
  if (!src) return <Loading shape="text" />;
  return <img className="pdf-page" src={src} alt={title} />;
}

function DownloadButton({ attachment, url }: { attachment: EventAttachment; url: string }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  async function download() {
    setBusy(true);
    setError(null);
    try {
      const blob = await fetchAttachment(url);
      await saveFile(blob, safeFileName(attachment.title, t('Anhang')), { title: attachment.title, mime: attachment.mime || undefined });
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  }
  return (
    <>
      <p className="muted">{t('Diese Datei lässt sich nur herunterladen.')}</p>
      <button type="button" className="btn btn-block" disabled={busy} onClick={() => void download()}>
        {busy ? t('Lädt …') : t('Herunterladen')}
      </button>
      {error && <p className="error">{error}</p>}
    </>
  );
}
