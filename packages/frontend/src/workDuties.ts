import type { WorkDuty, WorkDutyStatus } from './api';
import { formatWeekdayDateYear, parseLocalDate } from './format';
import { t, tn } from './i18n';

/**
 * Gemeinsames für die Arbeitsdienste (Intern → Arbeitsdienste und Verwaltung → Arbeitsdienste): wann ein Dienst ist und
 * wie viele Plätze frei sind, als Text. Datum und Uhrzeit kommen in der Zeitzone der Kompanie vom Server.
 */

/** „Sa., 7. März, 09:00–13:00 Uhr“ (in einem anderen Jahr mit Jahreszahl; ohne Uhrzeit nur das Datum) */
export function dutyWhen(d: Pick<WorkDuty, 'date' | 'start_time' | 'end_time'>): string {
  const day = formatWeekdayDateYear(parseLocalDate(d.date));
  if (!d.start_time) return day;
  const time = d.end_time ? `${d.start_time}–${d.end_time}` : d.start_time;
  return t('{day}, {time} Uhr', { day, time });
}

/** „2 von 4 Plätzen belegt“ bzw. ohne Begrenzung „3 eingetragen“ */
export function dutyPlaces(d: Pick<WorkDuty, 'needed' | 'count'>): string {
  if (d.needed === null) return tn('{count} eingetragen', '{count} eingetragen', d.count);
  return tn('{count} von {needed} Platz belegt', '{count} von {needed} Plätzen belegt', d.needed, { count: d.count, needed: d.needed });
}

/** Bezeichnung des Stands nach dem Dienst */
export function statusLabel(s: WorkDutyStatus): string {
  return s === 'present' ? t('erschienen') : s === 'excused' ? t('entschuldigt') : t('fehlt');
}
