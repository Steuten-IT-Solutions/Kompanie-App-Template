// Typen der API (../api.ts): Titel und Ämter.

export interface Title {
  id: number;
  title: string;
  sort: number;
  /** Deaktivierte werden nicht mehr neu vergeben; wer sie hat, behält sie. */
  active: boolean;
  /** Wie vielen Mitgliedern zugewiesen */
  assigned: number;
  /** Amt, das den Titel über die laufenden Amtszeiten vergibt (Issue #112); null ohne, fehlt bei älteren Servern */
  office?: { id: number; title: string } | null;
}

export interface TitleRef {
  id: number;
  title: string;
}

/** Ämter (Issue #112): Gruppe der Anzeige */
export interface OfficeGroup {
  id: number;
  /** Mehrzahl, Überschrift der Gruppe („Königshäuser“) */
  title: string;
  /** Einzahl für eine einzelne gemeinsame Amtszeit („Königshaus 2026–2028“); leer: wie title. Fehlt bei älteren Servern. */
  singular?: string;
  /** Gemeinsame Amtszeiten (Issue #282): Die App zeigt die Gruppe als Chronik der gemeinsamen Amtszeiten */
  joint_terms?: boolean;
}

/** Gemeinsame Amtszeit einer Gruppe (Issue #282), z. B. „Königshaus 2025–2026“; die Personen stehen in den Amtszeiten der Ämter (group_term_id). */
export interface OfficeGroupTerm {
  id: number;
  group_id: number;
  kind: OfficeTermKind;
  start_year: number;
  end_year: number | null;
  note: string;
  current: boolean;
  image_url: string | null;
  /** Nur für die Pflege */
  image_uid?: string | null;
}

export interface OfficeGroupTermInput {
  kind?: OfficeTermKind;
  start_year?: number;
  end_year?: number | null;
  note?: string;
  /** Kennung aus POST /rich-images, null entfernt das Bild */
  image_uid?: string | null;
  /** Je Amt der Gruppe die Personen (leer: keine Amtszeit für dieses Amt) */
  offices?: { office_id: number; holders: OfficeTermInput['holders'] }[];
}

/** Inhaber einer Amtszeit: user_id und Foto nur bei Personen der Mitgliederliste (bzw. für die Pflege) */
export interface OfficeHolder {
  name: string;
  user_id?: number | null;
  /** Für Gäste ausgeblendet: name ist „Nicht öffentlich“, ohne Konto und Foto (nur für Gäste gesetzt) */
  hidden?: boolean;
  /** Foto des Kontos bzw. bei freien Namen das eigene Foto (Issue #283) */
  photo_url?: string | null;
  /** Nur für die Pflege: Kennung des Fotos eines freien Namens */
  image_uid?: string | null;
  /** Begleitpersonen (z. B. Partnerin oder Partner), die das Amt nicht selbst bekleiden; fehlt ohne */
  companions?: OfficeHolder[];
}

/** Person einer Amtszeit beim Speichern: Konto oder freier Name, dieser mit optionalem Foto (Kennung aus POST /rich-images) */
export type OfficePersonInput = { user_id: number } | { name: string; image_uid?: string | null };

export type OfficeTermKind = 'period' | 'point';

export interface OfficeTerm {
  id: number;
  /** period: Zeitraum (ohne Ende bis heute), point: ein einzelnes Jahr */
  kind: OfficeTermKind;
  start_year: number;
  end_year: number | null;
  note: string;
  /** Haken „Ehrung“ (bei jeder Art): Stern und Abzeichen im Zeitstrahl */
  honor: boolean;
  /** Zeitraum ohne Ende */
  current: boolean;
  /** Teil einer gemeinsamen Amtszeit der Gruppe (Issue #282), sonst null */
  group_term_id?: number | null;
  holders: OfficeHolder[];
}

export interface Office {
  id: number;
  group_id: number | null;
  title: string;
  /** Eigene Einzahl („Kapitän“ zu „Kapitäne“), leer ohne */
  singular?: string;
  /** Einzahl für den Zeitstrahl einer Person: eigene Einzahl, sonst Name des verknüpften Titels (nur mit Bereich Titel); nur in GET /offices */
  holder_title?: string | null;
  /** Laufende zuerst, dann nach Beginn absteigend */
  terms: OfficeTerm[];
  /** Nur für die Pflege: verknüpfter Titel */
  title_id?: number | null;
  linked_title?: string | null;
}

export interface OfficesOverview {
  groups: OfficeGroup[];
  offices: Office[];
  /** Gemeinsame Amtszeiten aller Gruppen, laufende zuerst, dann nach Beginn absteigend (fehlt bei älteren Servern) */
  group_terms?: OfficeGroupTerm[];
}

export interface OfficeTermInput {
  kind: OfficeTermKind;
  start_year: number;
  end_year: number | null;
  note: string;
  honor: boolean;
  /** Konto oder freier Name, je mit bis zu 5 Begleitpersonen */
  holders: (OfficePersonInput & { companions?: OfficePersonInput[] })[];
}

export interface OfficeImportRow {
  line: number;
  group?: string;
  office?: string;
  kind?: OfficeTermKind;
  start_year?: number;
  end_year?: number | null;
  note?: string;
  honor?: boolean;
  holders?: { name: string; user_id: number | null }[];
  duplicate?: boolean;
  error?: string;
}

export interface OfficeImportResult {
  rows: OfficeImportRow[];
  groups_new: number;
  offices_new: number;
  terms_new: number;
  applied: boolean;
}
