// Blöcke beim Bearbeiten (ohne React, für Tests): neue Blöcke, aus der Antwort des Servers, Verschieben.
import type {
  Block,
  BlockAudience,
  BlockInput,
  ButtonBlock,
  ContactsBlock,
  CountdownBlock,
  DividerBlock,
  DocumentBlock,
  EventsBlock,
  FactsBlock,
  ImageBlock,
  MapBlock,
  NewsBlock,
  NoticeBlock,
  PollBlock,
  AlbumBlock,
  ScheduleBlock,
  SponsorsBlock,
  TextBlock,
} from '../api';
import { t } from '../i18n';

export type TextDraft = Omit<TextBlock, never>;
export type CountdownDraft = Omit<CountdownBlock, 'starts_at' | 'ends_at' | 'timezone' | 'event_title' | 'from_at'> & {
  event_title?: string | null;
};
export type ButtonDraft = ButtonBlock;
export type EventsDraft = Omit<EventsBlock, 'events'>;
export type NewsDraft = Omit<NewsBlock, 'news'>;
export type ContactsDraft = Omit<ContactsBlock, 'offices'>;
export type NoticeDraft = NoticeBlock;
export type DividerDraft = DividerBlock;
export type ScheduleDraft = ScheduleBlock;
export type FactsDraft = FactsBlock;
export type PollDraft = Omit<PollBlock, 'poll'> & { poll_title?: string };
export type AlbumDraft = Omit<AlbumBlock, 'album'> & { album_title?: string };
export type DocumentDraft = Omit<DocumentBlock, 'document'> & { document_title?: string };
export type SponsorsDraft = Omit<SponsorsBlock, 'sponsors'>;
export type MapDraft = MapBlock;
export type ImageDraft = ImageBlock;
export type BlockDraft =
  | TextDraft
  | CountdownDraft
  | ButtonDraft
  | EventsDraft
  | NewsDraft
  | ContactsDraft
  | NoticeDraft
  | DividerDraft
  | ScheduleDraft
  | FactsDraft
  | PollDraft
  | AlbumDraft
  | DocumentDraft
  | SponsorsDraft
  | MapDraft
  | ImageDraft;
export type BlockKind = BlockDraft['type'];

/** Gruppen im Fenster „Block einfügen“ (Reihenfolge der Anzeige). */
export const BLOCK_GROUPS = [
  { id: 'media', label: t('Text und Medien') },
  { id: 'dates', label: t('Termine und Ablauf') },
  { id: 'club', label: t('Personen und Zahlen') },
  { id: 'action', label: t('Mitmachen und Links') },
  { id: 'layout', label: t('Gestaltung') },
] as const;
export type BlockGroup = (typeof BLOCK_GROUPS)[number]['id'];

/** Blöcke, die man einfügen kann, mit Gruppe, Bezeichnung und Erklärung (Reihenfolge der Auswahl, nach Gruppen). */
export const BLOCK_KINDS: { type: BlockKind; group: BlockGroup; label: string; hint: string }[] = [
  { type: 'text', group: 'media', label: t('Text'), hint: t('Formatierter Text mit Bildern') },
  { type: 'image', group: 'media', label: t('Bild'), hint: t('Eigenes Bild hochladen, mit Bildunterschrift') },
  { type: 'album', group: 'media', label: t('Album'), hint: t('Einige Bilder aus einem Album') },
  { type: 'document', group: 'media', label: t('Dokument'), hint: t('Eine Datei aus den Dokumenten zum Herunterladen') },
  { type: 'news', group: 'media', label: t('Neueste Beiträge'), hint: t('Die letzten Neuigkeiten, immer aktuell') },
  { type: 'countdown', group: 'dates', label: t('Countdown'), hint: t('Zählt bis zu einem Datum oder Termin herunter') },
  { type: 'events', group: 'dates', label: t('Nächste Termine'), hint: t('Was als Nächstes ansteht, immer aktuell') },
  { type: 'schedule', group: 'dates', label: t('Ablauf'), hint: t('Uhrzeit und Programmpunkt untereinander') },
  { type: 'contacts', group: 'club', label: t('Ansprechpartner'), hint: t('Wer ein Amt gerade innehat, mit Foto') },
  { type: 'facts', group: 'club', label: t('Zahlen und Fakten'), hint: t('Kurze Kennzahlen nebeneinander') },
  { type: 'sponsors', group: 'club', label: t('Sponsoren'), hint: t('Alle Logos mit Link, in ihrer Reihenfolge') },
  { type: 'poll', group: 'action', label: t('Umfrage'), hint: t('Eine Umfrage zum Mitmachen einbinden') },
  {
    type: 'button',
    group: 'action',
    label: t('Knopf mit Link'),
    hint: t('Führt zu einer Webseite, Mail, Telefonnummer oder Seite der App'),
  },
  { type: 'map', group: 'action', label: t('Karte zur Anfahrt'), hint: t('Ort mit Knopf zur Karten-App') },
  { type: 'notice', group: 'layout', label: t('Hinweis-Kasten'), hint: t('Kurzer Text, farbig hervorgehoben') },
  { type: 'divider', group: 'layout', label: t('Trennlinie'), hint: t('Linie oder Abstand zwischen Blöcken') },
];

let counter = 0;
/** Neue Kennung (wie der Server sie annimmt: Kleinbuchstaben und Ziffern). */
export function newBlockId(): string {
  counter += 1;
  return `n${Date.now().toString(36).slice(-6)}${counter}`;
}

