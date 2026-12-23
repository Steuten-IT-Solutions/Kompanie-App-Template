// Typen der API (../api.ts): Arbeitsdienste.

/** Stand einer Person nach einem Arbeitsdienst */
export type WorkDutyStatus = 'present' | 'excused' | 'absent';

/** Eine Person auf einem Arbeitsdienst; status und Absage nur mit view_work_duties */
export interface WorkDutyPerson {
  user_id: number;
  name: string;
  /** assigned: eingeteilt, signup: selbst gemeldet */
  source: 'assigned' | 'signup';
  mine: boolean;
  status?: WorkDutyStatus | null;
  cancelled?: boolean;
  cancel_note?: string | null;
  cancelled_at?: string | null;
  /** Nur mit view_work_duties: aus diesem Dienst schon Punkte bzw. eine Strafe gebucht (ohne stornierte) */
  points_booked?: boolean;
  penalty_booked?: boolean;
}

/** Ein Arbeitsdienst aus Sicht der angemeldeten Person (Zeiten in der Zeitzone der Kompanie) */
export interface WorkDuty {
  id: number;
  title: string;
  description: string;
  /** JJJJ-MM-TT */
  date: string;
  /** HH:MM oder null */
  start_time: string | null;
  end_time: string | null;
  location: string;
  /** Benötigte Personen; null = beliebig viele */
  needed: number | null;
  self_signup: boolean;
  /** Verknüpfter Termin des internen Kalenders (Titel als Momentaufnahme) */
  event_key: string | null;
  event_title: string | null;
  past: boolean;
  started: boolean;
  /** Wie viele auf dem Dienst stehen, ohne Abgesagte */
  count: number;
  /** Freie Plätze; null = beliebig viele */
  free: number | null;
  people: WorkDutyPerson[];
  /** Die eigene Teilnahme oder null */
  mine: { source: 'assigned' | 'signup'; cancelled: boolean; cancel_note: string | null } | null;
  can_signup: boolean;
  can_withdraw: boolean;
  can_cancel: boolean;
  /** Bis wann sich selbst Gemeldete austragen können (ISO 8601) */
  withdraw_until: string | null;
  /** Nur mit view_work_duties: wie viele abgesagt haben und wessen Stand noch offen ist */
  cancelled?: number;
  open?: number;
  /** Nur mit view_work_duties: Punkte fürs Erscheinen und Strafe fürs Fehlen (Cent); null = keine */
  points?: number | null;
  penalty_cents?: number | null;
  /** Nur mit view_work_duties: wie viele noch Punkte („erschienen“) bzw. eine Strafe („fehlt“) bekämen */
  to_book?: { points: number; penalties: number };
  /** Nur mit manage_work_duties (einzelner Dienst): wer eingeteilt werden kann */
  candidates?: { id: number; name: string }[];
}

/** Felder zum Anlegen und Ändern eines Arbeitsdienstes */
export interface WorkDutyInput {
  title: string;
  description: string;
  date: string;
  start_time: string | null;
  end_time: string | null;
  location: string;
  needed: number | null;
  self_signup: boolean;
  event_key: string | null;
  /** Punkte fürs Erscheinen; null = keine */
  points: number | null;
  /** Strafe fürs Fehlen in Cent; null = keine */
  penalty_cents: number | null;
}

/** Termin des internen Kalenders zum Verknüpfen mit einem Arbeitsdienst */
export interface WorkDutyEvent {
  key: string;
  title: string;
  date: string;
  start_time: string | null;
  end_time: string | null;
  location: string;
}
