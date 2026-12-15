// Art und Typ eines Anhangs an einem Termin aus Google Kalender (eventAttachments.tsx), ohne React zum Testen.

import type { EventAttachment } from './api';
import { safeFileName } from './downloadFiles';
import { t } from './i18n';

export type Kind = 'pdf' | 'image' | 'file';

/** pdf und Bilder zeigt die App selbst an, alles andere wird heruntergeladen (wie im Bereich Dokumente). */
export function attachmentKind(mime: string): Kind {
  if (mime === 'application/pdf') return 'pdf';
  if (/^image\/(jpeg|png|gif|webp)$/.test(mime)) return 'image';
  return 'file';
}

/** Kurzer Typ für die Liste, z. B. „PDF“; leer, wenn unbekannt. */
export function attachmentType(mime: string): string {
  if (mime === 'application/pdf') return 'PDF';
  if (mime.startsWith('image/')) return t('Bild');
  if (mime.startsWith('application/vnd.google-apps.')) return 'Google';
  if (/wordprocessingml|msword|opendocument\.text/.test(mime)) return 'Word';
  if (/spreadsheetml|ms-excel|opendocument\.spreadsheet/.test(mime)) return 'Excel';
  if (/presentationml|ms-powerpoint|opendocument\.presentation/.test(mime)) return 'PowerPoint';
  return '';
}

/**
 * Dateiname zum Herunterladen: der Titel aus Google Kalender; als PDF exportierte Google Docs (Typ PDF, Titel ohne Endung)
 * bekommen „.pdf“, damit das Handy die Datei mit einem PDF-Programm öffnet.
 */
export function attachmentFileName(attachment: Pick<EventAttachment, 'title' | 'mime'>): string {
  const name = safeFileName(attachment.title, t('Anhang'));
  return attachment.mime === 'application/pdf' && !/\.pdf$/i.test(name) ? `${name}.pdf` : name;
}
