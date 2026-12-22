// Typen der API (../api.ts): Listen.

/** Listen (Issue #121): Datenspalten; nr zählt die Zeilen. */
export type ListField =
  | 'nr'
  | 'name'
  | 'first_name'
  | 'last_name'
  | 'role'
  | 'rank'
  | 'titles'
  | 'birthday'
  | 'address'
  | 'street'
  | 'postal_code'
  | 'city'
  | 'country'
  | 'phone'
  | 'email'
  | 'points'
  | 'penalties';
/** auto: so breit wie der längste Inhalt */
export type ListColumnWidth = 'narrow' | 'normal' | 'wide' | 'auto';

/** Art einer Spalte zum Eintragen in der App (Issue #572); leer: auf Papier ausfüllen */
export type ListInput = '' | 'text' | 'check' | 'number' | 'choice';

export interface ListColumn {
  /** Feste Kennung der Spalte (Issue #572); neue Spalten haben noch keine. Die eingetragenen Werte gehören zu ihr. */
  key?: string;
  /** field: Wert aus der App, blank: leer zum Ausfüllen auf Papier oder (mit input) in der App */
  kind: 'field' | 'blank';
  field: ListField | null;
  /** Überschrift; leer: Standardbezeichnung der Datenspalte */
  label: string;
  width: ListColumnWidth;
  /** Kästchen zum Abhaken auf Papier (nur leere Spalten ohne input) */
  checkbox: boolean;
  /** Eintragen in der App (nur leere Spalten): Text, Haken, Zahl oder Auswahl; '' = auf Papier */
  input?: ListInput;
  /** Möglichkeiten einer Auswahl (input choice) */
  choices?: string[];
  /** Nur in Antworten: Die Person sieht die Werte (leere Spalten immer). */
  available?: boolean;
}

/** Werte der sichtbaren Datenspalten eines Mitglieds. */
export interface ListValues {
  name?: string;
  first_name?: string;
  last_name?: string;
  role?: string;
  rank?: string | null;
  titles?: string[];
  /** Tag und Monat, das Jahr nur mit view_personal (sonst null); null: nicht freigegeben */
  birthday?: { day: number; month: number; year: number | null } | null;
  /** Persönliche Angaben (nur mit view_personal); null ohne Eintrag. address: die ganze Adresse in einer Zeile */
  address?: string | null;
  /** Straße mit Hausnummer */
  street?: string | null;
  postal_code?: string | null;
  city?: string | null;
  /** Name des Landes, auch Deutschland */
  country?: string | null;
  phone?: string | null;
  email?: string | null;
  points?: number;
  /** Offene Strafen in Cent */
  penalties?: number;
}

/** Eingetragene Werte einer Zeile (Issue #572): Kennung der Spalte => Wert (Haken: '1', Zahl mit Komma) */
export type ListCells = Record<string, string>;

/** Gemeinsam für alle Zeilen: feste Kennung und eingetragene Werte (neue Zeilen im Editor haben noch keine Kennung). */
export interface ListRowBase {
  key?: string;
  cells?: ListCells;
}

export type ListRow =
  | (ListRowBase & {
      kind: 'member';
      user_id: number | null;
      name: string;
      first_name?: string;
      last_name?: string;
      deleted: boolean;
      values: ListValues;
    })
  | (ListRowBase & {
      kind: 'free';
      name: string;
      /** Übernommen von (Issue #572), null = frei */
      owner_id?: number | null;
      owner_name?: string | null;
    });

export interface PrintListSummary {
  id: number;
  title: string;
  subtitle: string | null;
  date: string | null;
  rows: number;
  /** Zum Ausfüllen freigegeben (Issue #572) */
  shared?: boolean;
  updated_by_name: string | null;
  updated_at: string;
}

/** Wer beim Ausfüllen was sieht: all = die ganze Liste, own = nur die eigene Zeile (und freie zum Übernehmen) */
export type ListVisibility = 'all' | 'own';

export interface PrintList {
  id: number;
  title: string;
  subtitle: string | null;
  date: string | null;
  orientation: 'portrait' | 'landscape';
  /** Wer mit „Mitglieder aktualisieren“ in die Liste kommt: members (alle mit Mitgliederbereich) und Rollen ohne ihn */
  groups: string[];
  /** Zur Auswahl: members, dann die Rollen ohne Mitgliederbereich (ohne Gast) */
  group_options: { key: string; label: string }[];
  /** Zum Ausfüllen freigegeben für die Personen der Liste (Issue #572) */
  shared: boolean;
  visibility: ListVisibility;
  /** Ausfüllschluss (ISO 8601) oder null */
  fill_until: string | null;
  /** Ausfüllschluss vorbei */
  closed: boolean;
  created_by_name: string | null;
  created_at: string;
  updated_by_name: string | null;
  updated_at: string;
  columns: ListColumn[];
  rows: ListRow[];
  fields: { key: ListField; available: boolean }[];
}

export interface PrintListInput {
  title: string;
  subtitle?: string;
  date?: string | null;
  orientation?: 'portrait' | 'landscape';
  groups?: string[];
  columns?: Omit<ListColumn, 'available'>[];
  rows?: ({ kind: 'member'; user_id: number | null; key?: string } | { kind: 'free'; name: string; key?: string })[];
  shared?: boolean;
  visibility?: ListVisibility;
  /** Ausfüllschluss „JJJJ-MM-TTTHH:MM“ (Ortszeit der Kompanie) oder null */
  fill_until?: string | null;
  /** Beim Speichern: geladener Stand; hat jemand die Liste inzwischen geändert, antwortet der Server mit 409 conflict. */
  updated_at?: string;
}

/** Eine freigegebene Liste in der Übersicht „Listen“ unter Intern (Issue #572) */
export interface FillListSummary {
  id: number;
  title: string;
  subtitle: string | null;
  date: string | null;
  fill_until: string | null;
  closed: boolean;
  /** Für die Person noch etwas einzutragen */
  open: boolean;
  /** Die eigene Zeile ist ausgefüllt */
  filled: boolean;
}

/** Eine Liste zum Ausfüllen: Zeilen nach Sichtbarkeit, je Zeile, ob sie die eigene ist und ob die Person sie ändern darf */
export interface FillList {
  id: number;
  title: string;
  subtitle: string | null;
  date: string | null;
  shared: boolean;
  visibility: ListVisibility;
  fill_until: string | null;
  closed: boolean;
  /** Keine eigene Zeile: Eintragen in eine leere freie Zeile übernimmt sie */
  can_claim: boolean;
  /** Recht edit_list_rows: alle Zeilen ändern */
  edit_all: boolean;
  columns: ListColumn[];
  rows: (ListRow & { own: boolean; editable: boolean })[];
}

export interface ListSyncResult {
  added: { user_id: number; name: string }[];
  removed: { user_id: number | null; name: string | null }[];
  applied: boolean;
  list: PrintList | null;
}
