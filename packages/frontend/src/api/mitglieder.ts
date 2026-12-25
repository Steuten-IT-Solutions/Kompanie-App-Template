// Typen der API (../api.ts): Mitglieder, Konten, Ehemalige, Geburtstage.
import type { Address } from '../address';
import type { TitleRef } from './aemter';
import type { MemberAttendance } from './anwesenheit';
import type { Capability, Level } from './app';
import type { RankHistoryEntry, RankStatus } from './dienstgrade';
import type { EncodedFile } from './dokumente';
import type { CompanyRef } from './kompanien';
import type { Penalty, PointEntry } from './punkte';
import type { Admission } from './rollen';

/** Persönliche Angaben: eigene (Meins → Konto) und in der Verwaltung mit view_personal */
export interface PersonalInfo {
  email: string;
  phone: string;
  /** null, wenn keine hinterlegt ist; fehlt bei älteren Servern */
  address?: Address | null;
}

/** Eigene Kontaktangaben (Meins → Konto) */
export type OwnAccount = PersonalInfo;

export interface MemberSummary {
  id: number;
  /** Anzeigename „Vorname Nachname“ */
  name: string;
  /** Vor- und Nachname (Nachname kann leer sein); fehlen bei einem Server vor der Trennung */
  first_name?: string;
  last_name?: string;
  /** Grundrolle */
  level: Level;
  /** Zusatzrollen (Issue #66), in der Reihenfolge der Rollen */
  extra_roles?: Level[];
  /** Recht „Gehört zur Kompanie“; false bei Anwärtern, Rollen nur mit Kalender und Gästen */
  member: boolean;
  /** Mitglied ohne Zugang (meldet sich noch nicht an); nur für wer Mitglieder anlegt, fehlt sonst */
  no_access?: boolean;
  /** Für Gäste ausgeblendet; nur für wer Konten sieht (bei Ehemaligen auch, wer sie verwaltet), fehlt bei älteren Servern */
  guest_hidden?: boolean;
  /** Ob du die E-Mail-Adresse ändern darfst; nur beim einzelnen Mitglied mit view_personal, fehlt bei älteren Servern */
  email_editable?: boolean;
  /** Zweiter Faktor eingerichtet; nur für Admins und nur beim einzelnen Mitglied */
  second_factor?: boolean;
  /** Gruppe im Zähler wie in der Anwesenheit (Einstellungen → Rollen); null bei Gästen, fehlt bei älteren Servern */
  group?: Level | null;
  /** Dienstgrad (nur mit Bereich Dienstgrade) */
  rank_title?: string | null;
  /** ID des Dienstgrads (für seinen Namen in einer weiteren Sprache; fehlt bei älteren Servern) */
  rank_id?: number | null;
  /** Abzeichen des Dienstgrads (wie rank_title) */
  rank_badge_url?: string | null;
  /** Titel (nur mit Bereich und Recht „Titel verwalten“) */
  titles?: TitleRef[];
  /** Foto (128 Pixel; s=480 für die große Fassung), null ohne */
  photo_url?: string | null;
  /** null: Punkte bzw. Strafen sieht nur, wer sie vergeben darf */
  points: number | null;
  open_cents: number | null;
  /** Eintritt als JJJJ-MM-TT oder JJJJ (leer ohne, fehlt bei älteren Servern) */
  joined_on?: string;
}

/** Eintrag der Mitgliederliste (Bereich directory, öffentlich): nur Name, Foto, Dienstgrad, Titel. */
export interface DirectoryEntry {
  id: number;
  name: string;
  first_name: string;
  last_name: string;
  /** Rolle, solange die Person noch als Mitglied aufzunehmen ist (z. B. Anwärter); fehlt bei Ehemaligen und älteren Servern */
  candidate_role?: string | null;
  /** Foto (128 Pixel), null ohne */
  photo_url: string | null;
  /** Dienstgrad (fehlt ohne Bereich Dienstgrade) */
  rank_title?: string | null;
  /** ID des Dienstgrads (für seinen Namen in einer weiteren Sprache; fehlt bei älteren Servern) */
  rank_id?: number | null;
  rank_badge_url?: string | null;
  /** Titel (fehlen ohne Bereich Titel) */
  titles?: TitleRef[];
  /** Kompanien der Person (fehlen ohne Bereich Kompanien oder ohne view_companies) */
  companies?: CompanyRef[];
  /** Geburtstag, soweit die Person ihn dem Betrachter zeigt (fehlt ohne Bereich Geburtstage und bei Ehemaligen) */
  birthday?: DirectoryBirthday | null;
  /** Eintrittsjahr, null ohne Eintrag (fehlt bei Ehemaligen: Sie haben joined_year) */
  join_year?: number | null;
  /** Eintritt wie eingetragen (JJJJ-MM-TT oder JJJJ), soweit gezeigt; fehlt bei Ehemaligen und älteren Servern */
  join_date?: string | null;
}

