import { Fragment, useEffect, useState, type ReactNode } from 'react';
import type { CountdownBlock, CountdownUnit } from '../api';
import { chosenParts, countdownPhase, nextChange, remaining, ringFill, unitLabel, type CountdownPart } from './countdown';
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
function useNow(startsAt: string | null, endsAt: string | null, timeZone?: string, units?: CountdownUnit[] | null): number {
  const [now, setNow] = useState(() => Date.now());
  // Als Text, damit eine neue, gleiche Liste (Editor-Vorschau) den Zeitgeber nicht neu startet
  const unitsKey = units?.join(',') ?? '';
  useEffect(() => {
    let timer: ReturnType<typeof setTimeout> | undefined;
    const schedule = () => {
      clearTimeout(timer);
      if (document.visibilityState === 'hidden') return;
      const t = Date.now();
      setNow(t);
      const wait = nextChange(t, startsAt, endsAt, timeZone, unitsKey ? (unitsKey.split(',') as CountdownUnit[]) : null);
      if (wait !== null) timer = setTimeout(schedule, wait + 20);
    };
    schedule();
    document.addEventListener('visibilitychange', schedule);
    return () => {
      clearTimeout(timer);
      document.removeEventListener('visibilitychange', schedule);
    };
  }, [startsAt, endsAt, timeZone, unitsKey]);
  return now;
}

/** Übersetzter Text mit Platzhaltern ({name}), an deren Stelle Elemente stehen (fett gesetzte Zahlen, Titel). */
function withSlots(text: string, slots: Record<string, ReactNode>): ReactNode[] {
  return text.split(/\{(\w+)\}/).map((piece, i) => (i % 2 === 1 ? <Fragment key={i}>{slots[piece] ?? `{${piece}}`}</Fragment> : piece));
}

/** Angaben als Aufzählung („1 Tag, 2 Stunden und 5 Minuten“), jede Angabe fett. */
function PartsList({ parts }: { parts: CountdownPart[] }) {
  const items = parts.map((p) => <b key={`${p.unit}-${p.value}`}>{`${p.value} ${unitLabel(p.value, p.unit)}`}</b>);
  if (items.length < 2) return <>{items}</>;
  const first = items.slice(0, -1).flatMap((item, i) => (i === 0 ? [item] : [', ', item]));
  return <>{withSlots(t('{first} und {last}'), { first: <>{first}</>, last: items[items.length - 1] })}</>;
}

/** Kreis, der zu $fill (0 bis 1) gefüllt ist, von oben im Uhrzeigersinn. */
function Ring({ fill }: { fill: number }) {
  const r = 44;
  const length = 2 * Math.PI * r;
  return (
    <svg className="block-countdown-ring-svg" viewBox="0 0 100 100" aria-hidden="true">
      <circle className="block-countdown-ring-track" cx="50" cy="50" r={r} />
      <circle
        className="block-countdown-ring-fill"
        cx="50"
        cy="50"
        r={r}
        strokeDasharray={length}
        strokeDashoffset={length * (1 - fill)}
        transform="rotate(-90 50 50)"
      />
    </svg>
  );
}

/**
 * Countdown-Block: zählt bis zum Beginn (nach Kalender in der Zeitzone der Installation), zeigt danach bis zum Ende den
 * Text „läuft“ und danach den Text für die Zeit danach oder nichts (after hide).
 *
 * Angaben: automatisch immer zwei passende oder die gewählten (units), Nullen ausgeblendet (chosenParts).
 * Aussehen (design): card und boxes zeigen große Zahlen nebeneinander (boxes je in einem Kasten), sheet ein
 * Kalenderblatt mit der größten Angabe und Titel daneben, line einen Satz („Noch 3 Tage und 5 Stunden bis …“), flip
 * jede Ziffer auf einem Fallblatt, rings je Angabe einen Kreis (oder ring one einen Kreis für alles), der sich bis zum
 * Ziel leert, banner die Zahlen in Weiß auf einem Foto (image_url, ohne Foto oder ohne Recht darauf auf der
 * Hauptfarbe). Ändert sich eine Zahl, läuft sie mit einer kurzen Bewegung herein (CSS, nicht bei „Bewegung reduzieren“).
 */
