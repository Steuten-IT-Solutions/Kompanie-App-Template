// Typen der API (../api.ts): Passive.
import type { Address } from '../address';

/**
 * Ein Passiver (Bereich passive): eigener Eintrag ohne Konto. Adresse, Telefon, E-Mail und Geburtsdatum nur mit
 * view_personal (in der Verwaltung) bzw. für den eigenen Betreuer (Meins → Meine Passiven); sonst fehlen sie.
 */
export interface PassiveMember {
  id: number;
  first_name: string;
  last_name: string;
  name: string;
  caretaker: { id: number; name: string } | null;
  address?: Address | null;
  phone?: string;
  email?: string;
  /** JJJJ-MM-TT oder null */
  birth_date?: string | null;
  /** Eintritt als freier Text (z. B. „2023“ oder „vor 2014“); fehlt bei älteren Servern */
  joined?: string;
  /** Bemerkung; fehlt bei älteren Servern */
  note?: string;
  /** Gezahlte Beiträge, neuestes Jahr zuerst; fehlt bei älteren Servern */
  payments?: PassivePayment[];
}

/** Zahlung des Beitrags eines Passiven für ein Jahr (je Jahr höchstens eine) */
export interface PassivePayment {
  id: number;
  year: number;
  amount_cents: number;
  /** JJJJ-MM-TT */
  paid_on: string;
  /** Bezeichnung der Zahlungsart (eine der eingerichteten zur Zeit der Zahlung) */
  method: string;
}

/** Einstellungen der Beiträge: Jahresbeitrag als Vorschlag (0 = keiner) und Zahlungsarten zur Auswahl */
export interface PassiveSettings {
  fee_cents: number;
  methods: string[];
  /** Alter, an deren Geburtstag erinnert wird (aufsteigend, leer = keine Erinnerung); fehlt bei älteren Servern */
  birthday_ages?: number[];
  /** So viele Tage vorher kommt die Erinnerung (0 = am Tag selbst); fehlt bei älteren Servern */
  birthday_days?: number;
}

/** Anstehender Geburtstag eines Passiven mit einem der eingestellten Alter */
export interface PassiveBirthday {
  id: number;
  name: string;
  /** Tag des Geburtstags, JJJJ-MM-TT */
  date: string;
  /** Alter, das die Person an diesem Tag erreicht */
  age: number;
  /** Tage bis dahin (0 = heute) */
  days: number;
}

/** Verwaltung → Passive: alle Passiven, Mitglieder zur Wahl als Betreuer und was die Person an Angaben sieht und ändert. */
export interface PassiveList {
  passives: PassiveMember[];
  caretakers: { id: number; name: string }[];
  personal: boolean;
  manage_personal: boolean;
  /** Jahresbeitrag als Vorschlag beim Eintragen in Cent (0 = keiner); fehlt bei älteren Servern */
  fee_cents?: number;
  /** Zahlungsarten zur Auswahl; fehlt bei älteren Servern */
  methods?: string[];
  /** Laufendes Jahr laut Server; fehlt bei älteren Servern */
  year?: number;
  /** Alter für die Erinnerung an Geburtstage (leer = aus); fehlt bei älteren Servern */
  birthday_ages?: number[];
  /** Tage vorher (0–30); fehlt bei älteren Servern */
  birthday_days?: number;
  /** Anstehende Geburtstage der eingestellten Alter, nur mit view_personal (sonst leer); fehlt bei älteren Servern */
  birthdays?: PassiveBirthday[];
}

/** Anlegen und Ändern; persönliche Angaben nur mit manage_personal mitschicken. */
export interface PassiveInput {
  first_name?: string;
  last_name?: string;
  caretaker_id?: number | null;
  address?: Address | null;
  phone?: string;
  email?: string;
  birth_date?: string | null;
  joined?: string;
  note?: string;
}

/** Felder, denen der Import der Passiven Spalten zuordnet */
export type PassiveImportField =
  | 'first_name'
  | 'last_name'
  | 'street'
  | 'house_number'
  | 'extra'
  | 'postal_code'
  | 'city'
  | 'country'
  | 'phone'
  | 'email'
  | 'birth_date'
  | 'joined'
  | 'note'
  | 'caretaker'
  | 'amount'
  | 'method'
  | 'paid_on';

/** Eine Zeile der Vorschau beim Import der Passiven */
export interface PassiveImportRow {
  line: number;
  name: string;
  first_name: string;
  last_name: string;
  existing?: boolean;
  error?: string;
  warnings?: string[];
  caretaker?: { id: number; name: string } | null;
  joined?: string;
  note?: string;
  address?: Address | null;
  phone?: string;
  email?: string;
  birth_date?: string | null;
  payment?: { year: number; amount_cents: number; paid_on: string; method: string } | null;
}

/** Ergebnis des Imports der Passiven (Vorschau oder übernommen) */
export interface PassiveImportResult {
  /** Zellen der Kopfzeile */
  headers: string[];
  /** Nummer der Kopfzeile in der Tabelle (ab 1) */
  header_line: number;
  /** Zuordnung: Feld => Nummer der Spalte (ab 0) */
  columns: Partial<Record<PassiveImportField, number>>;
  /** Spalten, die wie eine Zahlungsart heißen und den Betrag enthalten */
  method_columns: { column: number; method: string }[];
  ignored: { column: string; reason: string }[];
  /** Ob Adresse, Telefon, E-Mail und Geburtsdatum übernommen werden (manage_personal) */
  personal: boolean;
  year: number;
  /** Datum für Zahlungen ohne Datum (JJJJ-MM-TT) */
  paid_on: string;
  methods: string[];
  rows: PassiveImportRow[];
  new: number;
  payments: number;
  existing: number;
  errors: number;
  applied: boolean;
}

/** Was an den Import der Passiven geht */
export interface PassiveImportInput {
  csv: string;
  apply: boolean;
  columns?: Partial<Record<PassiveImportField, number | null>> | null;
  year?: number;
  paid_on?: string;
  skip_errors?: boolean;
}