/** Geburtstag auf der Seite einer Person: Jahr und Alter nur mit „Alter anzeigen“ und eingetragenem Jahr. */
export interface DirectoryBirthday {
  month: number;
  day: number;
  year: number | null;
  /** heutiges Alter */
  age: number | null;
}

/** Wem eine Angabe auf der eigenen Seite in der Mitgliederliste erscheint: nicht, nur Mitgliedern, allen. */
export type ProfileVisibility = 'none' | 'members' | 'public';

/** Eintritt eines aktiven Mitglieds, wie er eingetragen ist. */
export interface JoinYear {
  year: number;
  /** JJJJ-MM-TT oder nur das Jahr JJJJ; fehlt bei älteren Servern (nur year) */
  date?: string;
}

/** Ehemalige in der öffentlichen Mitgliederliste: wie DirectoryEntry, dazu nur Gründungsmitglied, Eintritt und Ausscheiden. */
export interface DirectoryFormerEntry extends DirectoryEntry {
  founder: boolean;
  /** Jahre (JJJJ oder leer) */
  joined_year: string;
  left_year: string;
  /** wie eingetragen (JJJJ-MM-TT, JJJJ oder leer); fehlen bei älteren Servern */
  joined_on?: string;
  left_on?: string;
}

export interface MemberDetail extends MemberSummary {
  /** Kompanien der Person (nur mit Bereich und Recht „Kompanien verwalten“) */
  companies?: CompanyRef[];
  point_list: PointEntry[];
  penalties: Penalty[];
  /** Dienstgrad und Verlauf (nur mit Bereich und Recht „Dienstgrade verwalten“) */
  rank?: RankStatus;
  rank_history?: RankHistoryEntry[];
  /** Geburtstag mit Jahr und Schaltern (nur mit Bereich Geburtstage und view_personal; null ohne Eintrag) */
  birthday?: Birthday | null;
  /** E-Mail-Adresse, Handynummer und Adresse (nur mit view_personal) */
  personal?: PersonalInfo;
  /** Eintritt (null ohne Eintrag) */
  join_year?: JoinYear | null;
  /** Ausnahmen bei den Rechten; null für Admins, Gäste, sich selbst und wer sie nicht ändern darf */
  rights?: MemberRights | null;
  /** Ob man das Foto hochladen, ersetzen und entfernen darf (create_users und dieses Konto verwalten) */
  photo_editable?: boolean;
  /** Ehemalig: Grund, Eintritt, Ausscheiden; null, wenn die Person nicht ehemalig ist (fehlt bei älteren Servern) */
  former?: FormerInfo | null;
  /** Anwesenheit (nur mit Bereich und Recht manage_attendance) */
  attendance?: MemberAttendance;
  /** Stand als Anwärter (nur für create_users; null, wenn die Person kein Anwärter ist; fehlt bei älteren Servern) */
  admission?: Admission | null;
}

/** Grund des Ausscheidens */
export type FormerReason = 'left' | 'deceased' | 'other';

/** Angaben zu einem ehemaligen Mitglied. Daten als JJJJ-MM-TT, nur das Jahr (JJJJ) oder leer. */
export interface FormerInfo {
  reason: FormerReason;
  joined_on: string;
  /** Gründungsmitglied */
  founder: boolean;
  left_on: string;
  /** Grundrolle vor dem Ausscheiden (für „Wieder aufnehmen“) */
  previous_level: Level;
  /** Persönliche Angaben nach Ablauf der Aufbewahrungsfrist gelöscht (eigenständige Version: auch Benutzername und E-Mail-Adresse) */
  personal_deleted: boolean;
}

/** Vorschau zu „Als ehemalig eintragen“: laufende Ämter, die mit dem Ausscheiden enden (Issue #181). */
export interface FormerOfficesPreview {
  end_year: number;
  terms: {
    office: string;
    start_year: number;
    end_year: number;
    /** Austritt vor dem Beginn: Das Ende ist der Beginn */
    clamped: boolean;
    /** Gemeinsam mit anderen, die weiterlaufen */
    shared: boolean;
  }[];
  /** Ausrüstung, die die Person noch hat (Summe der Mengen, Issue #575); null ohne Bereich Inventar */
  equipment: number | null;
  /** Offene Vormerkungen für die Person; null ohne Bereich Inventar */
  reservations?: number | null;
}