export function newBlock(type: BlockKind, audience: BlockAudience = 'all'): BlockDraft {
  const id = newBlockId();
  if (type === 'countdown') {
    return {
      id,
      type,
      audience,
      title: '',
      source: 'date',
      design: 'card',
      units: null,
      ring: 'each',
      from_date: '',
      from_time: '',
      image: null,
      photo_id: null,
      date: '',
      time: '',
      end_date: '',
      end_time: '',
      running_text: '',
      after: 'text',
      after_text: '',
    };
  }
  if (type === 'button') return { id, type, audience, label: '', url: 'https://', style: 'primary' };
  if (type === 'events' || type === 'news') return { id, type, audience, title: '', count: 3 };
  if (type === 'contacts') return { id, type, audience, title: '', office_ids: [] };
  if (type === 'notice') return { id, type, audience, title: '', text: '', tone: 'info' };
  if (type === 'divider') return { id, type, audience, style: 'line' };
  if (type === 'schedule') return { id, type, audience, title: '', items: [{ time: '', text: '' }] };
  if (type === 'facts') return { id, type, audience, title: '', items: [{ value: '', label: '' }] };
  if (type === 'poll') return { id, type, audience, poll_id: 0 };
  if (type === 'album') return { id, type, audience, album_id: 0, count: 6 };
  if (type === 'document') return { id, type, audience, document_id: 0 };
  if (type === 'sponsors') return { id, type, audience, title: '' };
  if (type === 'map') return { id, type, audience, title: '', place: '' };
  if (type === 'image') return { id, type, audience, image: '', alt: '', caption: '', size: 'full', url: null, width: 0, height: 0 };
  return { id, type: 'text', audience, html: '' };
}

/** Blöcke einer geladenen Seite zum Bearbeiten; ältere Server liefern nur body (ein Textblock). */
export function draftsFrom(blocks: Block[] | undefined, body: string): BlockDraft[] {
  if (!blocks) return body ? [{ id: newBlockId(), type: 'text', audience: 'all', html: body }] : [];
  return blocks.map((b): BlockDraft => {
    if (b.type === 'events') {
      const { events: _e, ...rest } = b;
      return rest;
    }
    if (b.type === 'news') {
      const { news: _n, ...rest } = b;
      return rest;
    }
    if (b.type === 'contacts') {
      const { offices: _o, ...rest } = b;
      return rest;
    }
    if (b.type === 'poll') {
      const { poll, ...rest } = b;
      return { ...rest, poll_title: poll?.title };
    }
    if (b.type === 'album') {
      const { album, ...rest } = b;
      return { ...rest, album_title: album?.title };
    }
    if (b.type === 'document') {
      const { document, ...rest } = b;
      return { ...rest, document_title: document?.title };
    }
    if (b.type === 'sponsors') {
      const { sponsors: _s, ...rest } = b;
      return rest;
    }
    if (b.type !== 'countdown') return b;
    const { starts_at: _s, ends_at: _e, timezone: _z, from_at: _f, ...rest } = b;
    return {
      ...rest,
      time: rest.time ?? '',
      end_date: rest.end_date ?? '',
      end_time: rest.end_time ?? '',
      date: rest.date ?? '',
      from_date: rest.from_date ?? '',
      from_time: rest.from_time ?? '',
    };
  });
}

/** Zum Speichern: leere Uhrzeiten als null, beim Termin ohne eigenes Datum. */
export function blocksInput(drafts: BlockDraft[]): BlockInput[] {
  return drafts.map((b): BlockInput => {
    if (b.type === 'poll') {
      const { poll_title: _t, ...rest } = b;
      return rest;
    }
    if (b.type === 'album') {
      const { album_title: _t, ...rest } = b;
      return rest;
    }
    if (b.type === 'document') {
      const { document_title: _t, ...rest } = b;
      return rest;
    }
    if (b.type === 'image') {
      const { url: _u, width: _w, height: _h, ...rest } = b;
      return rest;
    }
    if (b.type !== 'countdown') return b;
    // image_url nur zur Vorschau im Editor (der Server rechnet sie)
    const { event_title: _t, image_url: _u, ...withFrom } = b;
    const rest = { ...withFrom, from_date: withFrom.from_date || null, from_time: withFrom.from_time || null };
    if (rest.source === 'event') {
      const { date: _d, time: _ti, end_date: _ed, end_time: _et, ...ev } = rest;
      return ev;
    }
    const { event_id: _id, ...own } = rest;
    return { ...own, time: own.time || null, end_date: own.end_date || null, end_time: own.end_time || null };
  });
}

/** Hat der Inhalt etwas zu zeigen (nicht nur leere Textblöcke)? Wie die Prüfung am Schwarzen Brett auf dem Server. */
export function hasContent(drafts: BlockDraft[]): boolean {
  return drafts.some((b) => b.type !== 'text' || /<(img|hr|table)\b/i.test(b.html) || b.html.replace(/<[^>]*>|&nbsp;/g, '').trim() !== '');
}

/** Block an Stelle $from um $by verschieben (−1 nach oben, +1 nach unten). */
export function moveBlock<T>(list: T[], from: number, by: number): T[] {
  const to = from + by;
  if (to < 0 || to >= list.length) return list;
  const next = list.slice();
  const [item] = next.splice(from, 1);
  next.splice(to, 0, item);
  return next;
}
