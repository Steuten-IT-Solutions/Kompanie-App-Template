import { Fragment, useEffect, useState, type ReactNode } from 'react';
import type { CountdownBlock } from '../api';
import { chosenParts, countdownPhase, nextChange, remaining, unitLabel, type CountdownPart } from './countdown';
import { BlockIcon } from './blockIcons';
import { localeTag, t } from '../i18n';

/** Datum (und Uhrzeit) des Beginns in Ortszeit des Geräts, z. B. „Sa., 12. Juni 2027, 14:00 Uhr“. */
function formatStart(iso: string, withTime: boolean): string {
  const d = new Date(iso);
  const date = d.toLocaleDateString(localeTag(), { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' });
  return withTime
    ? t('{date}, {time} Uhr', { date, time: d.toLocaleTimeString(localeTag(), { hour: '2-digit', minute: '2-digit' }) })
    : date;
}

/** Aktuelle Zeit, neu gesetzt, wenn sich die Anzeige ändert, und nur solange die Seite sichtbar ist. */
function useNow(startsAt: string | null, endsAt: string | null, timeZone?: string): number {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    let timer: ReturnType<typeof setTimeout> | undefined;
    const schedule = () => {
      clearTimeout(timer);
      if (document.visibilityState === 'hidden') return;
      const t = Date.now();
      setNow(t);
      const wait = nextChange(t, startsAt, endsAt, timeZone);
      if (wait !== null) timer = setTimeout(schedule, wait + 20);
    };
    schedule();
    document.addEventListener('visibilitychange', schedule);
    return () => {
      clearTimeout(timer);
      document.removeEventListener('visibilitychange', schedule);
    };
  }, [startsAt, endsAt, timeZone]);
  return now;
}

/** Übersetzter Text mit Platzhaltern ({name}), an deren Stelle Elemente stehen (fett gesetzte Zahlen, Titel). */
function withSlots(text: string, slots: Record<string, ReactNode>): ReactNode[] {
  return text.split(/\{(\w+)\}/).map((piece, i) => (i % 2 === 1 ? <Fragment key={i}>{slots[piece] ?? `{${piece}}`}</Fragment> : piece));
}

/** Angaben als Aufzählung („1 Tag, 2 Stunden und 5 Minuten“), jede Angabe fett. */
function PartsList({ parts }: { parts: CountdownPart[] }) {
  const items = parts.map((p, i) => <b key={i}>{`${p.value} ${unitLabel(p.value, p.unit)}`}</b>);
  if (items.length < 2) return <>{items}</>;
  const first = items.slice(0, -1).flatMap((item, i) => (i === 0 ? [item] : [', ', item]));
  return <>{withSlots(t('{first} und {last}'), { first: <>{first}</>, last: items[items.length - 1] })}</>;
}

/**
 * Countdown-Block: zählt bis zum Beginn (nach Kalender in der Zeitzone der Installation), zeigt danach bis zum Ende den
 * Text „läuft“ und danach den Text für die Zeit danach oder nichts (after hide).
 *
 * Angaben: automatisch immer zwei passende oder die gewählten (units), Nullen ausgeblendet (chosenParts).
 * Aussehen (design): card und boxes zeigen große Zahlen nebeneinander (boxes je in einem Kasten), sheet ein
 * Kalenderblatt mit der größten Angabe und Titel daneben, line einen Satz („Noch 3 Tage und 5 Stunden bis …“).
 */
export default function Countdown({ block }: { block: CountdownBlock }) {
  const now = useNow(block.starts_at, block.ends_at, block.timezone);
  const phase = countdownPhase(now, block.starts_at, block.ends_at);
  const design = block.design ?? 'card';
  const title = block.title || block.event_title || '';
  const text = phase === 'running' ? block.running_text || title : block.after === 'hide' ? '' : block.after_text;
  if (phase !== 'before' && !text) return null;
  const start = block.starts_at ? new Date(block.starts_at) : null;
  const withTime = block.source === 'event' ? !!start && (start.getHours() !== 0 || start.getMinutes() !== 0) : !!block.time;
  const className = `block-countdown block-countdown-${design}`;
  if (phase !== 'before' || !block.starts_at) {
    return (
      <section className={className} aria-label={title || t('Countdown')}>
        {title && design !== 'line' && <h3 className="block-countdown-title">{title}</h3>}
        <p className="block-countdown-text">{text}</p>
      </section>
    );
  }
  const parts = chosenParts(remaining(now, block.starts_at, block.timezone), block.units);
  const when = <p className="block-countdown-when muted small">{formatStart(block.starts_at, withTime)}</p>;
  if (design === 'line') {
    return (
      <section className={className} aria-label={title || t('Countdown')}>
        <span className="block-countdown-icon" aria-hidden="true">
          <BlockIcon type="countdown" />
        </span>
        <div>
          <p className="block-countdown-sentence" role="timer" aria-live="off">
            {withSlots(title ? t('Noch {time} bis {title}') : t('Noch {time}'), {
              time: <PartsList parts={parts} />,
              title: <strong>{title}</strong>,
            })}
          </p>
          {when}
        </div>
      </section>
    );
  }
  if (design === 'sheet') {
    const [first, ...others] = parts;
    return (
      <section className={className} aria-label={title || t('Countdown')}>
        <div className="block-countdown-leaf" role="timer" aria-live="off">
          <span className="block-countdown-sheet-head">{t('noch')}</span>
          {first && (
            <>
              <span className="block-countdown-value">{first.value}</span>
              <span className="block-countdown-unit">{unitLabel(first.value, first.unit)}</span>
            </>
          )}
          {others.length > 0 && (
            <span className="block-countdown-sheet-more">
              {t('und {time}', { time: others.map((p) => `${p.value} ${unitLabel(p.value, p.unit)}`).join(', ') })}
            </span>
          )}
        </div>
        <div className="block-countdown-side">
          {title && <h3 className="block-countdown-title">{title}</h3>}
          {when}
        </div>
      </section>
    );
  }
  return (
    <section className={className} aria-label={title || t('Countdown')}>
      {title && <h3 className="block-countdown-title">{title}</h3>}
      <div className="block-countdown-parts" role="timer" aria-live="off">
        {parts.map((p) => (
          <span key={p.unit} className="block-countdown-part">
            <span className="block-countdown-value">{p.value}</span>
            <span className="block-countdown-unit">{unitLabel(p.value, p.unit)}</span>
          </span>
        ))}
      </div>
      {when}
    </section>
  );
}