export default function Countdown({ block }: { block: CountdownBlock }) {
  const now = useNow(block.starts_at, block.ends_at, block.timezone, block.units);
  const phase = countdownPhase(now, block.starts_at, block.ends_at);
  const design = block.design ?? 'card';
  const title = block.title || block.event_title || '';
  const text = phase === 'running' ? block.running_text || title : block.after === 'hide' ? '' : block.after_text;
  if (phase !== 'before' && !text) return null;
  const start = block.starts_at ? new Date(block.starts_at) : null;
  const withTime = block.source === 'event' ? !!start && (start.getHours() !== 0 || start.getMinutes() !== 0) : !!block.time;
  // Banner: Foto als Bild hinter dem Inhalt (dekorativ, alt leer); der Schleier darüber kommt aus dem CSS
  const photo = design === 'banner' && block.image_url ? block.image_url : null;
  const className = `block-countdown block-countdown-${design}${photo ? ' has-photo' : ''}`;
  const backdrop = photo && <img className="block-countdown-photo" src={photo} alt="" loading="lazy" decoding="async" />;
  if (phase !== 'before' || !block.starts_at) {
    return (
      <section className={className} aria-label={title || t('Countdown')}>
        {backdrop}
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
  if (design === 'flip') {
    return (
      <section className={className} aria-label={title || t('Countdown')}>
        {title && <h3 className="block-countdown-title">{title}</h3>}
        <div className="block-countdown-parts" role="timer" aria-live="off">
          {parts.map((p) => (
            <span key={p.unit} className="block-countdown-part">
              <span className="visually-hidden">{p.value}</span>
              <span className="block-countdown-digits" aria-hidden="true">
                {/* Je Ziffer ein Fallblatt; key mit Ziffer: Ändert sie sich, klappt das Blatt neu herunter */}
                {[...String(p.value).padStart(2, '0')].map((digit, i, all) => (
                  <span key={`${all.length - i}-${digit}`} className="block-countdown-digit">
                    {digit}
                  </span>
                ))}
              </span>
              <span className="block-countdown-unit">{unitLabel(p.value, p.unit)}</span>
            </span>
          ))}
        </div>
        {when}
      </section>
    );
  }
  if (design === 'rings') {
    const ms = remaining(now, block.starts_at, block.timezone);
    const fill = ringFill(parts, ms, block.from_at ? Date.parse(block.from_at) : NaN, Date.parse(block.starts_at));
    return (
      <section className={className} aria-label={title || t('Countdown')}>
        {title && <h3 className="block-countdown-title">{title}</h3>}
        {block.ring === 'one' ? (
          <div className="block-countdown-ring block-countdown-ring-one" role="timer" aria-live="off">
            <Ring fill={fill.total} />
            <span className="block-countdown-ring-center">
              {parts.map((p) => (
                <span key={p.unit} className="block-countdown-ring-line">
                  <span key={p.value} className="block-countdown-value">
                    {p.value}
                  </span>{' '}
                  <span className="block-countdown-unit">{unitLabel(p.value, p.unit)}</span>
                </span>
              ))}
            </span>
          </div>
        ) : (
          <div className="block-countdown-parts" role="timer" aria-live="off">
            {parts.map((p, i) => (
              <span key={p.unit} className="block-countdown-part block-countdown-ring">
                <Ring fill={fill.parts[i]} />
                <span className="block-countdown-ring-center">
                  <span key={p.value} className="block-countdown-value">
                    {p.value}
                  </span>
                  <span className="block-countdown-unit">{unitLabel(p.value, p.unit)}</span>
                </span>
              </span>
            ))}
          </div>
        )}
        {when}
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
              <span key={first.value} className="block-countdown-value">
                {first.value}
              </span>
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
      {backdrop}
      {title && <h3 className="block-countdown-title">{title}</h3>}
      <div className="block-countdown-parts" role="timer" aria-live="off">
        {parts.map((p) => (
          <span key={p.unit} className="block-countdown-part">
            {/* key mit Wert: Ändert sich die Zahl, kommt sie neu und läuft mit der Bewegung herein */}
            <span key={p.value} className="block-countdown-value">
              {p.value}
            </span>
            <span className="block-countdown-unit">{unitLabel(p.value, p.unit)}</span>
          </span>
        ))}
      </div>
      {when}
    </section>
  );
}
