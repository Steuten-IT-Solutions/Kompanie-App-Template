// Typen der API (../api.ts): Termine und Rückmeldungen.
import type { Locale } from '../i18n';
import type { Attachment } from './brett';
import type { DocumentInfo } from './dokumente';

export interface CalendarEvent {
  id: string;
  title: string;
  start: string;
  end: string;
  all_day: boolean;
  location: string;
  description: string;
  /** Nur Quelle „In der App“: Anmeldeschluss (Datum) */
  respond_until?: string | null;
  /** Zu- und Absagen (nur internen Kalender, fehlt bei älteren Servern) */
  responses?: EventResponses;
  /** Erste Terminart, z. B. Versammlung (nur GET /calendar; fehlt bei älteren Servern) */
  kind?: string | null;
  /** Alle Terminarten (fehlt bei älteren Servern, dann nur kind) */
  kinds?: string[];
  /** Nur mit manage_calendar und ohne gesetzte Art: Vorschlag aus dem Titel */
  kind_suggestion?: string | null;
  /** Wie kind_suggestion, alle passenden Arten (fehlt bei älteren Servern) */
  kind_suggestions?: string[];
  /** Fehlt (ganz oder teilweise) in der Sprache der App; dann deutsch (nur Termine aus der App) */
  untranslated?: 'all' | 'some';
  /** In Google Kalender angehängte Dateien (nur Quelle Google; fehlt ohne Anhänge und bei älteren Servern) */
  attachments?: EventAttachment[];
}

/** Anhang eines Termins aus Google Kalender (Datei in Google Drive) */
export interface EventAttachment {
  title: string;
  /** MIME-Typ laut Google, z. B. application/pdf; leer, wenn unbekannt */
  mime: string;
  /** Über die App öffnen (Server holt die Datei aus Drive); null: nur über Google (drive_url) */
  url: string | null;
  /** Adresse der Datei bei Google (braucht dort eine Freigabe); leer, wenn Google keine nennt; null bei Dateien der App */
  drive_url: string | null;
  /** Nur Dateien an Terminen der App: Größe in Bytes */
  size?: number;
}

export type ResponseStatus = 'yes' | 'no';
/** Eigener Stand: wait = zugesagt, aber auf der Warteliste (Plätze begrenzt, Issue #573) */
export type ResponseState = ResponseStatus | 'wait';

/** Zu- und Absagen bei einem Termin des internen Kalenders */
export interface EventResponses {
  /** Stabile Kennung des Termins für Zu- und Absagen (bleibt bei iCal beim Verschieben); fehlt bei älteren Servern */
  key?: string;
  mine: ResponseState | null;
  note: string;
  yes: number;
  no: number;
  /** ISO 8601: bis dahin änderbar */
  until: string;
  open: boolean;
  can_respond: boolean;
  /** Sieht die Namen (view_responses) */
  can_list: boolean;
  // Begleitung und Plätze (Issue #573); fehlen bei älteren Servern
  /** Eigene Begleitpersonen (bei Zusage oder auf der Warteliste) */
  guests?: number;
  /** Begleitpersonen aller Zusagen */
  yes_guests?: number;
  /** Begleitung bei diesem Termin erlaubt */
  guests_allowed?: boolean;
  /** Höchstzahl der Plätze; null = unbegrenzt */
  capacity?: number | null;
  /** Belegte Plätze: Zusagen plus Begleitung */
  taken?: number;
  /** Personen auf der Warteliste */
  waiting?: number;
  /** Eigener Platz auf der Warteliste (mine = wait) */
  position?: number | null;
}

export interface EventResponsePerson {
  id: number;
  name: string;
  note: string;
  /** Vor der Frist getippt, erst danach angekommen (offline vorgemerkt); fehlt bei älteren Servern */
  late?: boolean;
  /** Begleitpersonen (Issue #573); fehlt bei älteren Servern */
  guests?: number;
}

export interface EventResponseOverview {
  event: CalendarEvent;
  yes: EventResponsePerson[];
  no: EventResponsePerson[];
  /** Warteliste in ihrer Reihenfolge (Issue #573); fehlt bei älteren Servern */
  waiting?: EventResponsePerson[];
  none: { id: number; name: string }[];
}

export interface PublicEvent extends Omit<CalendarEvent, 'id'> {
  id: number;
  start_date: string;
  start_time: string | null;
  end_date: string | null;
  end_time: string | null;
  url: string;
  /** Nur Termine des internen Kalenders: Anmeldeschluss */
  respond_until?: string | null;
  /** Nur zum Bearbeiten (deutsche Fassung): Fassungen je weitere Sprache, leer = deutsch */
  translations?: Partial<Record<Locale, EventTranslation>>;
  /** Dateien am Termin (hochgeladen in der App); sieht jeder, der den Termin sieht */
  files?: Attachment[];
  /** Verknüpfte Dokumente aus „Dokumente“; sieht jeder, der den Termin sieht */
  documents?: DocumentInfo[];
}

/** Fassung eines Termins in einer weiteren Sprache (Plan „Mehrsprachigkeit“, PR 9d) */
export interface EventTranslation {
  title: string;
  location: string;
  description: string;
}

export interface EventInput {
  title: string;
  start_date: string;
  start_time: string;
  end_date: string;
  end_time: string;
  location: string;
  description: string;
  url: string;
  /** Nur Termine des internen Kalenders: Anmeldeschluss YYYY-MM-DD oder leer */
  respond_until?: string;
  /** Fassungen je weitere Sprache; nur die genannten Sprachen ändern sich, leere Felder = deutsch */
  translations?: Partial<Record<Locale, Partial<EventTranslation>>>;
  /** Kennungen aller Dateien danach (eigene Entwürfe aus uploadAttachment oder schon angehängte); fehlt: bleiben */
  attachments?: string[];
  /** IDs aller verknüpften Dokumente danach, in dieser Reihenfolge; fehlt: bleiben */
  documents?: number[];
}

/** Persönliche Adresse des Kalender-Abos (Issue #571) */
export interface CalendarFeed {
  /** https-Adresse zum Kopieren (Outlook im Web, Google „Per URL“) */
  url: string;
  /** Dieselbe Adresse mit webcal:// (öffnet Apple Kalender bzw. Outlook mit der Frage nach dem Abo) */
  webcal: string;
  /** Google Kalender mit der Adresse vorausgefüllt */
  google: string;
}
