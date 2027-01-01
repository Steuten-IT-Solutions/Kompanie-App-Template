// Countdown-Block: Phase, angezeigte Angaben und nächster Zeitpunkt zum Neuzeichnen (ohne React, für Tests).

import { tn } from '../i18n';
import type { CountdownUnit } from '../api';

export type CountdownPhase = 'before' | 'running' | 'after';
export type { CountdownUnit };
export interface CountdownPart {
  value: number;
  unit: CountdownUnit;
}

const HOUR = 3_600_000;
const DAY = 24 * HOUR;

/** before: zählt noch; running: zwischen Beginn und Ende; after: vorbei (ohne Beginn ebenfalls). */
export function countdownPhase(now: number, startsAt: string | null, endsAt: string | null): CountdownPhase {
  const start = startsAt ? Date.parse(startsAt) : NaN;
  if (Number.isNaN(start)) return 'after';
  if (now < start) return 'before';
  const end = endsAt ? Date.parse(endsAt) : NaN;
  return !Number.isNaN(end) && now < end ? 'running' : 'after';
}

/**
 * Immer zwei Angaben: ab 24 Stunden Tage und Stunden, darunter Stunden und Minuten, unter einer Stunde Minuten und
 * Sekunden. Angebrochene Sekunden zählen voll, damit die Anzeige genau zum Beginn auf null springt.
 */
export function countdownParts(ms: number): [CountdownPart, CountdownPart] {
  const total = Math.max(0, Math.ceil(ms / 1000));
  if (total >= 86_400) {
    return [
      { value: Math.floor(total / 86_400), unit: 'day' },
      { value: Math.floor((total % 86_400) / 3600), unit: 'hour' },
    ];
  }
  if (total >= 3600) {
    return [
      { value: Math.floor(total / 3600), unit: 'hour' },
      { value: Math.floor((total % 3600) / 60), unit: 'minute' },
    ];
  }
  return [
    { value: Math.floor(total / 60), unit: 'minute' },
    { value: total % 60, unit: 'second' },
  ];
}

/** Alle Angaben in fester Reihenfolge, größte zuerst, mit ihrer Länge in Sekunden. */
export const COUNTDOWN_UNITS: readonly CountdownUnit[] = ['day', 'hour', 'minute', 'second'];
const SECONDS: Record<CountdownUnit, number> = { day: 86_400, hour: 3600, minute: 60, second: 1 };

/**
 * Angaben für einen Countdown mit selbst gewählten Einheiten ($units, null: automatisch wie countdownParts).
 * - Die größte gewählte Einheit nimmt alles darüber auf (nur Stunden und Minuten: 195 Tage = 4.703 Stunden).
 * - Kleinere, nicht gewählte Einheiten fallen weg (abgerundet).
 * - Jede Angabe, die gerade null ist, wird ausgeblendet, auch in der Mitte („3 Tage 5 Minuten“).
 * - Wären alle gewählten Angaben null, obwohl noch Zeit bleibt (z. B. nur Tage, noch 5 Stunden): automatisch.
 */
export function chosenParts(ms: number, units?: readonly CountdownUnit[] | null): CountdownPart[] {
  const chosen = COUNTDOWN_UNITS.filter((u) => units?.includes(u));
  if (chosen.length === 0) return countdownParts(ms);
  let rest = Math.max(0, Math.ceil(ms / 1000));
  const parts: CountdownPart[] = [];
  for (const unit of chosen) {
    const value = Math.floor(rest / SECONDS[unit]);
    rest -= value * SECONDS[unit];
    if (value > 0) parts.push({ value, unit });
  }
  return parts.length > 0 || ms <= 0 ? parts : countdownParts(ms);
}

/**
 * Füllung der Kreise (0 bis 1) zu den angezeigten Angaben $parts bei $ms Restzeit:
 * - Die größte Angabe (und bei einem Kreis für alles der eine Kreis) leert sich vom Startzeitpunkt bis zum Ziel:
 *   Restzeit geteilt durch die ganze Zeit von $fromMs bis $startMs. Ohne gültigen Startzeitpunkt: voll.
 * - Jede kleinere Angabe füllt ihren Kreis anteilig zur nächstgrößeren Einheit (Stunden von 24, Minuten von 60, …).
 */
export function ringFill(parts: CountdownPart[], ms: number, fromMs: number, startMs: number): { total: number; parts: number[] } {
  const span = startMs - fromMs;
  const total = span > 0 && Number.isFinite(span) ? Math.min(1, Math.max(0, ms / span)) : 1;
  const parent: Record<CountdownUnit, number> = { day: 1, hour: 24, minute: 60, second: 60 };
  return { total, parts: parts.map((p, i) => (i === 0 ? total : Math.min(1, p.value / parent[p.unit]))) };
}

const LABELS: Record<CountdownUnit, (value: number) => string> = {
  day: (n) => tn('Tag', 'Tage', n),
  hour: (n) => tn('Stunde', 'Stunden', n),
  minute: (n) => tn('Minute', 'Minuten', n),
  second: (n) => tn('Sekunde', 'Sekunden', n),
};

/** Einheit in Einzahl oder Mehrzahl („1 Tag“, „0 Tage“, „2 Tage“). */
export function unitLabel(value: number, unit: CountdownUnit): string {
  return LABELS[unit](value);
}

/**
 * Millisekunden bis zur nächsten Änderung der Anzeige bei $ms Restzeit: unter einer Stunde je Sekunde, sonst je Minute
 * (höchstens bis zur Grenze einer Stunde, ab der Sekunden gezeigt werden). Mit gewählten Sekunden ($units) immer je Sekunde.
 */
