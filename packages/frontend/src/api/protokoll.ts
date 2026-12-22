// Typen der API (../api.ts): Nutzung, Änderungsprotokoll, Bericht.
import type { Level } from './app';

/** Nutzungsauswertung (Issue #175): Zahlen ohne Personenbezug, immer d1 ≤ d7 ≤ d30 ≤ users */
export interface ActivityUsage {
  users: number;
  active: { d1: number; d7: number; d30: number };
}

export interface ActivityOverview extends ActivityUsage {
  /** Erfassung je Person an */
  personal: boolean;
  keep_days: number;
  from: string;
  to: string;
  days: { day: string; users: number; actions: number }[];
  /** meistgenutzte zuerst; people = Personen in den letzten 30 Tagen */
  areas: { area: string; label: string; actions: number; people: number }[];
  /**
   * nur mit Erfassung je Person; last_active null = nicht aktiv, seit die Erfassung läuft; actions = Einträge im Zeitraum.
   * Rolle, Zusatzrollen, ehemalig und ohne Zugang für die Filter; fehlen bei älteren Servern.
   */
  members:
    | {
        id: number;
        name: string;
        last_active: number | null;
        actions: number;
        role?: Level;
        extra_roles?: Level[];
        former?: boolean;
        no_access?: boolean;
      }[]
    | null;
}

export type ActivityAction = 'view' | 'create' | 'update' | 'delete' | 'vote' | 'login';

export interface ActivityEntry {
  user_id: number;
  name: string;
  area: string;
  label: string;
  action: ActivityAction;
  at: number;
}

/** Änderungsprotokoll: ein Feld mit altem und neuem Wert */
export interface ChangeField {
  field: string;
  /** fehlt beim Anlegen */
  old?: string | null;
  /** fehlt beim Löschen */
  new?: string | null;
  /** persönliche Angabe (E-Mail, Telefon, Adresse, Geburtsdatum) */
  personal?: boolean;
  /** Werte ohne view_personal ausgeblendet */
  hidden?: boolean;
  /** geheim (Passwort, Foto, Logo): nur „geändert“ */
  secret?: boolean;
}

/** event: etwas ohne vergleichbaren Stand (z. B. Update eingespielt); label ist dann der ganze Satz */
export type ChangeAction = 'create' | 'update' | 'delete' | 'event';

export interface ChangeEntry {
  id: number;
  at: number;
  actor_id: number;
  actor_name: string;
  area: string;
  area_label: string;
  /** Art des Eintrags, z. B. „Mitglied“ */
  type: string;
  item: string;
  label: string;
  action: ChangeAction;
  subject_user_id: number | null;
  /** Gemeinsame Kennung der Einträge einer Aktion mit mehreren Einträgen (z. B. Punkte für alle), sonst leer */
  batch: string;
  /** Programm eines Zugangs für KI-Assistenten (MCP), über den die Änderung kam, z. B. Claude; leer in der App selbst */
  via?: string;
  changes: ChangeField[];
}

export interface ChangeLogSettings {
  enabled: boolean;
  keep_days: number;
  keep_min: number;
  keep_max: number;
}

/** Bericht als PDF (Verwaltung → Bericht): ein Abschnitt zur Auswahl; dated false = ohne Zeitbezug (Stand heute) */
export interface ReportSectionChoice {
  key: string;
  title: string;
  dated: boolean;
}

export interface ReportColumn {
  label: string;
  /** Zahl: rechtsbündig */
  num: boolean;
  /** Langer Text (Grund, Adresse): bekommt den übrigen Platz und bricht um */
  wrap: boolean;
}

export interface ReportTable {
  /** Überschrift über der Tabelle; leer: keine */
  title: string;
  columns: ReportColumn[];
  rows: string[][];
  /** Hinweis statt der Tabelle, wenn sie leer ist */
  empty: string;
}

export interface ReportSection extends ReportSectionChoice {
  /** Breite Tabelle: Seite quer */
  landscape: boolean;
  tables: ReportTable[];
}

export interface Report {
  from: string;
  to: string;
  /** Zeitpunkt des Abrufs in der Zeit der Kompanie (TT.MM.JJJJ, HH:MM) */
  created: string;
  sections: ReportSection[];
}

export interface ChangeLog extends ChangeLogSettings {
  from: string;
  to: string;
  entries: ChangeEntry[];
  truncated: boolean;
  areas: { area: string; label: string }[];
}
