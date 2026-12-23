// Typen der API (../api.ts): Anwesenheit.
import type { Level } from './app';
import type { ResponseStatus } from './termine';

export type AttendanceStatus = 'present' | 'excused' | 'absent';
export type AttendanceCounts = Record<AttendanceStatus, number>;

export interface AttendanceSummary {
  id: number;
  source: 'calendar' | 'free';
  title: string;
  date: string;
  /** Erste Terminart der Liste (fehlt bei älteren Servern) */
  kind?: string | null;
  /** Alle Terminarten der Liste (fehlt bei älteren Servern, dann nur kind) */
  kinds?: string[];
  /** Termin nach heute: nur „entschuldigt“ möglich */
  upcoming: boolean;
  counts: AttendanceCounts;
}

/** Termin aus dem internen Kalender zur Auswahl (letzte Wochen und alle kommenden, die spätesten zuerst) */
export interface AttendanceEvent {
  key: string;
  title: string;
  date: string;
  start: string;
  end: string;
  all_day: boolean;
  /** Erste Terminart des Termins (fehlt bei älteren Servern) */
  kind?: string | null;
  /** Alle Terminarten des Termins (fehlt bei älteren Servern, dann nur kind) */
  kinds?: string[];
  /** Termin nach heute */
  upcoming: boolean;
  /** Termin heute (Zeitzone der Kompanie) */
  today: boolean;
  list_id: number | null;
}

export interface AttendancePerson {
  id: number;
  name: string;
  role: Level;
  /** Rolle, als die die Person im Zähler zählt */
  group: Level;
  /** Recht „Gehört zur Kompanie“: Punkte und Strafen möglich */
  member: boolean;
  status: AttendanceStatus | null;
  /** Hat für diese Liste schon Punkte */
  booked: boolean;
  /** Zu- oder Absage zum Termin (nur Listen aus dem Kalender, solange es den Termin gibt) */
  response?: ResponseStatus | null;
  response_note?: string;
  /** Vor der Frist getippt, erst danach angekommen (offline vorgemerkt) */
  response_late?: boolean;
  /** Darf bei Terminen zu- und absagen (nur dann lässt sich für die Person etwas eintragen) */
  may_respond?: boolean;
}

export interface AttendanceDetail extends AttendanceSummary {
  event_key: string | null;
  /** null: keine Rückmeldungen (freie Liste, Termin nicht mehr im Kalender); sonst ob man noch zu- und absagen kann */
  responses_open?: boolean | null;
  updated_by_name: string | null;
  updated_at: string;
  people: AttendancePerson[];
  counts_by_group: Record<AttendanceStatus, { group: Level; label: string; count: number }[]>;
  /** Nach dem Speichern: wer jetzt neu die Voraussetzung für die Aufnahme erfüllt (nur für create_users) */
  admissions_new?: { user_id: number; name: string }[];
}

export type AttendanceInput = (
  | { id: number; title?: string; date?: string; kinds?: string[] }
  | { source: 'calendar'; event_key: string }
  | { source: 'free'; title: string; date: string }
) & { entries?: Record<number, AttendanceStatus | null> };

export interface MyAttendance {
  entries: { list_id: number; title: string; date: string; status: AttendanceStatus; updated_by_name: string | null }[];
  counts: AttendanceCounts;
}

/** Anwesenheit einer Person auf ihrer Seite in der Verwaltung (nur mit Bereich und Recht manage_attendance) */
export interface MemberAttendance {
  /** Heute in der Zeitzone der Kompanie (JJJJ-MM-TT); später liegende Einträge sind kommende Termine */
  today: string;
  entries: { list_id: number; title: string; date: string; status: AttendanceStatus }[];
  counts: AttendanceCounts;
}

export interface AttendanceGroup {
  key: Level;
  label: string;
  /** null: eigene Gruppe */
  counts_as: Level | null;
}