export function nextTick(ms: number, units?: CountdownUnit[] | null): number {
  if (ms <= 0) return 1000;
  // Gewählte Sekunden ändern sich immer jede Sekunde, nicht erst in der letzten Stunde
  if (ms <= HOUR || units?.includes('second')) return ((ms - 1) % 1000) + 1;
  return Math.min(((ms - 1) % 60_000) + 1, ms - HOUR);
}

const formatters = new Map<string, Intl.DateTimeFormat | null>();

/** Formatierer für die Zeitzone $timeZone; null, wenn das Gerät sie nicht kennt. */
function formatter(timeZone: string): Intl.DateTimeFormat | null {
  if (!formatters.has(timeZone)) {
    let f: Intl.DateTimeFormat | null = null;
    try {
      f = new Intl.DateTimeFormat('en-US', {
        timeZone,
        hourCycle: 'h23',
        year: 'numeric',
        month: 'numeric',
        day: 'numeric',
        hour: 'numeric',
        minute: 'numeric',
        second: 'numeric',
      });
    } catch {
      f = null;
    }
    formatters.set(timeZone, f);
  }
  return formatters.get(timeZone) ?? null;
}

/**
 * Abstand der Ortszeit (Wanduhr) zu UTC in Millisekunden zum Zeitpunkt $t, in der Zeitzone $timeZone (ohne oder
 * unbekannt: Zeitzone des Geräts).
 */
export function utcOffset(t: number, timeZone?: string): number {
  const f = timeZone ? formatter(timeZone) : null;
  if (!f) return -new Date(t).getTimezoneOffset() * 60_000;
  const p: Record<string, number> = {};
  for (const part of f.formatToParts(new Date(t))) {
    if (part.type !== 'literal') p[part.type] = Number(part.value);
  }
  const wall = Date.UTC(p.year, p.month - 1, p.day, p.hour % 24, p.minute, p.second);
  return wall - Math.floor(t / 1000) * 1000;
}

/**
 * Restzeit bis $startsAt nach Kalender (Wanduhr) in der Zeitzone $timeZone: Liegt eine Zeitumstellung dazwischen,
 * zählt die verschobene Stunde nicht (z. B. von 21:47 Uhr Winterzeit bis 0:00 Uhr Sommerzeit: 2 Std 13 Min, nicht die
 * tatsächlich vergehenden 1 Std 13 Min). Zum Beginn ist sie genau 0. Nur für den Sonderfall, dass der Beginn in der
 * doppelten Stunde bei der Umstellung auf Winterzeit liegt und die Wanduhr ihn schon überholt hat: tatsächliche Restzeit.
 */
export function remaining(now: number, startsAt: string, timeZone?: string): number {
  const start = Date.parse(startsAt);
  const real = start - now;
  const wall = real + utcOffset(start, timeZone) - utcOffset(now, timeZone);
  return wall > 0 || real <= 0 ? wall : real;
}

/** Wartezeit bis zum nächsten Phasenwechsel (laufend: bis zum Ende), gedeckelt, damit Timer nicht überlaufen. */
export function nextChange(
  now: number,
  startsAt: string | null,
  endsAt: string | null,
  timeZone?: string,
  units?: CountdownUnit[] | null,
): number | null {
  const phase = countdownPhase(now, startsAt, endsAt);
  if (phase === 'before') return nextTick(remaining(now, startsAt as string, timeZone), units);
  if (phase === 'running') return Math.min(Date.parse(endsAt as string) - now, DAY);
  return null;
}

/** Zeitpunkt in Ortszeit für Vorschau und Eingabe: Datum JJJJ-MM-TT, Uhrzeit HH:MM (ohne: 0:00 Uhr). */
export function localIso(date: string, time?: string | null): string | null {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) return null;
  const d = new Date(`${date}T${time && /^\d{2}:\d{2}$/.test(time) ? time : '00:00'}:00`);
  return Number.isNaN(d.getTime()) ? null : d.toISOString();
}

/**
 * Beginn und Ende eines frei eingegebenen Countdowns wie auf dem Server (CountdownBlock), aber in der Zeitzone des
 * Geräts (für die Vorschau beim Bearbeiten).
 */
export function previewRange(b: { date?: string; time?: string | null; end_date?: string | null; end_time?: string | null }): {
  starts_at: string | null;
  ends_at: string | null;
} {
  const starts_at = b.date ? localIso(b.date, b.time) : null;
  let ends_at: string | null = null;
  if (b.end_date && !b.end_time) {
    // Nur ein Enddatum: bis zum Ende dieses Tages (0:00 Uhr des Folgetags, auch bei Zeitumstellung)
    ends_at = localIso(nextDay(b.end_date));
  } else if (b.end_time && b.date) {
    ends_at = localIso(b.end_date || b.date, b.end_time);
  }
  return { starts_at, ends_at };
}

/** Folgetag eines Datums JJJJ-MM-TT (Kalenderrechnung ohne Zeitzone). */
export function nextDay(date: string): string {
  const d = new Date(`${date}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() + 1);
  return d.toISOString().slice(0, 10);
}

/**
 * Beginn und Ende eines Termins für die Vorschau beim Bearbeiten. Ganztägige Termine haben nur ein Datum: Sie gelten wie
 * auf dem Server ab 0:00 Uhr Ortszeit (new Date('JJJJ-MM-TT') wäre 0:00 Uhr UTC, im Sommer also 2:00 Uhr).
 */
export function eventRange(e: { start: string; end: string }): { starts_at: string | null; ends_at: string | null } {
  const iso = (v: string) => (/^\d{4}-\d{2}-\d{2}$/.test(v) ? localIso(v) : new Date(v).toISOString());
  return { starts_at: iso(e.start), ends_at: e.end && e.end !== e.start ? iso(e.end) : null };
}