/** Eintrag der Liste „Ehemalige“ (manage_former). */
export interface FormerMember extends FormerInfo {
  id: number;
  name: string;
  first_name: string;
  last_name: string;
  photo_url: string | null;
  /** Für Gäste ausgeblendet; fehlt bei älteren Servern */
  guest_hidden?: boolean;
  /** null: nur wer Punkte bzw. Strafen vergibt */
  points: number | null;
  open_cents: number | null;
}

export interface FormerInput {
  reason: FormerReason;
  joined_on: string;
  founder: boolean;
  left_on: string;
}

/** Neu angelegte ehemalige Person (POST /members/former) */
export interface CreatedFormer extends FormerInfo {
  id: number;
  name: string;
  /** Einträge in Amtszeiten (nur freier Name), die mit dem Konto verknüpft wurden */
  offices_linked: number;
  /** Person angelegt, aber Geburtstag bzw. Foto nicht übernommen */
  warning?: string;
  photo_url?: string | null;
}

/** Zeile der Vorschau beim Import der Ehemaligen */
export interface FormerImportRow {
  line: number;
  name: string;
  first_name: string;
  last_name: string;
  reason?: FormerReason;
  joined_on?: string;
  founder?: boolean;
  left_on?: string;
  /** Konto mit genau diesem Namen gibt es schon: wird übersprungen */
  existing?: { id: number; name: string; former: boolean };
  error?: string;
}

export interface FormerImportResult {
  rows: FormerImportRow[];
  new: number;
  existing: number;
  /** Einträge in Amtszeiten (nur freier Name), die mit den Konten verknüpft werden bzw. wurden */
  offices_linked?: number;
  applied: boolean;
}

/** Zeile der Vorschau beim Import der Mitglieder (POST /members/import) */
/** Freier Name in Amtszeiten mit Personen, die passen könnten (beste zuerst) */
export interface OfficeLinkSuggestion {
  name: string;
  /** Zahl der Einträge (Inhaber und Begleitpersonen) mit diesem Namen */
  entries: number;
  /** bis zu fünf Amtszeiten, z. B. „König 1999“ */
  terms: string[];
  candidates: { id: number; name: string; match: 'name' | 'similar'; former: boolean }[];
}

export interface MemberImportRow {
  line: number;
  name: string;
  first_name: string;
  last_name: string;
  status?: 'active' | 'former';
  /** Rolle des neuen Kontos (null bei Ehemaligen) */
  level?: Level | null;
  /** leer bei Ehemaligen (sie melden sich nicht an) */
  username?: string;
  email?: string;
  phone?: string;
  address?: Address | null;
  /** JJJJ-MM-TT oder MM-TT */
  birthday?: string;
  /** JJJJ-MM-TT oder JJJJ */
  joined_on?: string;
  points?: number;
  rank?: string;
  titles?: string[];
  /** nur Ehemalige */
  reason?: FormerReason;
  founder?: boolean;
  left_on?: string;
  /** Spalte Zugang „nein“: Mitglied ohne Zugang (kein Startpasswort) */
  no_access?: boolean;
  /** Spalte Zusatzrollen: Bezeichnungen; fehlt ohne */
  extra_roles?: string[];
  /** Konto mit genau diesem Namen gibt es schon: wird übersprungen */
  existing?: { id: number; name: string; former: boolean };
  error?: string;
}

export interface MemberImportResult {
  columns: { used: string[]; ignored: { column: string; reason: string }[] };
  rows: MemberImportRow[];
  /** Vorschau: was angelegt würde; nach dem Übernehmen: was angelegt wurde */
  /** active zählt alle Aktiven, no_access davon die ohne Zugang (fehlt bei älteren Servern) */
  new: { active: number; former: number; no_access?: number };
  existing: number;
  offices_linked: number;
  applied: boolean;
  /** Zugangsdaten der neuen Mitglieder und Anwärter (nur nach dem Übernehmen) */
  created: CreatedUser[];
  /** Abbruch mittendrin: die schon angelegten stehen in created */
  error?: string;
}

