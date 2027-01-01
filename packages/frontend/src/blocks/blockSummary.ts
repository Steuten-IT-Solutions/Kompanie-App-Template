// Kurze Zeile zu einem eingeklappten Block oder einer eingeklappten Rubrik (ohne React, für Tests).
import type { CountdownDesign, CountdownUnit, PublicEvent } from '../api';
import type { BlockDraft, CountdownDraft } from './blockDrafts';
import { t, tn } from '../i18n';

const day = (iso: string) => iso.split('-').reverse().join('.');
const join = (...parts: (string | null | undefined | false)[]) => parts.filter(Boolean).join(' · ');

/** Was im Block steht, damit man ihn in der Liste wiedererkennt; leer, wenn es nichts zu sagen gibt. */
export function blockSummary(b: BlockDraft): string {
  switch (b.type) {
    case 'text':
      return b.html
        .replace(/<[^>]*>/g, ' ')
        .replace(/&nbsp;/g, ' ')
        .replace(/&lt;/g, '<')
        .replace(/&gt;/g, '>')
        .replace(/&quot;/g, '"')
        .replace(/&#0?39;/g, "'")
        .replace(/&amp;/g, '&')
        .replace(/\s+/g, ' ')
        .trim()
        .slice(0, 120);
    case 'button':
      return join(b.label, b.url);
    case 'image':
      return b.caption || b.alt;
    case 'map':
      return join(b.title, b.place);
    case 'notice':
      return b.title || b.text;
    case 'divider':
      return b.style === 'line' ? t('Linie') : t('Nur Abstand');
    case 'poll':
      return b.poll_title ?? '';
    case 'album':
      return b.album_title ?? '';
    case 'document':
      return b.document_title ?? '';
    case 'schedule':
      return join(b.title, tn('{n} Programmpunkt', '{n} Programmpunkte', b.items.length, { n: b.items.length }));
    case 'countdown':
      return join(b.title || b.event_title, b.source === 'date' && b.date && day(b.date));
    default:
      return b.title;
  }
}

export function countdownGoalSummary(b: CountdownDraft, event?: PublicEvent): string {
  const goal =
    b.source === 'event'
      ? event
        ? `${event.title}, ${day(event.start_date)}`
        : b.event_title
      : b.date && day(b.date) + (b.time ? `, ${b.time}` : '');
  return join(b.title, goal ? t('zählt bis {goal}', { goal }) : b.source === 'event' ? t('Termin wählen') : t('Noch kein Datum'));
}

export function countdownLookSummary(
  b: CountdownDraft,
  designs: { value: CountdownDesign; label: string }[],
  units: Record<CountdownUnit, string>,
): string {
  const design = designs.find((d) => d.value === (b.design ?? 'card'))?.label;
  return join(design, b.units ? b.units.map((u) => units[u]).join(', ') : t('Angaben automatisch'));
}

export function countdownAfterSummary(b: CountdownDraft): string {
  return join(b.running_text, b.after === 'hide' ? t('danach ausgeblendet') : b.after_text);
}