/** Rechte einer Person: die ihrer Rolle und Ausnahmen davon. */
export interface MemberRights {
  /** Rechte der Rollen (jedes für sich) */
  role: Capability[];
  /** zusätzlich zur Rolle gegeben */
  grant: Capability[];
  /** trotz der Rolle entzogen */
  revoke: Capability[];
  /** Rechte, die man hier ändern darf */
  editable: Capability[];
}

/** Geburtstag mit Jahr und Schaltern: nur der eigene und in den Mitgliedsdetails (Issue #1). */
export interface Birthday {
  month: number;
  day: number;
  year: number | null;
  /** Anderen Mitgliedern zeigen */
  visible: boolean;
  /** Alter anzeigen */
  show_age: boolean;
  /** Auf der eigenen Seite in der Mitgliederliste (fehlt bei älteren Servern) */
  profile?: ProfileVisibility;
}

/** Sichtbarer Geburtstag eines Mitglieds (GET /birthdays), nie mit Geburtsjahr. */
export interface BirthdayEntry {
  user_id: number;
  name: string;
  month: number;
  day: number;
  /** Tag des nächsten Geburtstags (29.02. in Jahren ohne Schalttag: 28.02.) */
  date: string;
  days_until: number;
  today: boolean;
  /** Alter an diesem Geburtstag, nur wenn freigegeben */
  age: number | null;
}

/** Einstellungen der Geburtstage (Einstellungen → Geburtstage). */
export interface BirthdaySettings {
  /** Anstehend: heute und die nächsten N Tage (0–30) */
  upcoming_days: number;
}

export interface BirthdayInput {
  month: number;
  day: number;
  year: number | null;
  visible?: boolean;
  show_age?: boolean;
  profile?: ProfileVisibility;
}

export interface CreatedUser {
  id: number;
  name: string;
  first_name?: string;
  last_name?: string;
  username: string;
  email: string;
  level: Level;
  /** Konto angelegt, aber Anfangspunkte, Dienstgrad, Geburtstag bzw. Foto nicht übernommen */
  warning?: string;
  /** Foto, wenn eines mitgeschickt wurde */
  photo_url?: string | null;
  /** Startpasswort – steht nur in dieser einen Antwort; fehlt bei einem Mitglied ohne Zugang. */
  password?: string;
  /** Mitglied ohne Zugang angelegt (meldet sich noch nicht an, kein Startpasswort) */
  no_access?: boolean;
}

/** Ergebnis je Person beim Anlegen mehrerer (Issue #24): angelegt oder mit Grund nicht. */
export type BulkResult = CreatedUser | { name: string; username: string; error: string };

/** Vor- und Nachname; nur der Vorname ist Pflicht. */
export interface PersonName {
  first_name: string;
  last_name: string;
}

export interface NewPerson extends PersonName {
  username?: string;
  email?: string;
  phone?: string;
  address?: Address | null;
  initial_points?: number;
  initial_points_date?: string;
  rank_id?: number;
  /** JJJJ-MM-TT oder ohne Jahr MM-TT */
  birthday?: string;
  /** Foto (JPG, PNG oder WebP als Base64) */
  photo?: EncodedFile;
  /** Ohne Zugang anlegen: kein Startpasswort */
  no_access?: boolean;
  /** Für Gäste ausblenden */
  guest_hidden?: boolean;
  /** Zusatzrollen (nur mit promote_users) */
  extra_roles?: Level[];
}

export interface AccountProfile extends PersonName {
  name: string;
  login: string;
  email: string;
  /** Handynummer oder '' (nur mit view_personal, sonst '') */
  phone: string;
  /** WordPress: Benutzernamen lassen sich nicht ändern */
  can_change_login: boolean;
  /** Auskunft (Daten exportieren) erlaubt: der Server prüft die Rechte aller enthaltenen Bereiche */
  can_export: boolean;
}

/** Jubiläum eines aktiven Mitglieds (Kachel „Jubiläen“, Issue #574) */
export interface Jubilee {
  user_id: number;
  name: string;
  /** Eintritt: JJJJ-MM-TT oder nur JJJJ */
  joined: string;
  years: number;
  /** Tag des Jubiläums (nur Jahr bekannt: 1. Januar) */
  date: string;
  /** Eintritt als ganzes Datum bekannt */
  exact: boolean;
  honor_id: number | null;
  honored_on: string | null;
}

export interface JubileeList {
  year: number;
  /** Eingerichtete Stufen in Jahren; leer: noch nicht eingerichtet */
  levels: number[];
  entries: Jubilee[];
}
