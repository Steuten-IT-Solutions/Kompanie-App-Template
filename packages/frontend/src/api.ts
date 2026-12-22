// Zugriff auf die API der Kompanie-App (siehe api/openapi.yaml), unabhängig davon,
// ob sie von WordPress oder der eigenständigen Version kommt.

import type { NewerChanges } from './changelogFocus';
import type { Address } from './address';
import { readBase64 } from './backupFile';
import { dataCache } from './dataCache';
import { LOCALE_HEADER, SOURCE_LOCALE, locale, t, type Locale } from './i18n';
import { PREVIEW_HEADER, previewRole, stopPreview } from './preview';
import brand from './generated/brand';
import { noteError } from './lastError';
import { rememberRoute } from './share';
import { markSaved } from './unsaved';
import { noteResponse } from './connection';
import type { AdminOrder, NavigationSetting, NavNames, NavStart } from './navigation';
import type { TileLayouts, TilePlace } from './tileGrid';
import { nameIn, setNameTranslations, type NameKind, type NameTranslations } from './names';
import { presetRoleLabel } from './brandLocale';
import { CsrfToken, type FetchResult } from './csrfToken';

/** Schlüssel einer Rolle: guest, member, admin, früher fest (organizer, manager, candidate) oder vom Admin angelegt (r1, r2, …). */
export type Level = string;
export type Capability =
  | 'member'
  | 'calendar'
  | 'view_intern'
  | 'view_events'
  | 'view_news'
  | 'view_gallery'
  | 'view_companies'
  | 'view_sponsors'
  | 'view_gallery_internal'
  | 'view_own_points'
  | 'view_own_penalties'
  | 'view_own_rank'
  | 'view_own_attendance'
  | 'view_birthdays'
  | 'vote_polls'
  | 'respond_calendar'
  | 'view_directory'
  | 'view_offices'
  | 'view_former'
  | 'view_documents'
  | 'view_board'
  | 'view_ranks'
  | 'view_catalog'
  | 'view_points'
  | 'manage_points'
  | 'view_penalties'
  | 'manage_penalties'
  | 'view_promotions'
  | 'manage_ranks'
  | 'view_titles'
  | 'manage_titles'
  | 'view_attendance'
  | 'manage_attendance'
  | 'manage_events'
  | 'view_responses'
  | 'manage_calendar'
  | 'view_restricted_documents'
  | 'manage_documents'
  | 'view_board_history'
  | 'post_board'
  | 'view_poll_results'
  | 'manage_polls'
  | 'view_inventory'
  | 'manage_inventory'
  | 'view_jubilees'
  | 'manage_jubilees'
  | 'view_work_duties'
  | 'manage_work_duties'
  | 'manage_offices'
  | 'view_lists'
  | 'manage_lists'
  | 'edit_list_rows'
  | 'view_mail'
  | 'send_mail'
  | 'manage_sponsors'
  | 'view_company_members'
  | 'manage_companies'
  | 'submit_gallery'
  | 'view_submissions'
  | 'review_gallery'
  | 'manage_gallery'
  | 'manage_pages'
  | 'manage_website'
  | 'manage_news'
  | 'view_personal'
  | 'manage_personal'
  | 'view_accounts'
  | 'create_users'
  | 'manage_former'
  | 'view_passive'
  | 'manage_passive'
  | 'promote_users'
  | 'view_reports'
  | 'review_reports'
  | 'view_activity'
  | 'view_changes'
  | 'manage_settings';
export type Feature =
  | 'events'
  | 'calendar'
  | 'news'
  | 'gallery'
  | 'points'
  | 'penalties'
  | 'ranks'
  | 'titles'
  | 'attendance'
  | 'documents'
  | 'board'
  | 'polls'
  | 'birthdays'
  | 'inventory'
  | 'directory'
  | 'offices'
  | 'lists'
  | 'work_duties'
  | 'mail'
  | 'sponsors'
  | 'companies'
  | 'pages'
  | 'website'
  | 'passive'
  | 'work_duties';

export interface AppUser {
  id: number;
  name: string;
  login: string;
  /** Grundrolle */
  level: Level;
  /** Zusatzrollen (Issue #66); fehlt bei älteren Servern */
  extra_roles?: Level[];
  /** Alle Rechte zusammen (Grundrolle und Zusatzrollen) */
  capabilities: Capability[];
  /** Eigenes Foto (128 Pixel), null ohne; fehlt bei älteren Servern */
  photo_url?: string | null;
  /** Sprache am Konto (PUT /me/locale), null = nichts gewählt; fehlt bei älteren Servern */
  locale?: Locale | null;
  /** Rollen, die die Person beim Anlegen vergeben darf (nur mit create_users); fehlt bei älteren Servern */
  create_roles?: Level[];
  /** Zusatzrollen, die die Person beim Anlegen vergeben darf (nur mit create_users) */
  create_extra_roles?: Level[];
}

export interface AppConfig {
  apiBase: string;
  appUrl: string;
  swUrl: string;
  siteUrl: string | null;
  /** Sprachen, die die App anbietet (Basissprache zuerst; nur sie = kein Umschalter); fehlt bei älteren Servern */
  languages?: Locale[];
  /** Basissprache der Kompanie: Sprache der Inhalte und eigenen Namen; fehlt bei älteren Servern (dann Deutsch) */
  base_language?: Locale;
  variant: 'wordpress' | 'standalone';
  version: string;
  /** expiresAt: bis wann das Token sicher gilt (Unix-Zeit, Sekunden), null ohne Ablauf; fehlt bei älteren Servern */
  csrf: { header: string; token: string; expiresAt?: number | null; refreshUrl: string };
  /** Daten der App auf dem Gerät zurücksetzen, wenn die Anmeldung dort nicht ankommt (loginRepair.ts); fehlt bei älteren Servern */
  resetUrl?: string;
  auth: { mode: 'form' | 'redirect'; loginUrl: string | null; logoutUrl: string | null; devices?: boolean; secondFactor?: boolean };
  features: Record<Feature, boolean>;
  /** Handbuch auf der Webseite der Kompanie (GitHub Pages); null ohne Update-Adresse */
  handbookUrl?: string | null;
  /** Links auf Impressum und Datenschutzerklärung der Kompanie (Einstellungen → Impressum und Datenschutz); null ohne */
  legal?: { imprint: string | null; privacy: string | null };
  /** „Fehler melden“ möglich (Issue #64); Meldungen gehen zuerst an die Admins */
  reports?: boolean;
  /** Offene Fehlermeldungen; nur für Angemeldete mit view_reports, sonst null */
  openReports?: number | null;
  /** Zugang beantragen (Issue #314) eingeschaltet: Link „Zugang beantragen“ für Gäste; fehlt bei älteren Servern */
  registration?: boolean;
  /** „Passwort vergessen“ per E-Mail möglich (eigenständige Version mit eingerichtetem Mailversand) */
  passwordReset?: boolean;
  /** Offene Anfragen auf einen Zugang; nur für Angemeldete mit create_users, sonst null */
  pendingRegistrations?: number | null;
  /**
   * Anwärter, die die Voraussetzung für die Aufnahme erfüllen (Kachel „Aufnahmen“); nur für create_users mit dem Bereich
   * Anwesenheit und einer Anwärter-Rolle, sonst null (keine Kachel). Fehlt bei älteren Servern.
   */
  admissionsDue?: number | null;
  /** Anwärter kurz vor der Aufnahme (noch nicht erfüllt): zweiter Kreis an der Kachel „Aufnahmen“; null ohne Recht */
  admissionsSoon?: number | null;
  /**
   * Jubiläen im laufenden Jahr, die noch nicht als geehrt abgehakt sind (Kachel „Jubiläen“, Issue #574); nur mit
   * view_jubilees, sonst null (keine Kachel). Fehlt bei älteren Servern.
   */
  jubileesDue?: number | null;
  /** Ausrüstung der angemeldeten Person (Summe der Mengen, Issue #575); null ohne Anmeldung oder ohne Bereich Inventar */
  myEquipment?: number | null;
  /** Vormerkungen aus dem Inventar, die für die Person noch abzuholen sind; null ohne Bereich Inventar */
  myReservations?: number | null;
  /**
   * Listen zum Ausfüllen (Issue #572): wie viele freigegebene Listen die Person sieht (Kachel „Listen“ unter Intern nur,
   * wenn größer 0) und bei wie vielen noch etwas offen ist (Zahl im Kreis); null ohne Anmeldung oder ohne Bereich Listen
   */
  listsToFill?: { lists: number; open: number } | null;
  /** Arbeitsdienste: wie viele kommende Dienste die Person hat (Zahl im Kreis); null ohne Anmeldung oder ohne Bereich */
  workDuties?: { mine: number } | null;
  /** Einreichen von Bildern und Videos erlaubt (Einstellungen → Galerie); fehlt bei älteren Servern (dann erlaubt) */
  gallerySubmissions?: boolean;
  /** Zu- und Absagen bei Terminen eingeschaltet (Einstellungen → Kalender); fehlt bei älteren Servern (dann an) */
  eventResponses?: boolean;
  /** Terminarten (Einstellungen → Kalender), z. B. Versammlung; fehlt bei älteren Servern */
  eventKinds?: string[];
  /** Terminarten ohne Schild neben dem Titel des Termins (Einstellungen → Kalender); fehlt bei älteren Servern */
  eventKindsHidden?: string[];
  /** Wie viele Passive die Person betreut (Meins → Meine Passiven); 0 ohne den Bereich, fehlt bei älteren Servern */
  caredPassives?: number;
  /** Rollen der Installation (Einstellungen → Rollen): Bezeichnung und Punktefaktor */
  roles?: RoleInfo[];
  /** null = Gast ohne Anmeldung. */
  user: AppUser | null;
  /** Rechte ohne Anmeldung: die der Rolle Gast (fehlt bei älteren Servern: das damals Öffentliche) */
  guestCapabilities?: Capability[];
  /** Nur für Admins: Die Einrichtung ist noch nicht abgeschlossen (Assistent anbieten). */
  setupPending?: boolean;
  /** Nur für Admins: Datensicherung als Datei herunterladen (Stück für Stück erzeugt); fehlt bei älteren Servern */
  backupUrl?: string | null;
  /** Wartungsmodus (Issue #42): an, Begründung (Klartext), seit (Unix-Zeit) */
  maintenance?: MaintenanceInfo;
  /** Einrichtbare Navigation (Issue #277): null bzw. fehlt = Standardnavigation */
  navigation?: NavigationSetting | null;
  /** Eigene Leiste für Gäste (ohne Anmeldung oder Grundrolle Gast); null bzw. fehlt = dieselbe wie für Angemeldete */
  navigation_guest?: NavigationSetting | null;
  /** Eigene Namen und Symbole (Issue #362), je Bereich, eigener Seite oder „intern“ (leer kann als [] kommen) */
  navigation_names?: NavNames;
  /** Startseiten (Issue #362) für Gäste und Angemeldete */
  navigation_start?: NavStart;
  /** Namen unter den Symbolen der Tab-Leiste (Issue #362); fehlt = ja */
  navigation_labels?: boolean;
  /** Reihenfolge der Kacheln in „Intern“ der Standardnavigation; leer = Standard, fehlt bei älteren Servern */
  navigation_intern_order?: string[];
  /** Reihenfolge der Kacheln der Verwaltung je Gruppe (leer kann als [] kommen); fehlt bei älteren Servern */
  admin_order?: AdminOrder | [];
  /** Eigene Anordnung der Kacheln je Seite (tileGrid.ts); null ohne Anmeldung und in der Vorschau, fehlt bei älteren Servern */
  tile_layouts?: Record<string, TileLayouts> | null;
  /** Vorgabe des Admins für die Anordnung der Kacheln je Seite (gilt ohne eigene Anordnung); fehlt bei älteren Servern */
  tile_defaults?: Record<string, TileLayouts>;
  /** Eigene Namen als Abschnitte (brand.labels.sections), übernimmt generated/brand.ts beim Laden */
  section_labels?: Record<string, string>;
  /** Dieselben Namen je weiterer Sprache (eingetragen, sonst deutsch); fehlt bei älteren Servern */
  section_labels_i18n?: Partial<Record<Locale, Record<string, string>>>;
  /** Eigene Namen je weiterer Sprache (names.ts); fehlt bei älteren Servern, leer kommt als [] an */
  name_translations?: NameTranslations | [];
  /** Eigene Seiten (Issue #287), die die Person lesen darf, in ihrer Reihenfolge; fehlt bei älteren Servern */
  pages?: { id: number; title: string; title_i18n?: Record<string, string> }[];
  /** News werden in der App geschrieben (Quelle „In der App“); fehlt bei älteren Servern */
  newsInApp?: boolean;
  /**
   * Beiträge der WordPress-Seite im Editor von WordPress schreiben (Quelle „Beiträge dieser WordPress-Seite“, Recht
   * manage_news): Adresse für „Neuer Beitrag“; null oder fehlt ohne das Recht, mit anderen Quellen und bei älteren Servern
   */
  newsEditorUrl?: string | null;
  /** Interner Kalender wird in der App gepflegt (Quelle „In der App“); fehlt bei älteren Servern */
  calendarInApp?: boolean;
  /** Kalender-Abo (Issue #571) für diese Person möglich: Knopf „Kalender abonnieren“ und Karte unter Meins → Konto */
  calendarFeed?: boolean;
  /**
   * Vorschau „App als Rolle ansehen“ (Issue #63): vom Server bestätigt; role ist der Schlüssel, @public oder
   * @person:<ID>. Als Person: label ist ihr Name, person ihre ID, roles ihre Rollen (Grundrolle, Zusatzrollen).
   */
  preview?: { role: string; label: string; person?: number; roles?: string[] } | null;
  /** Geburtstage (Issue #1): Vorlauf der Karte „Anstehende Geburtstage“ in Tagen; null ohne den Bereich, fehlt bei älteren Servern */
  birthdays?: { upcomingDays: number } | null;
}

/** Eigene Seite (Issue #287): public für alle, members nur für Mitglieder; Stand nur für die Pflege (manage_pages). */
export type PageAudience = 'public' | 'members';
export interface PageSummary {
  id: number;
  title: string;
  audience: PageAudience;
  updated_at?: string;
  updated_by_name?: string | null;
  /** Titel je weiterer Sprache, soweit eingetragen (Plan „Mehrsprachigkeit“, PR 9b) */
  title_i18n?: Record<string, string>;
  /** Nur für die Pflege: weitere Sprachen, in denen noch etwas fehlt */
  untranslated_locales?: string[];
}
/** Fassung eines Inhalts aus Blöcken in einer weiteren Sprache: Kennung des Blocks => übersetzte Felder. */
export type BlockTranslation = Record<string, Record<string, unknown>>;
export interface PageDetail extends PageSummary {
  /** Text der Textblöcke für alle (für ältere Apps), Bilder als Adressen */
  body: string;
  /** Inhalt aus Blöcken, nur die für die Person sichtbaren; fehlt bei älteren Servern */
  blocks?: Block[];
  /** Fehlt etwas in der Sprache der App: all (nichts übersetzt) oder some; dann steht dort Deutsch */
  untranslated?: 'all' | 'some';
  /** Nur mit pageSource: Fassungen je weiterer Sprache zum Bearbeiten */
  translations?: Record<string, { title: string; blocks: BlockTranslation }>;
}
export type PageInput = {
  title?: string;
  audience?: PageAudience;
  body?: string;
  blocks?: BlockInput[];
  updated_at?: string;
  /** Fassungen je weiterer Sprache ('' löscht ein Feld) */
  translations?: Record<string, { title?: string; blocks?: BlockTranslation }>;
};

/** Vorgefertigte Blöcke (eigene Seiten): all für alle, die den Inhalt sehen; members nur für Mitglieder. */
export type BlockAudience = 'all' | 'members';
interface BlockBase {
  id: string;
  audience: BlockAudience;
}
export interface TextBlock extends BlockBase {
  type: 'text';
  /** Formatierter Text (bereinigt), Bilder als Adressen */
  html: string;
}
export type CountdownDesign = 'card' | 'boxes' | 'sheet' | 'line' | 'flip' | 'rings' | 'banner';
export type CountdownUnit = 'day' | 'hour' | 'minute' | 'second';
export interface CountdownBlock extends BlockBase {
  type: 'countdown';
  title: string;
  /** date: freies Datum; event: Termin aus dem Bereich Termine */
  source: 'date' | 'event';
  date?: string;
  time?: string | null;
  end_date?: string | null;
  end_time?: string | null;
  event_id?: number;
  /** Titel des Termins; null, wenn er fehlt oder nicht sichtbar ist */
  event_title?: string | null;
  running_text: string;
  after: 'text' | 'hide';
  after_text: string;
  /** Aussehen: card (Karte, Vorgabe), boxes (Kästen), sheet (Kalenderblatt), line (eine Zeile), flip (Klappzahlen),
   * rings (Kreise), banner (Banner mit Foto); fehlt bei älteren Servern */
  design?: CountdownDesign;
  /** Gewählte Angaben (Tage, Stunden, Minuten, Sekunden); null oder fehlt: automatisch immer zwei passende */
  units?: CountdownUnit[] | null;
  /** Nur bei rings: each = ein Kreis je Angabe, one = ein Kreis für alles */
  ring?: 'each' | 'one';
  /** Startzeitpunkt der Kreise (Pflicht bei rings), Datum JJJJ-MM-TT und Uhrzeit HH:MM in der Zeitzone der Installation */
  from_date?: string | null;
  from_time?: string | null;
  /** Startzeitpunkt der Kreise in UTC (vom Server berechnet) */
  from_at?: string | null;
  /** Nur bei banner: hochgeladenes Foto (Kennung im Bildspeicher) oder Foto aus der Galerie; eines davon */
  image?: string | null;
  photo_id?: number | null;
  /** Adresse des Banner-Fotos für den Lesenden; null ohne Recht darauf (dann die Hauptfarbe) */
  image_url?: string | null;
  /** Beginn und Ende in UTC (vom Server berechnet); starts_at null: wie nach dem Ende */
  starts_at: string | null;
  ends_at: string | null;
  /** Zeitzone der Installation (z. B. Europe/Berlin): Restzeit nach Kalender in dieser Zone; fehlt in der Vorschau */
  timezone?: string;
}
/** Knopf mit Link: https:, mailto:, tel: oder eine Seite der App (#/…) */
export interface ButtonBlock extends BlockBase {
  type: 'button';
  label: string;
  url: string;
  style: 'primary' | 'secondary';
}
/** Termin im Block „Nächste Termine“ (wie PublicEvent, ohne Beschreibung) */
export interface BlockEvent {
  id: number;
  title: string;
  start_date: string;
  start_time: string | null;
  end_date: string | null;
  end_time: string | null;
  all_day: boolean;
  start: string;
  end: string;
  location: string;
}
/** Nächste Termine: die nächsten count ab heute (vom Server, immer aktuell; leer ohne Recht auf Termine) */
export interface EventsBlock extends BlockBase {
  type: 'events';
  title: string;
  count: number;
  events: BlockEvent[];
}
/** Person im Block „Ansprechpartner“: E-Mail und Handynummer nur mit view_personal */
export interface BlockContact {
  name: string;
  photo_url: string | null;
  email?: string;
  phone?: string;
}
/** Ansprechpartner: ausgewählte Ämter mit den Inhabern ihrer laufenden Amtszeit (vom Server) */
export interface ContactsBlock extends BlockBase {
  type: 'contacts';
  title: string;
  office_ids: number[];
  /** holder_title: Einzahl des Amts wie in GET /offices, fehlt bei älteren Servern */
  offices: { id: number; title: string; holder_title?: string | null; holders: BlockContact[] }[];
}
/** Hinweis-Kasten: kurzer reiner Text, farbig */
export interface NoticeBlock extends BlockBase {
  type: 'notice';
  title: string;
  text: string;
  tone: 'info' | 'warning' | 'success';
}
/** Trennlinie oder Abstand */
export interface DividerBlock extends BlockBase {
  type: 'divider';
  style: 'line' | 'space';
}
/** Ablauf/Zeitplan: Zeit (freier kurzer Text) und Programmpunkt */
export interface ScheduleBlock extends BlockBase {
  type: 'schedule';
  title: string;
  items: { time: string; text: string }[];
}
/** Zahlen/Fakten: Wert und Bezeichnung nebeneinander */
export interface FactsBlock extends BlockBase {
  type: 'facts';
  title: string;
  items: { value: string; label: string }[];
}
export type Block =
  | TextBlock
  | CountdownBlock
  | ButtonBlock
  | EventsBlock
  | ContactsBlock
  | NoticeBlock
  | DividerBlock
  | ScheduleBlock
  | FactsBlock
  | PollBlock
  | AlbumBlock
  | DocumentBlock
  | SponsorsBlock
  | MapBlock
  | ImageBlock;
/** Eigenes Bild (nicht aus der Galerie), hochgeladen über POST /rich-images; url null nur für die Pflege, wenn es fehlt */
export interface ImageBlock extends BlockBase {
  type: 'image';
  image: string;
  alt: string;
  caption: string;
  size: 'small' | 'medium' | 'full';
  url: string | null;
  width: number;
  height: number;
}
/** Karte zur Anfahrt: Ort als Text, die App öffnet ihn in der Karten-App des Geräts */
export interface MapBlock extends BlockBase {
  type: 'map';
  title: string;
  place: string;
}
/** Dokument zum Herunterladen (vom Server); null nur für die Pflege, wenn es fehlt oder nicht sichtbar ist */
export interface DocumentBlock extends BlockBase {
  type: 'document';
  document_id: number;
  document: { id: number; title: string; ext: string; kind: 'pdf' | 'image' | 'file'; size: number; date: string; url: string } | null;
}
/** Sponsoren mit Logo und Link in ihrer Reihenfolge (vom Server) */
export interface SponsorsBlock extends BlockBase {
  type: 'sponsors';
  title: string;
  sponsors: Sponsor[];
}
/** Umfrage einbinden: Stand der Umfrage (vom Server); null nur für die Pflege, wenn sie fehlt */
export interface PollBlock extends BlockBase {
  type: 'poll';
  poll_id: number;
  poll: { id: number; title: string; status: 'running' | 'ended'; ends_at: string | null; has_voted: boolean } | null;
}
/** Album: einige Bilder mit Weg zum Album (vom Server); null nur für die Pflege, wenn es nichts zu sehen gibt */
export interface AlbumBlock extends BlockBase {
  type: 'album';
  album_id: number;
  count: number;
  album: {
    id: number;
    title: string;
    year: string;
    total: number;
    photos: { id: number; thumb: string; large: string; width: number; height: number }[];
  } | null;
}
/** Zum Speichern: wie gelesen, ohne die vom Server berechneten Felder (werden ignoriert). */
export type BlockInput =
  | (Omit<TextBlock, 'id'> & { id?: string })
  | (Omit<CountdownBlock, 'id' | 'starts_at' | 'ends_at' | 'event_title' | 'from_at' | 'image_url'> & { id?: string })
  | (Omit<ButtonBlock, 'id'> & { id?: string })
  | (Omit<EventsBlock, 'id' | 'events'> & { id?: string })
  | (Omit<ContactsBlock, 'id' | 'offices'> & { id?: string })
  | (Omit<NoticeBlock, 'id'> & { id?: string })
  | (Omit<DividerBlock, 'id'> & { id?: string })
  | (Omit<ScheduleBlock, 'id'> & { id?: string })
  | (Omit<FactsBlock, 'id'> & { id?: string })
  | (Omit<PollBlock, 'id' | 'poll'> & { id?: string })
  | (Omit<AlbumBlock, 'id' | 'album'> & { id?: string })
  | (Omit<DocumentBlock, 'id' | 'document'> & { id?: string })
  | (Omit<SponsorsBlock, 'id' | 'sponsors'> & { id?: string })
  | (Omit<MapBlock, 'id'> & { id?: string })
  | (Omit<ImageBlock, 'id' | 'url' | 'width' | 'height'> & { id?: string });

/** Einstellungen → Navigation (Issue #277): gespeicherte Navigation und was der Server erlaubt. */
export interface NavigationAdmin {
  navigation: NavigationSetting | null;
  /** Leiste für Gäste; null = dieselbe wie für Angemeldete; fehlt bei älteren Servern */
  guest_navigation?: NavigationSetting | null;
  /** Issue #362: eigene Namen und Symbole, Startseiten, Namen in der Leiste */
  names: NavNames;
  start: NavStart;
  show_labels: boolean;
  /** Reihenfolge in „Intern“ der Standardnavigation und der Verwaltung; fehlen bei älteren Servern */
  intern_order?: string[];
  admin_order?: AdminOrder | [];
  targets: string[];
  icons: string[];
  max_menu_items: number;
  label_max: number;
}

export interface MaintenanceInfo {
  on: boolean;
  reason: string;
  since: number;
}

export interface MaintenanceState extends MaintenanceInfo {
  log: { at: number; by: number; by_name: string; on: boolean; reason: string }[];
}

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

declare global {
  interface Window {
    KOMPANIE_CONFIG?: AppConfig;
  }
}

export const config: AppConfig | undefined = window.KOMPANIE_CONFIG;

// Namen in der Sprache der App (Plan „Mehrsprachigkeit“): Die Seite bringt /config so mit, wie der Server sie beim Laden
// kannte; die Sprache am Gerät kennt er nicht. Rollen daher hier: eingetragener Name, sonst übersetzte Vorgabe.
setNameTranslations(config?.name_translations);
for (const r of config?.roles ?? []) r.label = nameIn('role', r.key, presetRoleLabel(r.key, r.label));

/** Bereich mit Schalter für die Ersteinrichtung und die Einstellungen der Admins. */
export interface FeatureInfo {
  key: Feature;
  label: string;
  description: string;
  enabled: boolean;
  requires: Feature[];
  /** null = braucht keine Einrichtung */
  configured: boolean | null;
  /** Abschnitt der Einstellungen bzw. Schritt der Ersteinrichtung, z. B. „kalender“ */
  setup: string | null;
}

export const CONFIG_CHANGED = 'kompanie-config-changed';

/**
 * Übernimmt geänderte Bereiche in die geladene Konfiguration (wie /config: an und eingerichtet)
 * und sagt der App, dass sie Tabs und Ansichten neu bestimmen soll.
 */
export function applyFeatures(list: FeatureInfo[]): void {
  if (!config) return;
  for (const f of list) config.features[f.key] = f.enabled && f.configured !== false;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Übernimmt den Vorlauf der anstehenden Geburtstage in die geladene Konfiguration (nach dem Speichern). */
export function applyBirthdayUpcomingDays(days: number): void {
  if (!config) return;
  config.birthdays = { upcomingDays: days };
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Übernimmt die gespeicherte Navigation in die geladene Konfiguration und baut die Tab-Leiste neu. */
export function applyNavigation(next: Pick<NavigationAdmin, 'navigation' | 'guest_navigation' | 'intern_order' | 'admin_order'>): void {
  if (!config) return;
  config.navigation = next.navigation;
  config.navigation_guest = next.guest_navigation ?? null;
  config.navigation_intern_order = next.intern_order;
  config.admin_order = next.admin_order;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Zahl der offenen Anfragen auf einen Zugang (Issue #314) nach dem Freigeben oder Ablehnen: Zähler in der Verwaltung. */
export function applyPendingRegistrations(count: number): void {
  if (!config || config.pendingRegistrations == null || config.pendingRegistrations === count) return;
  config.pendingRegistrations = count;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/**
 * Zahl der Anwärter, die die Voraussetzung für die Aufnahme erfüllen, und (soon) derer kurz davor (Kachel „Aufnahmen“).
 * Ohne soon bleibt die zweite Zahl, wie sie ist.
 */
export function applyAdmissionsDue(count: number, soon?: number): void {
  if (!config || config.admissionsDue == null) return;
  const nextSoon = soon ?? config.admissionsSoon;
  if (config.admissionsDue === count && config.admissionsSoon === nextSoon) return;
  config.admissionsDue = count;
  if (nextSoon != null) config.admissionsSoon = nextSoon;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Listen zum Ausfüllen nach einem Eintrag neu zählen (Kachel „Listen“): offen ist, was die Übersicht so meldet. */
export function applyListsToFill(lists: number, open: number): void {
  const now = config?.listsToFill;
  if (!config || now == null || (now.lists === lists && now.open === open)) return;
  config.listsToFill = { lists, open };
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Eigene kommende Arbeitsdienste neu zählen (Kachel „Arbeitsdienste“ unter Intern), z. B. nach dem Melden. */
export function applyWorkDuties(duties: WorkDuty[]): void {
  const mine = duties.filter((d) => d.mine && !d.mine.cancelled && !d.past).length;
  if (!config || config.workDuties == null || config.workDuties.mine === mine) return;
  config.workDuties = { mine };
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Zahl der offenen Jubiläen im laufenden Jahr (Kachel „Jubiläen“) nach dem Abhaken oder Ändern der Stufen. */
export function applyJubileesDue(count: number): void {
  if (!config || config.jubileesDue == null || config.jubileesDue === count) return;
  config.jubileesDue = count;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Zahl der offenen Fehlermeldungen nach dem Schließen oder Weiterleiten: Zähler in der Verwaltung. */
export function applyOpenReports(count: number): void {
  if (!config || config.openReports == null || config.openReports === count) return;
  config.openReports = count;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Übernimmt den Haken „Einreichen erlauben“ der Galerie in die geladene Konfiguration (nach dem Speichern). */
export function applyGallerySubmissions(enabled: boolean): void {
  if (!config || config.gallerySubmissions === enabled) return;
  config.gallerySubmissions = enabled;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Darf, wer submit_gallery hat, gerade einreichen? Ältere Server kennen den Haken nicht (dann ja). */
export function gallerySubmissionsOpen(): boolean {
  return config?.gallerySubmissions !== false;
}

/** Übernimmt den Schalter „Zu- und Absagen“ des Kalenders in die geladene Konfiguration (nach dem Speichern). */
export function applyEventResponses(enabled: boolean): void {
  if (!config || config.eventResponses === enabled) return;
  config.eventResponses = enabled;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Sind Zu- und Absagen bei Terminen eingeschaltet? Ältere Server kennen den Schalter nicht (dann ja). */
export function eventResponsesOn(): boolean {
  return config?.eventResponses !== false;
}

/** Eingerichtete Terminarten (Einstellungen → Kalender); leer bei älteren Servern. */
export function eventKinds(): string[] {
  return config?.eventKinds ?? [];
}

/** Terminarten, die nicht als Schild neben dem Titel des Termins stehen; leer bei älteren Servern (dann alle). */
export function eventKindsHidden(): string[] {
  return config?.eventKindsHidden ?? [];
}

/** Steht diese Art als Schild neben dem Titel des Termins? */
export function eventKindTag(kind: string | null | undefined): boolean {
  return !!kind && !eventKindsHidden().includes(kind);
}

/** Übernimmt die Terminarten (und die ohne Schild) in die geladene Konfiguration (nach dem Speichern). */
export function applyEventKinds(kinds: string[], hidden?: string[]): void {
  if (!config) return;
  config.eventKinds = kinds;
  if (hidden !== undefined) config.eventKindsHidden = hidden;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Übernimmt die Einstellung „Zugang beantragen“ in die geladene Konfiguration (nach dem Speichern). */
export function applyRegistration(enabled: boolean): void {
  if (!config) return;
  config.registration = enabled;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Übernimmt den Wartungsmodus in die geladene Konfiguration (nach dem Schalten oder einer 503 `maintenance`). */
export function applyMaintenance(m: MaintenanceInfo): void {
  if (!config) return;
  config.maintenance = { on: m.on, reason: m.reason, since: m.since };
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Art eines übersetzbaren Namens (wie TranslationService::KINDS) */
export type TranslationKind = NameKind | ContentKind | BlocksKind;
/** Inhalte aus Blöcken (TranslationOverview::BLOCKS): je Inhalt ein Eintrag mit Stand, übersetzt Block für Block */
export type BlocksKind = 'page' | 'board';
/** Inhalte mit einfachen Feldern in der Übersicht der Übersetzungen (TranslationOverview::CONTENT) */
export type ContentKind = 'event' | 'calendar_entry' | 'poll' | 'document' | 'document_category' | 'album';

/** Ein übersetzbarer Name (GET /admin/translations) */
export interface TranslationItem {
  kind: TranslationKind;
  ref: string;
  field: string;
  /** Text der Basissprache */
  source: string;
  /** Eingetragene Übersetzung ('' ohne) */
  text: string;
  /** Was Leser ohne Eintrag sehen (übersetzte Vorgabe oder der Text der Basissprache) */
  fallback: string;
  max: number;
  /** Nur bei Inhalten: deutscher Titel (bei Terminen mit Datum), Name des Felds, mehrzeilig */
  context?: string;
  label?: string;
  multiline?: boolean;
  /** Nur bei Inhalten aus Blöcken: übersetzbare Felder samt Titel, davon übersetzt */
  total?: number;
  done?: number;
}

export interface TranslationOverview {
  locale: Locale;
  source_locale: Locale;
  groups: { kind: TranslationKind; items: TranslationItem[] }[];
}

export interface RoleInfo {
  key: Level;
  label: string;
  points_factor: number;
  /** Als Zusatzrolle vergebbar (eigene Rollen, nicht Gast, Mitglied, Admin; Issue #66) */
  extra?: boolean;
  /** Gehört zur Kompanie (Recht member, nicht Admin): nur dazu gibt es Zusatzrollen; fehlt bei älteren Servern */
  company?: boolean;
  /** Beim Anlegen von Konten wählbar (Mitglied immer, eigene Rollen nach Einstellung) */
  new_accounts?: boolean;
  /** Wer Mitglieder anlegen darf, macht Personen dieser Rolle zum Mitglied (z. B. Anwärter) */
  promotable?: boolean;
}

/** Für Einstellungen → Rollen (nur Admins). */
export interface RoleAdmin extends RoleInfo {
  capabilities: Capability[];
  /** Personen mit dieser Rolle, als Grundrolle oder als Zusatzrolle */
  users: number;
  /** Davon als Zusatzrolle */
  extra_users?: number;
  system: boolean;
  deletable: boolean;
  /** Anwärter-Rolle (als Grund- oder Zusatzrolle, Aufnahmen); fehlen bei älteren Servern */
  admission_extra?: boolean;
  /** Voraussetzung für die Aufnahme: Teilnahmen an Terminen dieser Art (null: keine) … */
  admission_kind?: string | null;
  admission_count?: number;
  /** … und Mindestdauer als Anwärter in Monaten (0: keine); 0/null, wenn admission_rule mehr ausdrückt */
  admission_months?: number;
  /** Voraussetzung als Baum aus UND/ODER-Gruppen (fehlt bei älteren Servern) */
  admission_rule?: AdmissionRuleNode;
}

export type RoleInput = {
  label?: string;
  capabilities?: Capability[];
  points_factor?: number | string;
  new_accounts?: boolean;
  promotable?: boolean;
  admission_extra?: boolean;
  admission_kind?: string | null;
  admission_count?: number | string;
  admission_months?: number | string;
  admission_rule?: AdmissionRuleNode;
};

/** Voraussetzung für die Aufnahme (Server: Domain\AdmissionRule): Gruppen mit UND/ODER, beliebig tief. */
export type AdmissionRuleNode =
  | { type: 'group'; op: 'and' | 'or'; items: AdmissionRuleNode[] }
  | { type: 'attendance'; kind: string; count: number }
  | { type: 'duration'; months: number };

/** Ausgewertete Voraussetzung einer Person: jeder Knoten mit Stand, Gruppen mit ihren ausgewerteten items. */
export interface AdmissionRuleResult {
  type: 'group' | 'attendance' | 'duration';
  status: 'fulfilled' | 'open' | 'unknown';
  /** Tag, an dem der Knoten erfüllt wurde */
  on: string | null;
  op?: 'and' | 'or';
  items?: AdmissionRuleResult[];
  kind?: string;
  count?: number;
  attended?: number;
  missing?: number;
  months?: number;
  /** Dauer: Tag, ab dem sie erfüllt ist (null ohne „Anwärter seit“) */
  due?: string | null;
  /** erfüllt oder bald erfüllt (höchstens 1 Teilnahme fehlt bzw. Dauer in höchstens 30 Tagen); fehlt bei älteren Servern */
  soon?: boolean;
}

/** Stand eines Anwärters für die Aufnahme als Mitglied (GET /admissions, Mitgliedsseite). */
export interface Admission {
  id: number;
  name: string;
  /** Bezeichnung und Schlüssel der Anwärter-Rolle */
  role: string;
  role_key: Level;
  /** base: Grundrolle wird Mitglied; extra: die Zusatzrolle wird entfernt */
  way: 'base' | 'extra';
  /** Anwärter seit (JJJJ-MM-TT); null, wenn unbekannt */
  since: string | null;
  kind: string | null;
  /** Nötige Teilnahmen (0: keine) und Mindestdauer in Monaten (0: keine) */
  count: number;
  months: number;
  attended: number;
  missing: number;
  /** Tag, ab dem die Mindestdauer erfüllt ist */
  months_on: string | null;
  /** Tag, an dem alles erfüllt war */
  fulfilled_on: string | null;
  /** fulfilled: erfüllt; open: noch nicht; none: Rolle ohne Voraussetzung */
  status: 'fulfilled' | 'open' | 'none';
  /** Noch nicht erfüllt, aber kurz davor („Bald erfüllt“); fehlt bei älteren Servern */
  soon?: boolean;
  /** Ausgewertete Voraussetzung (null ohne; fehlt bei älteren Servern) */
  result?: AdmissionRuleResult | null;
}

export const roleInfo = (level: Level): RoleInfo | undefined => config?.roles?.find((r) => r.key === level);

/**
 * Rollen, die der angemeldete Benutzer neuen Konten geben darf (create_roles vom Server: Mitglied, die Rollen für neue
 * Konten und, wer Rollen vergeben darf, die Rollen, die er vergeben dürfte), in der Reihenfolge der Rollen. Ältere
 * Server ohne create_roles: Mitglied und die freigegebenen eigenen Rollen.
 */
export const newAccountRoles = (): RoleInfo[] => {
  const allowed = config?.user?.create_roles;
  return (config?.roles ?? []).filter((r) => (allowed ? allowed.includes(r.key) : r.key === 'member' || r.new_accounts));
};

/** Zusatzrollen, die der angemeldete Benutzer neuen Konten mit der Grundrolle base geben darf (leer: keine Auswahl). */
export const newAccountExtraRoles = (base: Level): RoleInfo[] => {
  const allowed = config?.user?.create_extra_roles ?? [];
  if (!roleInfo(base)?.company) return [];
  return (config?.roles ?? []).filter((r) => r.extra && r.key !== base && allowed.includes(r.key));
};

/** Rollen, die neue Konten über die Freigabe in Einstellungen → Rollen bekommen können (Mitglied und „für neue Konten“). */
export const registrationRoles = (): RoleInfo[] => (config?.roles ?? []).filter((r) => r.key === 'member' || r.new_accounts);

export const levelLabel = (level: Level): string =>
  roleInfo(level)?.label ?? (brand.labels.roles as Record<string, string | undefined>)[level] ?? level;

/** Überschrift für die Neuigkeiten: Standardbezeichnung „News“ ausgeschrieben, eigene Bezeichnungen unverändert. */
export const newsTitle = (): string => (brand.labels.sections.news === 'News' ? t('Neuigkeiten') : brand.labels.sections.news);

/** Punktefaktor der Rolle (1 ohne Angabe). */
export const roleFactor = (level: Level): number => roleInfo(level)?.points_factor ?? 1;

/** Punktefaktor einer Person: der kleinste ihrer Rollen, Grundrolle und Zusatzrollen (wie der Server, Issue #66). */
export const personFactor = (p: { level: Level; extra_roles?: Level[] }): number =>
  Math.min(roleFactor(p.level), ...(p.extra_roles ?? []).map(roleFactor));

/** Alle Rollen einer Person zum Anzeigen: Grundrolle, dahinter die Zusatzrollen. */
export const roleLabels = (p: { level: Level; extra_roles?: Level[] }): string =>
  [p.level, ...(p.extra_roles ?? [])].map(levelLabel).join(', ');

/** Nach dem Schalten von Bereichen: Standardrollen können dazugekommen oder weggefallen sein. */
export async function refreshRoles(): Promise<RoleAdmin[] | null> {
  try {
    const list = await api.roles();
    applyRoles(list);
    return list;
  } catch {
    return null; // z. B. offline; beim nächsten Laden stimmt es wieder
  }
}

/** Übernimmt geänderte Rollen in die geladene Konfiguration (Bezeichnungen überall in der App). */
export function applyRoles(list: RoleAdmin[]): void {
  if (!config) return;
  config.roles = list.map(({ key, label, points_factor, system, new_accounts, promotable, capabilities }) => ({
    key,
    label,
    points_factor,
    extra: !system,
    company: key !== 'admin' && capabilities.includes('member'),
    new_accounts,
    promotable,
  }));
  // Admins dürfen beim Anlegen jede Rolle vergeben (Admin nur in der eigenständigen Version): neue Rollen gleich mit.
  if (config.user?.level === 'admin' && config.user.create_roles) {
    config.user.create_roles = list.map((r) => r.key).filter((k) => k !== 'admin' || config?.variant === 'standalone');
    config.user.create_extra_roles = list.filter((r) => !r.system).map((r) => r.key);
  }
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Darf der angemeldete Benutzer das? Ohne Anmeldung gelten die Rechte der Rolle Gast (guestCapabilities). */
export const can = (cap: Capability): boolean =>
  !!(config?.user ? config.user.capabilities.includes(cap) : (config?.guestCapabilities ?? FORMER_PUBLIC).includes(cap));

/** Was ohne Anmeldung zu sehen war, bevor es sich einstellen ließ (wie Roles::PUBLIC_DEFAULTS im Kern). */
const FORMER_PUBLIC: Capability[] = ['view_events', 'view_news', 'view_gallery', 'view_directory', 'view_offices', 'view_former'];

export const isMember = (): boolean => can('member');

export interface Me {
  id: number;
  name: string;
  level: Level;
  extra_roles?: Level[];
  points: number;
  open_cents: number;
  /** Eigener Dienstgrad (mit Bereich Dienstgrade) */
  rank?: RankRef | null;
  /** Eigene Titel (mit Bereich Titel), in der Reihenfolge der Titelliste */
  titles?: TitleRef[];
}

export interface PointEntry {
  id: number;
  user_id: number;
  /** zählt: gebuchte Punkte × Faktor der Rolle */
  points: number;
  base_points?: number;
  factor?: number;
  reason: string;
  catalog_id: number | null;
  date: string;
  created_by_name: string | null;
}

export interface Penalty {
  id: number;
  user_id: number;
  amount_cents: number;
  reason: string;
  date: string;
  status: 'open' | 'paid';
  paid_at: string | null;
  created_by_name: string | null;
}

/** Offene Strafe für die Liste aller offenen (Verwaltung) */
export interface OpenPenalty extends Penalty {
  user_name: string | null;
}

/** Persönliche Angaben: eigene (Meins → Konto) und in der Verwaltung mit view_personal */
export interface PersonalInfo {
  email: string;
  phone: string;
  /** null, wenn keine hinterlegt ist; fehlt bei älteren Servern */
  address?: Address | null;
}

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

/** Eigene Kontaktangaben (Meins → Konto) */
export type OwnAccount = PersonalInfo;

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

export interface CatalogItem {
  id: number;
  title: string;
  points: number;
  active: boolean;
  sort: number;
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

export interface NewsItem {
  id: string;
  title: string;
  date: string;
  excerpt: string;
  image: string | null;
  /** Adresse auf der Webseite; leer bei Beiträgen, die in der App geschrieben wurden */
  link: string;
  content?: string;
  /** News in der App: Inhalt aus Blöcken, nur die für die Person sichtbaren; fehlt bei anderen Quellen und älteren Servern */
  blocks?: Block[];
  /** News in der App: Titelbild (Issue #351), groß oben im Beitrag; fehlt bei anderen Quellen und älteren Servern */
  cover?: string | null;
  /** Kennung des Titelbilds, zum Bearbeiten */
  cover_uid?: string | null;
  /** Nur für die Pflege der News in der App (manage_news): Stand für das Speichern (409 conflict) */
  updated_at?: string | null;
  updated_by_name?: string | null;
  /** Beiträge der WordPress-Seite, nur mit manage_news: Adresse im Editor von WordPress; fehlt sonst */
  edit_url?: string | null;
  /** Fehlt etwas in der Sprache der App, all oder some (dann steht dort Deutsch); Beiträge der Webseite: ohne Übersetzung
   * in Polylang, andere Webseite oder RSS immer all */
  untranslated?: 'all' | 'some';
  /** Nur mit newsSource: Fassungen je weiterer Sprache zum Bearbeiten */
  translations?: Record<string, { title: string; blocks: BlockTranslation }>;
}

/** Beitrag der News in der App: Titel und formatierter Text (RichText mit Bildern). */
export interface NewsInput {
  title?: string;
  body?: string;
  blocks?: BlockInput[];
  /** Titelbild: Kennung aus POST /rich-images oder cover_uid; null entfernt es (Issue #351) */
  cover?: string | null;
  updated_at?: string | null;
  /** Fassungen je weiterer Sprache ('' löscht ein Feld) */
  translations?: Record<string, { title?: string; blocks?: BlockTranslation }>;
}

/** In der App änderbar? Ältere Server liefern kein editable: dann nur Alben der App bzw. hochgeladene Bilder. */
export function albumEditable(a: { source?: 'app' | 'drive'; editable?: boolean }): boolean {
  return a.editable ?? a.source === 'app';
}

export function photoEditable(p: { upload?: boolean; editable?: boolean }): boolean {
  return p.editable ?? !!p.upload;
}

export interface GalleryAlbumSummary {
  id: number;
  title: string;
  /** Album der App (in der App änderbar) oder aus Google Drive; fehlt bei älteren Servern */
  source?: 'app' | 'drive';
  /** in der App änderbar (Alben der App, mit Drive als Ablage auch aus Drive); fehlt bei älteren Servern */
  editable?: boolean;
  /** Bilder und Videos zusammen */
  count: number;
  /** davon Videos; fehlt bei älteren Servern */
  video_count?: number;
  intern_count: number;
  cover: string | null;
}

export interface GalleryYear {
  year: string;
  albums: GalleryAlbumSummary[];
}

export interface GalleryPhoto {
  id: number;
  /** fehlt bei älteren Servern (dann ein Bild) */
  type?: 'image' | 'video';
  /** Vorschaubild; bei Videos '' ohne Vorschaubild */
  thumb: string;
  large: string;
  /** Video: Adresse zum Abspielen (Ausschnitte aus Drive), Dateityp und Dauer in Sekunden (0 unbekannt) */
  video?: string;
  mime?: string;
  duration?: number;
  /** Originalauflösung für die Großansicht: wird nach large nachgeladen; 404, wenn es sie nicht gibt (large bleibt) */
  original?: string;
  width: number;
  height: number;
  intern: boolean;
  /** in der App hochgeladen: intern/öffentlich lässt sich in der App umstellen (aus Drive nur über den Ordner); fehlt bei älteren Servern */
  upload?: boolean;
  /** in der App verschieben, intern stellen und löschen (mit Drive als Ablage auch Bilder aus Drive); fehlt bei älteren Servern */
  editable?: boolean;
  name: string;
  /** false: noch nicht aufbereitet; die Adressen erzeugen das Bild oder liefern vorerst einen Platzhalter */
  ready: boolean;
}

export interface GalleryAlbum {
  id: number;
  title: string;
  year: string;
  /** Album der App (in der App änderbar) oder aus Google Drive; fehlt bei älteren Servern */
  source?: 'app' | 'drive';
  /** in der App änderbar; fehlt bei älteren Servern */
  editable?: boolean;
  /** Knöpfe zum Herunterladen zeigen (je Bild in der Großansicht, das Album als ZIP); fehlt bei älteren Servern */
  downloads?: boolean;
  /** In der App gewähltes Titelbild der Übersicht, wenn hier zu sehen; null: automatisch; fehlt bei älteren Servern */
  cover_id?: number | null;
  photos: GalleryPhoto[];
}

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
  /** Eintritt als JJJJ-MM-TT oder JJJJ (ohne view_accounts nur, soweit die Person ihn zeigt; leer ohne, fehlt bei älteren Servern) */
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
  /** Eintrittsjahr, soweit die Person es dem Betrachter zeigt (fehlt bei Ehemaligen: Sie haben joined_year) */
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

/** Eintritt eines aktiven Mitglieds mit der Anzeige auf seiner Seite (dort steht er, wie er eingetragen ist). */
export interface JoinYear {
  year: number;
  /** JJJJ-MM-TT oder nur das Jahr JJJJ; fehlt bei älteren Servern (nur year) */
  date?: string;
  /** Wem die Person den Eintritt auf ihrer Seite zeigt; fehlt in den Mitgliedsdetails ohne view_accounts */
  profile?: ProfileVisibility;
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
  /** Eintritt: mit view_accounts samt Anzeige, sonst nur, soweit die Person ihn zeigt (null ohne sichtbaren Eintrag) */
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

/** Eintrag im Inventar (Issue #6): ein Ort je Eintrag. */
export interface InventoryItem {
  id: number;
  /** Material der Materialliste (Bezeichnung, Einheit und Kategorie gelten für alle Orte) */
  material_id: number | null;
  title: string;
  quantity: number;
  unit: string | null;
  location: string;
  category: string | null;
  note: string | null;
  created_by_name: string | null;
  created_at: string;
  updated_by_name: string | null;
  updated_at: string;
}

/** Ein Material der Materialliste im Inventar. */
export interface InventoryMaterial {
  id: number;
  title: string;
  unit: string | null;
  category: string | null;
}

/** Felder zum Anlegen und Ändern; Mengen auch als Text mit Komma. Anlegen mit material_id oder title (+ unit, category). */
export interface InventoryInput {
  material_id?: number;
  title?: string;
  quantity?: number | string;
  location?: string;
  unit?: string;
  category?: string;
  note?: string;
  reason?: string;
}

export type InventoryChange = { old: string | number | null; new: string | number | null };

export interface InventoryMove {
  from: string;
  to: string;
  quantity: number;
  source_id: number;
  target_id: number;
  source_removed?: boolean;
}

/** Ausgegebene Ausrüstung (Issue #575): Material aus dem Inventar bei einer Person. */
export interface InventoryIssue {
  id: number;
  item_id: number;
  material_id: number | null;
  /** null: Konto gelöscht (name ist der gespeicherte Name) */
  user_id: number | null;
  name: string;
  deleted: boolean;
  title: string;
  category: string | null;
  unit: string | null;
  /** Ort, von dem es ausgegeben wurde (Vorgabe beim Zurücknehmen) */
  location: string;
  quantity: number;
  issued_on: string;
  note: string | null;
  issued_by_name: string | null;
  /** Aus dieser Vormerkung ausgegeben (sonst null) */
  reservation_id?: number | null;
  /** Zurück bis (letzter Tag der Vormerkung), sonst null */
  due_on?: string | null;
  /** Rückgabedatum vorbei */
  overdue?: boolean;
}

/**
 * Vormerkung: Material für eine Person an ganzen Tagen. state: reserved (kommt noch), due (heute abzuholen), expired
 * (nicht abgeholt), issued (ausgegeben, noch nicht ganz zurück), returned, cancelled.
 */
export interface InventoryReservation {
  id: number;
  material_id: number;
  user_id: number | null;
  name: string;
  deleted: boolean;
  title: string;
  category: string | null;
  unit: string | null;
  quantity: number;
  starts_on: string;
  ends_on: string;
  note: string | null;
  state: 'reserved' | 'due' | 'expired' | 'issued' | 'returned' | 'cancelled';
  overdue: boolean;
  issues: { id: number; item_id: number; location: string; quantity: number }[];
  created_by_name: string | null;
  created_at: string;
}

export interface InventoryReservationInput {
  material_id?: number;
  user_id?: number;
  quantity?: number | string;
  starts_on?: string;
  ends_on?: string;
  note?: string;
}

/** Ausgeben bzw. Zurücknehmen im Verlauf (changes.issue / changes.return) */
export interface InventoryIssueLog {
  issue_id: number;
  user_id: number | null;
  name: string;
  quantity: number;
  date?: string;
  note?: string;
}

export interface InventoryLogEntry {
  id: number;
  item_id: number;
  action: 'create' | 'update' | 'move' | 'delete' | 'issue' | 'return';
  changes: Partial<Record<'title' | 'quantity' | 'unit' | 'location' | 'category' | 'note', InventoryChange>> & {
    move?: InventoryMove;
    issue?: InventoryIssueLog;
    return?: InventoryIssueLog;
  };
  reason: string | null;
  title: string;
  unit: string | null;
  location: string;
  user_id: number;
  user_name: string | null;
  created_at: string;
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

export interface Rank {
  id: number;
  title: string;
  sort: number;
  /** Punkteschwelle (null = ohne); wirkt nur mit dem Bereich Punkte, Mitglieder sehen sie nur dann */
  min_points: number | null;
  active: boolean;
  /** Abzeichen (Issue #17): Adresse mit s=128, siehe badgeSrc(); null ohne */
  badge_url: string | null;
  /** Wie viele Mitglieder ihn haben (nur in der Pflege) */
  assigned?: number;
  /** Format des Abzeichens (nur in der Pflege) */
  badge_type?: 'png' | 'jpg' | 'webp' | 'svg' | null;
  /** Es gibt eine PNG-Fassung für Benachrichtigungen (nur in der Pflege) */
  badge_push?: boolean;
}

/** Stand des Mailversands einer Nachricht (Issue #172, nur mit post_board). */
export interface BoardMailSummary {
  recipients: number;
  sent: number;
  failed: number;
  pending: number;
  /** nicht mehr verschickt, weil die Nachricht gelöscht wurde */
  cancelled: number;
}

/** Nachricht am Schwarzen Brett (Issue #5, Umbau #172). */
export interface BoardMessage {
  kind: 'message';
  id: number;
  /** Titel (reiner Text): Banner, Benachrichtigung, Betreff der Mail */
  title: string;
  /** Bereinigter formatierter Inhalt (HTML, Bilder mit Adresse) der Textblöcke für alle (ältere Apps) */
  text: string;
  /** Inhalt aus Blöcken, nur die sichtbaren (fehlt bei älteren Servern: text) */
  blocks?: Block[];
  /** Reiner Textauszug */
  excerpt: string;
  /** null, wenn unbekannt; „gelöschtes Konto“, wenn das Konto gelöscht wurde */
  author_name: string | null;
  created_at: string;
  /** wechselt, wenn sich Titel oder Inhalt ändern (nicht beim Enddatum) */
  updated_at: string;
  /** Sichtbar bis (standardmäßig 24 Stunden nach created_at); danach blendet die App den Eintrag aus, auch offline */
  expires_at: string;
  /**
   * Sichtbarkeit: members (intern, wer das Brett liest), public (alle, auch ohne Anmeldung), company (nur ausgewählte
   * Kompanien) oder person (nur ausgewählte Personen); fehlt bei älteren Servern (intern)
   */
  audience?: BoardAudience;
  /** nur mit post_board, bei company und person: die ausgewählten Kompanien bzw. Konten */
  audience_ids?: number[];
  /** Namen der ausgewählten Kompanien (alle, die die Nachricht lesen) bzw. Personen (nur mit post_board) */
  audience_names?: string[];
  /** Dateianhänge (fehlt bei älteren Servern) */
  attachments?: Attachment[];
  /** nur mit post_board: wer zuletzt geändert hat */
  last_edit?: { name: string | null; at: string } | null;
  /** nur mit post_board: Mailversand (null: ohne Mail) */
  mail?: BoardMailSummary | null;
  /** in der Sprache der App fehlt etwas (dann deutsch): all = nichts übersetzt, some = ein Teil */
  untranslated?: 'all' | 'some';
  /** nur mit post_board, wenn die App in einer weiteren Sprache läuft: die deutsche Fassung zum Bearbeiten */
  source?: { title: string; blocks: Block[] };
  /** nur mit post_board, wenn weitere Sprachen an sind: Fassungen je Sprache (Texte der Blöcke nach Kennung) */
  translations?: Record<string, { title: string; blocks: BlockTranslation }>;
  /** Lesebestätigung (Issue #576): nur wer mitzählt (angemeldet, liest das Brett, nicht der Verfasser): schon gelesen? */
  read?: boolean;
  /** nur Verfasser und post_board: gelesen von read der total Personen, die sie lesen dürfen (fehlt bei älteren Nachrichten) */
  reads?: { read: number; total: number };
  /** nur Verfasser und post_board: Erinnerung an alle, die noch nicht gelesen haben (null: keine) */
  reminder?: BoardReminder | null;
}

/** Erinnerung an eine Nachricht: hours nach dem Schreiben; at bis zum Versand, danach sent_at. */
export interface BoardReminder {
  hours: number;
  at: string | null;
  sent_at: string | null;
}

/** Wer eine Nachricht gelesen hat (GET /board/{id}/reads): gelesene nach Zeitpunkt, die übrigen nach Namen. */
export interface BoardReaders {
  read: { name: string | null; at: string }[];
  unread: { name: string | null }[];
  reminder: BoardReminder | null;
}

/** Abgelaufene oder gelöschte Nachricht im Verlauf (nur post_board). */
export interface BoardEnded {
  id: number;
  title: string;
  text: string;
  /** alle Blöcke (fehlt bei älteren Servern) */
  blocks?: Block[];
  excerpt: string;
  author_name: string | null;
  created_at: string;
  updated_at: string;
  expires_at: string;
  deleted_at: string | null;
  deleted_by_name: string | null;
  active: boolean;
  audience?: BoardAudience;
  audience_ids?: number[];
  audience_names?: string[];
  attachments?: Attachment[];
}

/** Sichtbarkeit einer Nachricht am Brett: intern (members), öffentlich (public), Kompanie (company) oder einzeln (person) */
export type BoardAudience = 'members' | 'public' | 'company' | 'person';

/** Auswahl beim Schreiben (GET /board/audiences, post_board) */
export interface BoardAudiences {
  /** aktive Kompanien (leer, wenn der Bereich Kompanien aus ist) */
  companies: { id: number; name: string; short_name: string }[];
  /** Personen, die das Brett lesen, nach Namen */
  people: { id: number; name: string }[];
}

export type BoardRevisionAction =
  | 'created'
  | 'title'
  | 'content'
  | 'expires'
  | 'audience'
  | 'attachments'
  | 'deleted'
  | 'mailed'
  | 'translation'
  | 'reminder'
  | 'reminded';

/** Eintrag im Verlauf einer Nachricht. before/after: Titel, Inhalt (HTML), Enddatum oder eine Momentaufnahme. */
export interface BoardRevision {
  id: number;
  action: BoardRevisionAction;
  user_name: string | null;
  at: string;
  before: unknown;
  after: unknown;
}

export interface BoardMailLogEntry {
  name: string | null;
  email: string;
  status: 'pending' | 'sent' | 'failed' | 'cancelled';
  attempts: number;
  error: string | null;
  at: string | null;
}

export interface BoardHistory {
  message: BoardEnded;
  revisions: BoardRevision[];
  mail: BoardMailSummary | null;
  mail_log: BoardMailLogEntry[];
}

export interface BoardInput {
  title: string;
  /** Inhalt aus Blöcken (hat Vorrang vor text) */
  blocks?: BlockInput[];
  /** formatierter Inhalt (HTML), ältere Form */
  text?: string;
  /** UTC (…Z); ohne Angabe 24 Stunden */
  expires_at?: string | null;
  /** ohne Angabe intern (members) */
  audience?: BoardAudience;
  /** bei company und person: ausgewählte Kompanien bzw. Konten (mindestens eine) */
  audience_ids?: number[];
  push?: boolean;
  mail?: boolean;
  /** Kennungen der Anhänge (eigene Entwürfe aus uploadAttachment) */
  attachments?: string[];
  /** Fassungen in weiteren Sprachen (leerer Titel: der deutsche) */
  translations?: Record<string, { title?: string; blocks?: BlockTranslation }>;
  /** Erinnerung nach so vielen Stunden (1–23 oder ganze Tage bis 30 × 24), vor dem Enddatum; null: keine */
  reminder_hours?: number | null;
}

/** Dateianhang (Schwarzes Brett, E-Mails): Download über url nach Anmeldung */
export interface Attachment {
  uid: string;
  name: string;
  size: number;
  mime: string;
  url: string;
}

/** Haken „E-Mail senden“ */
export interface BoardMailInfo {
  available: boolean;
  recipients: number;
  reason: string | null;
  server_max_size: number | null;
}

/** E-Mails aus der Verwaltung: Felder für Empfänger */
export type MailField = 'to' | 'cc' | 'bcc';

/** Empfänger eines Felds: Mailgruppen, Rollen, Konten und freie Adressen */
export interface MailSelection {
  groups: string[];
  roles: Level[];
  users: number[];
  emails: string[];
}

/**
 * Mailgruppe: Standardgruppen („Alle Mitglieder“, „Alle Konten“) berechnet die App und lassen sich nur umbenennen; eigene
 * bestehen aus Rollen, Konten und freien Adressen. members/with_email: erreichbare Konten (ohne Ehemalige und Gäste).
 */
export interface MailGroup {
  key: string;
  label: string;
  standard: boolean;
  roles: Level[];
  users: number[];
  emails: string[];
  members: number;
  with_email: number;
}

export type MailGroupInput = { label?: string } & Partial<Pick<MailGroup, 'roles' | 'users' | 'emails'>>;

/** Formular „E-Mail schreiben“: eingerichtet? Absender, wählbare Gruppen, Rollen und Mitglieder (ohne Adressen) */
export interface MailOptions {
  available: boolean;
  reason: string | null;
  from: string;
  from_name: string;
  groups: MailGroup[];
  roles: { key: Level; label: string; members: number; with_email: number }[];
  members: { id: number; name: string; roles: Level[]; email: boolean }[];
  server_max_size: number | null;
}

/** Wer die Mail bekäme (Bestätigung vor dem Senden) */
export interface MailPreview {
  recipients: number;
  to: number;
  cc: number;
  bcc: number;
  /** ausgewählte Konten ohne gültige Adresse */
  skipped: string[];
}

export interface MailListItem {
  id: number;
  subject: string;
  author_name: string | null;
  created_at: string;
  mail: BoardMailSummary;
}

export interface MailDetail extends MailListItem {
  text: string;
  attachments: Attachment[];
  selection: Record<
    MailField,
    {
      groups?: { key: string; label: string }[];
      roles: { key: Level; label: string }[];
      users: { id: number; name: string | null }[];
      emails: string[];
    }
  >;
  log: {
    field: MailField;
    name: string | null;
    email: string;
    status: 'pending' | 'sent' | 'failed' | 'cancelled';
    attempts: number;
    error: string | null;
    at: string | null;
  }[];
}

/** Technische Grenzen des Servers für Bilder (Bytes; null = keine). */
export interface RichImageLimits {
  post_max_size: number | null;
  upload_max_filesize: number | null;
  memory_limit: number | null;
  max_allowed_packet: number | null;
  max_image_bytes: number | null;
}

export interface RichImage {
  uid: string;
  url: string;
  width: number;
  height: number;
}

export interface Signature {
  content: string;
  updated_at: string | null;
}

/** Mails vom Brett (gewünscht, möglich, Adresse hinterlegt) und Benachrichtigungen per Mail */
export interface MailPreference {
  board: boolean;
  available: boolean;
  email: boolean;
  notifications: {
    /** Mailversand eingerichtet */
    available: boolean;
    /** Arten, die das Konto per Mail bekommen kann (wie bei Push, ohne das Brett) */
    types: { key: PushType; label: string }[];
    /** davon eingeschaltet (Standard: alle) */
    selected: PushType[];
  };
}

/** Einstellungen → E-Mail (Kompanieadresse und SMTP) */
export interface MailSettings {
  from: string;
  from_name: string;
  from_name_default: string;
  host: string;
  port: number;
  secure: 'starttls' | 'ssl' | 'none';
  user: string;
  password_set: boolean;
  configured: boolean;
  unavailable: string | null;
  server_max_size: number | null;
  pending: number;
  batch_size: number;
  batch_pause: number;
}

/** Laufende Umfrage am Schwarzen Brett (Issue #4), nur für Mitglieder. */
export interface BoardPoll {
  kind: 'poll';
  id: number;
  title: string;
  type: PollType;
  ends_at: string | null;
  /** wie ends_at; null = läuft, bis sie beendet wird */
  expires_at: string | null;
  has_voted: boolean;
  created_at: string;
  updated_at: string;
}

/** Eintrag am Schwarzen Brett; unbekannte Arten überspringt die App. */
export type BoardItem = BoardMessage | BoardPoll;

export type PollType = 'single' | 'multiple' | 'text';
export type PollResults = 'after_vote' | 'after_end' | 'managers';

/** Umfrage (Issue #4); Ergebnisse nur, soweit sie für dieses Konto sichtbar sind. */
export interface Poll {
  id: number;
  title: string;
  description: string;
  type: PollType;
  anonymous: boolean;
  results: PollResults;
  status: 'running' | 'ended';
  ends_at: string | null;
  closed_at: string | null;
  created_at: string;
  updated_at: string;
  created_by_name: string | null;
  options: { id: number; title: string }[];
  /** Es gibt Antworten: Art, Möglichkeiten, Anonymität und Sichtbarkeit sind fest */
  locked: boolean;
  has_voted: boolean;
  my_answer: { option_ids: number[]; text: string | null } | null;
  results_visible: boolean;
  results_data: PollResultData | null;
  /** Fehlt (ganz oder teilweise) in der Sprache der App; dann deutsch */
  untranslated?: 'all' | 'some';
  /** Nur für die Verwaltung in einer anderen Sprache als Deutsch: die deutsche Fassung zum Bearbeiten */
  source?: PollTranslation;
  /** Nur für die Verwaltung: Fassungen je weitere Sprache, leer = deutsch */
  translations?: Partial<Record<Locale, PollTranslation>>;
}

/** Fassung einer Umfrage in einer weiteren Sprache (Plan „Mehrsprachigkeit“, PR 9d); options in der Reihenfolge der deutschen */
export interface PollTranslation {
  title: string;
  description: string;
  options: string[];
}

export interface PollResultData {
  voters: number;
  options?: { id: number; title: string; count: number; percent: number; names?: string[] }[];
  texts?: { text: string; name?: string }[];
}

export interface PollInput {
  title?: string;
  description?: string;
  type?: PollType;
  options?: string[];
  anonymous?: boolean;
  results?: PollResults;
  /** „JJJJ-MM-TTTHH:MM“ in der Zeitzone der Kompanie; leer = ohne Ende */
  ends_at?: string | null;
  /** Fassungen je weitere Sprache; options gleich viele wie auf Deutsch, leer = deutsch */
  translations?: Partial<Record<Locale, Partial<PollTranslation>>>;
}

export type DocVisibility = 'members' | 'managers';

export interface DocCategory {
  id: number;
  title: string;
  sort: number;
  /** Nur zum Bearbeiten (?source=1) mit weiteren Sprachen: Name je Sprache, '' = deutsch */
  translations?: TitleTranslations;
}

/** Name eines Dokuments, einer Kategorie oder eines Albums je weitere Sprache ({title}; Plan „Mehrsprachigkeit“, PR 9e) */
export type TitleTranslations = Partial<Record<Locale, Record<string, string>>>;

export interface DocumentInfo {
  id: number;
  title: string;
  category_id: number | null;
  /** Stand (JJJJ-MM-TT) */
  date: string;
  visibility: DocVisibility;
  ext: string;
  /** pdf und image zeigt die App an, file wird nur heruntergeladen */
  kind: 'pdf' | 'image' | 'file';
  mime: string;
  size: number;
  version: string;
  /** Auslieferung mit Prüfung der Anmeldung; wechselt mit jeder Fassung */
  url: string;
  updated_at: string;
  /** Nur zum Bearbeiten (?source=1) mit weiteren Sprachen: Titel je Sprache, '' = deutsch */
  translations?: TitleTranslations;
}

/** Text einer Datei für die Suche: '' = Datei ohne Text (Scan, Bild), null = noch nicht ausgelesen */
export interface DocumentText {
  id: number;
  version: string;
  text: string | null;
}

export interface DocumentMeta {
  title: string;
  category_id: number | null;
  date: string;
  visibility: DocVisibility;
  /** Titel je weitere Sprache; nur die genannten Sprachen ändern sich */
  translations?: TitleTranslations;
}

export interface DocumentsResponse {
  categories: DocCategory[];
  documents: DocumentInfo[];
  /** Höchstgröße einer Datei (nur für wer Dokumente pflegt) */
  max_bytes?: number;
}

/** Datei für die API: Name und Inhalt als Base64. */
export type EncodedFile = { name: string; data: string };

/** Datei als { name, data (Base64) } für die API (beide Adapter nehmen nur JSON an). */
export async function encodeFile(file: File): Promise<EncodedFile> {
  return { name: file.name, data: await readBase64(file) };
}

export type AttendanceStatus = 'present' | 'excused' | 'absent';
export const ATTENDANCE_LABELS: Record<AttendanceStatus, string> = {
  present: t('anwesend'),
  excused: t('entschuldigt'),
  absent: t('fehlt'),
};
export type AttendanceCounts = Record<AttendanceStatus, number>;

/** „3 anwesend · 1 entschuldigt · 0 fehlt“, mit open zusätzlich „· 5 ohne Auswahl“ */
export const countsText = (c: AttendanceCounts, open?: number): string =>
  (['present', 'excused', 'absent'] as AttendanceStatus[])
    .map((s) => t('{count} {status}', { count: c[s], status: ATTENDANCE_LABELS[s] }))
    .concat(open === undefined ? [] : [t('{count} ohne Auswahl', { count: open })])
    .join(' · ');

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

/** Kompanie einer Person (Issue #280), in der Reihenfolge der Kompanieliste. */
export interface CompanyRef {
  id: number;
  name: string;
  short_name: string;
  /** false: aufgelöst („ehemalig“) */
  active: boolean;
}

/** Kompanie der Kompanieliste (Issue #280). */
export interface Company extends CompanyRef {
  founded_year: number | null;
  /** Bereinigtes HTML, leer ohne */
  description: string;
  website_url: string;
  app_url: string;
  logo_url: string | null;
  logo_type: 'png' | 'svg' | null;
  /** Zugeordnete Personen wie in der Mitgliederliste (ohne Geburtstag und Eintritt), nur mit view_directory (fehlt sonst) */
  members?: CompanyMember[];
  member_count?: number;
  /** Nur für die Pflege: alle Zugeordneten */
  member_ids?: number[];
}

/** Mitglied einer Kompanie: Eintrag wie in der Mitgliederliste; ältere Server schicken nur id und name. */
export type CompanyMember = Pick<DirectoryEntry, 'id' | 'name'> &
  Partial<
    Pick<
      DirectoryEntry,
      'first_name' | 'last_name' | 'candidate_role' | 'photo_url' | 'rank_title' | 'rank_id' | 'rank_badge_url' | 'titles'
    >
  >;

export interface CompanyInput {
  name?: string;
  short_name?: string;
  founded_year?: number | null;
  description?: string;
  website_url?: string;
  app_url?: string;
  active?: boolean;
}

/** Sponsor (Issue #279): Name (auch Alternativtext), Link (nur https, leer ohne), Logo. */
/** Zustand der Einstiegsdatei der Webseite (Issue #273, eigenständige Version). */
export type WebsiteEntryState = 'installed' | 'missing' | 'outdated' | 'occupied' | 'not_writable' | 'root';

/** Verwaltung → Webseite: Startseite und Einstiegsdatei (manage_website). */
export interface WebsiteSettings {
  home_page_id: number | null;
  home_page_title: string | null;
  /** Startseite gewählt, aber gelöscht oder nicht mehr für alle sichtbar */
  home_page_missing: boolean;
  /** Seiten, die Startseite sein können (für alle sichtbar) */
  pages: { id: number; title: string }[];
  pages_enabled: boolean;
  /** Adresse der Webseite; null, wenn die App nicht in einem eigenen Ordner liegt */
  url: string | null;
  entry: {
    state: WebsiteEntryState;
    /** andere Startseite im Ordner (bei occupied) */
    file: string | null;
    /** Ordner der App, z. B. app */
    folder: string;
    /** Inhalt der Einstiegsdatei (zum Hochladen von Hand) */
    content: string;
    message: string;
  };
}

export interface Sponsor {
  id: number;
  name: string;
  url: string;
  /** Adresse des Logos (wechselt mit jedem Logo); null ohne */
  logo_url: string | null;
  logo_type: 'png' | 'svg' | null;
}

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
interface ListRowBase {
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

export interface RankRef {
  id: number;
  title: string;
  /** Abzeichen (Issue #17): Adresse mit s=128, siehe badgeSrc(); null ohne */
  badge_url: string | null;
}

/** Stand eines Mitglieds; die Felder nach rank nur mit dem Bereich Punkte. */
export interface RankStatus {
  rank: RankRef | null;
  points?: number;
  next_rank?: (RankRef & { min_points: number | null }) | null;
  points_to_next?: number | null;
  reachable_rank?: RankRef | null;
  threshold_reached_since?: string | null;
  below_current_threshold?: boolean;
  /** Bald bereit: Schwelle noch nicht erreicht, es fehlt höchstens 1 Punkt */
  soon?: boolean;
}

export interface RankHistoryEntry {
  /** fehlt bei älteren Servern */
  id?: number;
  /** Deutsche Bezeichnungen von damals */
  from: string | null;
  to: string | null;
  /** IDs der Dienstgrade (für ihre Namen in einer weiteren Sprache; fehlen bei älteren Servern) */
  from_rank_id?: number | null;
  to_rank_id?: number | null;
  /** Heutiges Abzeichen des neuen Dienstgrads */
  to_badge_url?: string | null;
  kind: 'promotion' | 'demotion' | 'initial';
  points_at_change: number | null;
  reason: string;
  changed_by_name: string | null;
  changed_at: string;
}

export interface Promotion extends Required<Omit<RankStatus, 'rank'>> {
  user_id: number;
  name: string;
  rank: RankRef | null;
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

export class ApiError extends Error {
  constructor(
    message: string,
    public status: number,
    public code = '',
  ) {
    super(message);
  }
}

/** CSRF-Token und sein Erneuern (csrfToken.ts): vorab, wenn es abgelaufen ist; nach einer Ablehnung gemeinsam. */
const csrfState = new CsrfToken({
  initial: { token: config?.csrf.token ?? '', expiresAt: config?.csrf.expiresAt ?? null },
  fetchToken: fetchCsrfToken,
  // Gesteuert vom Service Worker: Er holt beim Start die aktuelle App-Seite und meldet ihre Tokens (pageUpdate.ts).
  pageExpected: () => typeof navigator !== 'undefined' && !!navigator.serviceWorker?.controller,
  online: () => typeof navigator === 'undefined' || navigator.onLine !== false,
});

async function fetchCsrfToken(): Promise<FetchResult> {
  let res: Response;
  try {
    res = await fetch(config!.csrf.refreshUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
  } catch {
    return { ok: false, offline: true };
  }
  const data = await res.json().catch(() => null);
  if (!res.ok || typeof data?.token !== 'string' || data.token === '') return { ok: false, offline: false };
  return { ok: true, state: { token: data.token, expiresAt: typeof data.expiresAt === 'number' ? data.expiresAt : null } };
}

/**
 * Tokens aus der aktuellen App-Seite übernehmen (pageUpdate.ts): Der Service Worker zeigt beim Start die gespeicherte
 * Seite, deren CSRF-Token und Adresse zum Abmelden (WordPress: mit Token) veraltet sein können.
 */
export function takeTokens(csrf: AppConfig['csrf'], auth: AppConfig['auth']): void {
  if (!config || !csrf?.token) return;
  config.csrf = csrf;
  config.auth = auth;
  csrfState.take({ token: csrf.token, expiresAt: csrf.expiresAt ?? null });
}

/** Zur Anmeldung: Weiterleitung (WordPress) oder Anmeldeformular in der App. */
export function toLogin(): void {
  // Nach der Anmeldung zurück auf diese Seite (z. B. aus einem geteilten Link), siehe main.tsx.
  rememberRoute(window.location.hash);
  if (config?.auth.mode === 'redirect' && config.auth.loginUrl) {
    window.location.href = config.auth.loginUrl;
  } else {
    window.location.hash = '/anmelden';
  }
}

function sessionExpired(): never {
  toLogin();
  throw new ApiError(t('Sitzung abgelaufen – bitte neu anmelden.'), 401, 'not_logged_in');
}

/** Holt ein neues CSRF-Token (nur mit dem Sitzungs-Cookie). quiet: ohne Weiterleitung zur Anmeldung. */
export async function refreshCsrf(quiet = false, fresh = false): Promise<void> {
  const res = await csrfState.refresh(fresh);
  if (res.ok) return;
  if (res.offline) throw new ApiError(t('Keine Verbindung. Bitte später erneut versuchen.'), 0);
  if (quiet) throw new ApiError(t('Sitzung abgelaufen.'), 401, 'not_logged_in');
  sessionExpired();
}

function url(path: string, query?: Record<string, string>): string {
  const base = config!.apiBase.replace(/\/$/, '');
  let u = base + path;
  if (query) {
    const qs = new URLSearchParams(query).toString();
    if (qs) u += (u.includes('?') ? '&' : '?') + qs;
  }
  return u;
}

const CSRF_ERRORS = ['csrf_invalid', 'rest_cookie_invalid_nonce'];

/** Zähler für inBackground: Anfragen, die beginnen, solange er über 0 steht, laufen still. */
let background = 0;

/**
 * Vorabladen (Issue #104): Die Anfragen, die `start` sofort beginnt, laufen still im Hintergrund – ohne Weiterleitung
 * zur Anmeldung (abgelaufene Sitzung, CSRF) und ohne Eintrag unter „Fehler melden“. Öffnet die Person die Ansicht,
 * fragt diese selbst und meldet, was dann noch schiefgeht. Gilt nur für Anfragen, die `start` vor dem ersten await stellt.
 */
export function inBackground<T>(start: () => Promise<T>): Promise<T> {
  background++;
  try {
    return start();
  } finally {
    background--;
  }
}
/** Meldung, wenn eine Änderung ohne Verbindung nicht beim Server ankam. */
export const OFFLINE_NOT_SAVED = t('Keine Verbindung – nicht gespeichert. Deine Eingaben stehen noch hier; bitte später erneut speichern.');
/** Meldung, wenn der Server in der Zeit (WRITE_TIMEOUT_MS) nicht geantwortet hat; ob die Änderung ankam, ist offen. */
export const NO_ANSWER = t(
  'Keine Antwort vom Server. Ob es gespeichert ist, ist nicht sicher; bitte später nachsehen oder erneut speichern.',
);
/**
 * So lange wartet die App bei Änderungen, die sie vormerken und gefahrlos noch einmal senden kann (Zu- und Absagen,
 * Anwesenheit, Punkte und Strafen mit request_id), auf die Antwort. Danach gilt die Anfrage als gescheitert (Status 0,
 * Code `timeout`) und wird vorgemerkt, statt dass „Speichert …“ bei schlechtem Netz ohne Ende stehen bleibt.
 */
export const WRITE_TIMEOUT_MS = 20000;

/** Header für den Service Worker (public/sw.js): Antwort darf zuerst aus seinem Speicher kommen. */
const STALE_OK_HEADER = 'X-Kompanie-Stale-Ok';
/**
 * Header für den Service Worker: Vorabladen im Leerlauf. Hat er eine gültige gespeicherte Antwort, gibt er nur sie zurück
 * und fragt nicht im Hintergrund nach; zum Server geht nur, was auf dem Gerät noch fehlt. Das spart beim Start der App
 * die meisten Anfragen; die Ansicht fragt beim Öffnen ohnehin selbst nach.
 */
const PREFETCH_HEADER = 'X-Kompanie-Prefetch';

/** Zähler für storedFirst: Anfragen, die beginnen, solange er über 0 steht, tragen PREFETCH_HEADER. */
let storedFirstCount = 0;

/**
 * Vorabladen im Leerlauf: Die Anfragen, die `start` sofort beginnt (vor dem ersten await), nimmt der Service Worker aus
 * seinem Speicher, wenn er eine gültige Antwort hat, und fragt dann nicht beim Server nach.
 */
export function storedFirst<T>(start: () => Promise<T>): Promise<T> {
  storedFirstCount++;
  try {
    return start();
  } finally {
    storedFirstCount--;
  }
}
const USER_HEADER = 'X-Kompanie-User';

async function requestFull<T>(
  method: string,
  path: string,
  body?: unknown,
  query?: Record<string, string>,
  retry = true,
  /** 401 nur melden, nicht zur Anmeldung weiterleiten (z. B. beim Abmelden) */
  quiet = false,
  /** im Hintergrund (inBackground): wie quiet, dazu ohne Eintrag unter „Fehler melden“ */
  silent = background > 0,
  /** > 0: nach so vielen ms abbrechen (nur für Änderungen, die sich gefahrlos wiederholen lassen, WRITE_TIMEOUT_MS) */
  timeoutMs = 0,
): Promise<{ data: T; headers: Headers }> {
  quiet ||= silent;
  if (!config) {
    throw new ApiError(t('Die App muss über ihre Adresse auf der Webseite geöffnet werden.'), 0);
  }
  let res: Response;
  // Service Worker (Issue #108): gespeicherte Antwort sofort, die aus dem Netz kommt im Hintergrund nach. Was vor der
  // letzten eigenen Änderung gespeichert wurde, holt er zuerst aus dem Netz (public/sw.js). Nicht /config: Damit prüft
  // die App den aktuellen Stand (z. B. „Erneut versuchen“ auf der Wartungsseite).
  const staleOk = method === 'GET' && !previewRole() && path !== '/config';
  // Vor dem ersten await festhalten: storedFirst zählt nur Anfragen, die sofort beginnen.
  const prefetch = staleOk && storedFirstCount > 0;
  // Abgelaufenes Token (gespeicherte App-Seite): kurz auf ein neues warten, statt abgelehnt zu werden (csrfToken.ts).
  await csrfState.ready();
  const sentToken = csrfState.token();
  const abort = timeoutMs > 0 && typeof AbortController !== 'undefined' ? new AbortController() : null;
  const timer = abort ? setTimeout(() => abort.abort(), timeoutMs) : null;
  try {
    res = await fetch(url(path, query), {
      method,
      ...(abort ? { signal: abort.signal } : {}),
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        // Für wen die Antwort gilt: Nur dieselbe Person bekommt sie später sofort aus dem Speicher.
        // Mit Sprache, wenn nicht Deutsch: Gespeicherte Antworten (Meldungen) gelten dann nur für dieselbe Sprache.
        ...(method === 'GET' ? { [USER_HEADER]: String(config.user?.id ?? 0) + (locale() === SOURCE_LOCALE ? '' : `:${locale()}`) } : {}),
        [LOCALE_HEADER]: locale(),
        ...(staleOk ? { [STALE_OK_HEADER]: '1' } : {}),
        ...(prefetch ? { [PREFETCH_HEADER]: '1' } : {}),
        ...(sentToken ? { [config.csrf.header]: sentToken } : {}),
        ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
        // Vorschau (Issue #63): bei jeder Anfrage, der Server wendet dann die Rechte der Rolle an.
        ...(previewRole() ? { [PREVIEW_HEADER]: previewRole()! } : {}),
      },
      body: body !== undefined ? JSON.stringify(body) : undefined,
    });
  } catch {
    if (abort?.signal.aborted) {
      if (!silent) noteError('Keine Antwort vom Server');
      throw new ApiError(NO_ANSWER, 0, 'timeout');
    }
    if (!path.startsWith('/reports') && !silent) noteError('Keine Verbindung zum Server');
    // Bei Änderungen sagen, dass nichts gespeichert ist (Offline-Prüfung): Die Eingaben stehen noch in der Ansicht.
    throw new ApiError(method === 'GET' ? t('Keine Verbindung. Bitte später erneut versuchen.') : OFFLINE_NOT_SAVED, 0);
  } finally {
    if (timer) clearTimeout(timer);
  }
  // Gespeicherte Version statt einer Antwort aus dem Netz (schlechte Verbindung): Hinweis oben (connection.ts).
  if (method === 'GET') noteResponse(res.headers);
  // Eigene Änderung (auch eine abgelehnte könnte etwas geändert haben): zwischengespeicherte Daten verwerfen.
  // Ausnahmen ohne Änderung an den angezeigten Daten: die Abfrage des Push-Status beim Start und Vorschauen ({preview: true},
  // z. B. die Frist für Ehemalige vor dem Speichern).
  // Ebenso „gelesen“ am Brett (Issue #576): läuft beim Lesen im Hintergrund.
  const readOnly = path.endsWith('/push/status') || path === '/board/read' || (body as { preview?: unknown } | undefined)?.preview === true;
  if (method !== 'GET' && !readOnly) dataCache.clear();

  const data = await res.json().catch(() => null);

  if (res.status === 403 && retry && CSRF_ERRORS.includes(data?.code)) {
    // Hat eine andere Anfrage das Token inzwischen erneuert, gleich damit noch einmal; sonst gemeinsam ein neues holen.
    if (csrfState.token() === sentToken) await refreshCsrf(quiet);
    return requestFull<T>(method, path, body, query, false, quiet, silent, timeoutMs);
  }
  if (res.status === 401 && config.user && !quiet) {
    sessionExpired();
  }
  // Wartungsmodus wurde eingeschaltet, während die App offen ist: Wartungsseite zeigen.
  if (res.status === 503 && data?.code === 'maintenance') {
    applyMaintenance({ on: true, reason: String(data.reason ?? ''), since: config.maintenance?.since ?? 0 });
  }
  // Angekommen: Eingaben in Formularen gelten als gespeichert (unsaved.ts).
  if (res.ok && method !== 'GET' && !readOnly && !silent) markSaved();
  if (!res.ok) {
    const message: string = data?.message ?? t('Fehler {status}', { status: res.status });
    // Für „Fehler melden“ (Issue #64); Fehler des Formulars selbst nicht.
    if (!path.startsWith('/reports') && !silent) noteError(`${message} (HTTP ${res.status}${data?.code ? `, ${data.code}` : ''})`);
    throw new ApiError(message, res.status, data?.code ?? '');
  }
  return { data: data as T, headers: res.headers };
}

/**
 * Vorschau „App als Rolle ansehen“ (Issue #63) vor dem Start der App: Ist in diesem Tab eine gewählt, die Konfiguration
 * mit den Rechten der Rolle holen und übernehmen (die mit der Seite gelieferte ist die des Admins). Bestätigt der Server
 * sie nicht (kein Admin mehr, Rolle gelöscht, offline), endet die Vorschau; zurück kommt dann ein Hinweis.
 */
export async function preparePreview(): Promise<string | null> {
  if (!previewRole() || !config) return null;
  try {
    const next = await request<AppConfig>('GET', '/config');
    if (!next.preview) {
      stopPreview();
      return t('Die Vorschau wurde beendet.');
    }
    // Bereiche im selben Objekt ändern: Teile der App halten es fest (z. B. App.tsx).
    const { features, ...rest } = next;
    Object.assign(config.features, features);
    Object.assign(config, rest);
    return null;
  } catch {
    stopPreview();
    return t('Die Vorschau braucht eine Internetverbindung und wurde beendet.');
  }
}

/**
 * POST an die API als fertige Anfrage für das Hochladen im Hintergrund (uploadQueue.ts): gleiche Kopfzeilen wie
 * requestFull, der Inhalt (JSON) in Teilen, damit große Dateien nicht noch einmal als eine Zeichenkette entstehen.
 * query: zusätzliche Parameter in der Adresse (der Server beachtet sie nicht; der Service Worker erkennt daran, zu
 * welcher Datei die Antwort gehört, denn eigene Kopfzeilen behält der Browser dort nicht).
 */
export async function backgroundRequest(path: string, body: BlobPart[], query: Record<string, string> = {}): Promise<Request> {
  if (!config) throw new ApiError(t('Die App muss über ihre Adresse auf der Webseite geöffnet werden.'), 0);
  await csrfState.ready();
  const token = csrfState.token();
  return new Request(url(path, query), {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      [LOCALE_HEADER]: locale(),
      ...(token ? { [config.csrf.header]: token } : {}),
    },
    body: new Blob(body, { type: 'application/json' }),
  });
}

/** Was der Service Worker braucht, um nach dem Hochladen im Hintergrund selbst noch Anfragen zu schicken. */
export function backgroundApi(): { apiBase: string; csrfHeader: string; csrfToken: string; refreshUrl: string; locale: string } | null {
  if (!config) return null;
  return {
    apiBase: new URL(config.apiBase, location.href).href,
    csrfHeader: config.csrf.header,
    csrfToken: csrfState.token() ?? '',
    refreshUrl: new URL(config.csrf.refreshUrl, location.href).href,
    locale: locale(),
  };
}

async function request<T>(method: string, path: string, body?: unknown, query?: Record<string, string>): Promise<T> {
  return (await requestFull<T>(method, path, body, query)).data;
}

/** Änderung, die die App bei einem Fehler vormerkt und später gefahrlos noch einmal sendet: mit Zeitlimit. */
async function requestRepeatable<T>(method: string, path: string, body?: unknown): Promise<T> {
  return (await requestFull<T>(method, path, body, undefined, true, false, background > 0, WRITE_TIMEOUT_MS)).data;
}

/** Ein Zugang für KI-Assistenten (Plan „MCP-Server“); Zeiten als Unix-Zeit (Sekunden). */
export interface AiToken {
  id: number;
  client: string;
  scope: 'read' | 'write';
  created_at: number;
  last_used_at: number | null;
  valid_until: number;
  expired: boolean;
  /** Beim Verbinden angehakte Bereiche; null = alle (Zugang von vor den Häkchen; ältere Server: fehlt) */
  areas?: string[] | null;
  /** Nur in der Liste aller Zugänge (Einstellungen) */
  user_id?: number;
  user_name?: string;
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

/** Persönliche Adresse des Kalender-Abos (Issue #571) */
export interface CalendarFeed {
  /** https-Adresse zum Kopieren (Outlook im Web, Google „Per URL“) */
  url: string;
  /** Dieselbe Adresse mit webcal:// (öffnet Apple Kalender bzw. Outlook mit der Frage nach dem Abo) */
  webcal: string;
  /** Google Kalender mit der Adresse vorausgefüllt */
  google: string;
}

/** Ein Gerät, auf dem die Person angemeldet ist; browser und system leer, solange unbekannt; Zeiten in Unix-Sekunden */
export interface Device {
  id: number;
  current: boolean;
  browser: string;
  system: string;
  remember: boolean;
  created_at: number;
  last_seen_at: number;
}

/** Schlüssel für die Authenticator-App; uri als QR-Code */
export interface SecondFactorSetup {
  secret: string;
  uri: string;
}

export interface AiAccess {
  enabled: boolean;
  /** Adresse des MCP-Endpunkts zum Eintragen im KI-Assistenten (ältere Server: fehlt) */
  mcp_url?: string;
  /** Anmeldung per OAuth möglich (ältere Server: fehlt) */
  oauth?: boolean;
  tokens: AiToken[];
}

/** Anfrage eines KI-Assistenten, die die angemeldete Person annimmt oder ablehnt (#/ki-zugang/<Schlüssel>). */
export interface OAuthRequest {
  client: string;
  client_host: string;
  redirect_host: string;
  scope: 'read' | 'write';
  installation: string;
  /** Bereiche zum Anhaken: nur die, in denen die Person etwas lesen oder ändern könnte (ältere Server: fehlt) */
  areas?: { key: string; label: string }[];
}

export const api = {
  me: () => request<Me>('GET', '/me'),
  myPoints: () => request<PointEntry[]>('GET', '/me/points'),
  myPenalties: () => request<Penalty[]>('GET', '/me/penalties'),
  calendar: () => request<CalendarEvent[]>('GET', '/calendar'),
  /** decidedAt: wann offline getippt (ISO 8601); dann gilt die Antwort auch nach dem Ende der Frist */
  /** guests: Zahl der Begleitpersonen; ohne bleibt die bisherige */
  respondEvent: (id: string, status: ResponseStatus, note: string, decidedAt?: string, guests?: number) =>
    requestRepeatable<CalendarEvent>('PUT', `/calendar/${encodeURIComponent(id)}/response`, {
      status,
      note,
      ...(decidedAt ? { decided_at: decidedAt } : {}),
      ...(guests !== undefined ? { guests } : {}),
    }),
  /** Begleitung erlauben und Plätze begrenzen (null: unbegrenzt), Issue #573 */
  setEventPlaces: (id: string, guests: boolean, capacity: number | null) =>
    request<CalendarEvent>('PUT', `/calendar/${encodeURIComponent(id)}/places`, { guests: guests ? '1' : '0', capacity }),
  withdrawResponse: (id: string, decidedAt?: string) =>
    requestRepeatable<CalendarEvent>(
      'DELETE',
      `/calendar/${encodeURIComponent(id)}/response`,
      decidedAt ? { decided_at: decidedAt } : undefined,
    ),
  eventResponses: (id: string) => request<EventResponseOverview>('GET', `/calendar/${encodeURIComponent(id)}/responses`),
  setKindsOfEvent: (id: string, kinds: string[]) =>
    request<{ id: string; kind: string | null; kinds?: string[] }>('PUT', `/calendar/${encodeURIComponent(id)}/kind`, { kinds }),
  respondFor: (id: string, userId: number, status: ResponseStatus | null) =>
    request<{ user_id: number; status: ResponseStatus | null; note: string }>(
      'PUT',
      `/calendar/${encodeURIComponent(id)}/responses/${userId}`,
      { status },
    ),

  /** code: Einmalcode, wenn der Server mit second_factor_required antwortet */
  login: (username: string, password: string, remember: boolean, code?: string) =>
    request<AppConfig>('POST', '/auth/login', { username, password, remember, ...(code ? { code } : {}) }),
  // Mit leerem JSON-Inhalt: Die eigenständige Version verlangt ihn bei Anfragen ohne Sitzung.
  logout: () => request<{ logged_out: boolean }>('POST', '/auth/logout', {}),

  events: () => request<PublicEvent[]>('GET', '/events'),
  /** Zum Bearbeiten (manage_events): deutsch, mit den Fassungen unter translations */
  eventsSource: () => request<PublicEvent[]>('GET', '/events?source=1'),
  createEvent: (data: EventInput) => request<PublicEvent>('POST', '/events', data),
  updateEvent: (id: number, data: EventInput) => request<PublicEvent>('PATCH', `/events/${id}`, data),
  deleteEvent: (id: number) => request<{ deleted: boolean }>('DELETE', `/events/${id}`),
  // Interner Kalender in der App (Quelle „In der App“, manage_calendar): gleiche Felder wie die öffentlichen Termine
  calendarEntries: () => request<PublicEvent[]>('GET', '/calendar/entries'),
  createCalendarEntry: (data: EventInput) => request<PublicEvent>('POST', '/calendar/entries', data),
  updateCalendarEntry: (id: number, data: EventInput) => request<PublicEvent>('PATCH', `/calendar/entries/${id}`, data),
  deleteCalendarEntry: (id: number) => request<{ deleted: boolean }>('DELETE', `/calendar/entries/${id}`),

  news: async (page = 1) => {
    const { data, headers } = await requestFull<NewsItem[]>('GET', '/news', undefined, { page: String(page) });
    return { items: data, totalPages: Number(headers.get('X-Total-Pages') ?? 1) };
  },
  newsItem: (id: string) => request<NewsItem>('GET', `/news/${encodeURIComponent(id)}`),
  /** Zum Bearbeiten: deutsche Fassung und die Fassungen je weiterer Sprache */
  newsSource: (id: string) => request<NewsItem>('GET', `/news/${encodeURIComponent(id)}?source=1`),
  createNews: (data: NewsInput) => request<NewsItem>('POST', '/news', data),
  updateNews: (id: string, data: NewsInput) => request<NewsItem>('PATCH', `/news/${encodeURIComponent(id)}`, data),
  deleteNews: (id: string) => request<{ deleted: boolean }>('DELETE', `/news/${encodeURIComponent(id)}`),

  gallery: () => request<{ years: GalleryYear[] }>('GET', '/gallery'),
  galleryAlbum: (id: number) => request<GalleryAlbum>('GET', `/gallery/${id}`),

  catalog: (all = false) => request<CatalogItem[]>('GET', '/catalog', undefined, all ? { all: '1' } : undefined),
  createCatalogItem: (title: string, points: number) => request<CatalogItem>('POST', '/catalog', { title, points }),
  updateCatalogItem: (id: number, data: Partial<Pick<CatalogItem, 'title' | 'points' | 'active' | 'sort'>>) =>
    request<CatalogItem>('PATCH', `/catalog/${id}`, data),
  /** Reihenfolge des ganzen Katalogs (alle IDs, auch inaktive); Antwort: der Katalog mit inaktiven (Issue #176) */
  reorderCatalog: (ids: number[]) => request<CatalogItem[]>('PUT', '/catalog/order', { ids }),

  directory: () => request<DirectoryEntry[]>('GET', '/directory'),
  /** Anzahl je Gruppe in dieser Liste (wie in der Anwesenheit), nur die Summen; fehlt bei älteren Servern (404). */
  directoryCounts: () => request<{ group: Level; count: number }[]>('GET', '/directory/counts'),
  /** Ehemalige für den Tab neben den Ämtern (öffentlich wie die Liste) */
  directoryFormer: () => request<DirectoryFormerEntry[]>('GET', '/directory/former'),
  members: (all = false, candidates = false) =>
    request<MemberSummary[]>('GET', '/members', undefined, {
      ...(all ? { all: '1' } : {}),
      ...(candidates ? { candidates: '1' } : {}),
    }),
  /** Zum Mitglied machen (wer Mitglieder anlegen darf; nur aus Rollen, die das erlauben, z. B. Anwärter). */
  promote: (id: number) => request<{ id: number; level: Level }>('POST', `/members/${id}/promote`),
  /** Anwärter mit Stand der Voraussetzung (create_users). */
  admissions: () => request<Admission[]>('GET', '/admissions'),
  /** Eigener Stand als Anwärter (null, wenn man keiner ist) */
  myAdmission: () => request<{ admission: Admission | null }>('GET', '/me/admission'),
  /** Als Mitglied aufnehmen: Grundrolle → Mitglied bzw. Anwärter-Zusatzrolle entfernen; Eintritt = heute, wenn leer. */
  admit: (id: number) =>
    request<{ id: number; level: Level; extra_roles: Level[]; join_date: string | null }>('POST', `/members/${id}/admit`),
  /** „Anwärter seit“ ändern (TT.MM.JJJJ, leer = unbekannt). */
  setCandidateSince: (id: number, since: string) => request<Admission>('PUT', `/members/${id}/candidate-since`, { since }),
  setRole: (id: number, level: Level) =>
    request<{ id: number; level: Level; extra_roles: Level[] }>('PATCH', `/members/${id}/role`, { level }),
  setExtraRoles: (id: number, extra_roles: Level[]) =>
    request<{ id: number; level: Level; extra_roles: Level[] }>('PATCH', `/members/${id}/role`, { extra_roles }),
  member: (id: number) => request<MemberDetail>('GET', `/members/${id}`),
  /** Mehrere Personen auf einmal (höchstens 25, Vorladen beim Blättern); unbekannte fehlen in der Antwort. */
  memberDetails: (ids: number[]) => request<MemberDetail[]>('GET', '/members/details', undefined, { ids: ids.join(',') }),
  /** Rechte einer Person zusätzlich zur Rolle geben bzw. entziehen; leere Listen: wie die Rolle. */
  setRights: (id: number, grant: Capability[], revoke: Capability[]) =>
    request<MemberRights>('PUT', `/members/${id}/rights`, { grant, revoke }),
  /** Neues Startpasswort; bei einem Mitglied ohne Zugang „Zugang einrichten“ (danach hat es einen). */
  resetPassword: (id: number) => request<{ password: string; username?: string }>('POST', `/members/${id}/password`),
  /** Ändert das eigene Passwort; danach gilt eine neue Sitzung, daher Token erneuern. */
  changePassword: async (current_password: string, new_password: string) => {
    await request<{ changed: boolean }>('POST', '/me/password', { current_password, new_password });
    // fresh: keine Anfrage übernehmen, die noch mit der alten Sitzung losging (csrfToken.ts, refresh).
    await refreshCsrf(false, true);
  },
  createUsers: (level: Level, people: NewPerson[], extraRoles: Level[] = []) =>
    request<BulkResult[]>('POST', '/users/bulk', { level, people, ...(extraRoles.length > 0 ? { extra_roles: extraRoles } : {}) }),
  account: (id: number) => request<AccountProfile>('GET', `/members/${id}/account`),
  /** Eigene E-Mail-Adresse, Handynummer und Adresse; eine neue E-Mail-Adresse nur mit dem aktuellen Passwort. */
  ownAccount: () => request<OwnAccount>('GET', '/me/account'),
  updateOwnAccount: (data: { email: string; phone: string; address: Address | null; current_password?: string }) =>
    request<OwnAccount>('PATCH', '/me/account', data),
  /** Persönliche Angaben einer anderen Person ändern (manage_personal); was fehlt, bleibt. */
  updatePersonal: (id: number, data: { email?: string; phone?: string; address?: Address | null; current_password?: string }) =>
    request<PersonalInfo>('PUT', `/members/${id}/personal`, data),
  updateAccount: (
    id: number,
    data: Partial<PersonName> & { email?: string; phone?: string; username?: string; current_password?: string },
  ) => request<AccountProfile>('PATCH', `/members/${id}/account`, data),
  deleteAccount: (id: number) => request<{ deleted: boolean }>('DELETE', `/members/${id}`),
  formerMembers: () => request<FormerMember[]>('GET', '/members/former'),
  passiveMembers: () => request<PassiveList>('GET', '/passive-members'),
  createPassive: (data: PassiveInput) => request<PassiveMember>('POST', '/passive-members', data),
  updatePassive: (id: number, data: PassiveInput) => request<PassiveMember>('PATCH', `/passive-members/${id}`, data),
  deletePassive: (id: number) => request<{ deleted: boolean }>('DELETE', `/passive-members/${id}`),
  myPassives: () => request<PassiveMember[]>('GET', '/me/passive-members'),
  addPassivePayment: (passiveId: number, data: { year: number; amount_cents: number; paid_on: string; method: string }) =>
    request<PassivePayment>('POST', `/passive-members/${passiveId}/payments`, data),
  updatePassivePayment: (id: number, data: { year?: number; amount_cents?: number; paid_on?: string; method?: string }) =>
    request<PassivePayment>('PATCH', `/passive-payments/${id}`, data),
  deletePassivePayment: (id: number) => request<{ deleted: boolean }>('DELETE', `/passive-payments/${id}`),
  updatePassiveSettings: (data: Partial<PassiveSettings>) => request<PassiveSettings>('PATCH', '/passive-members/settings', data),
  importPassives: (data: PassiveImportInput) => request<PassiveImportResult>('POST', '/passive-members/import', data),
  markFormer: (id: number, data: FormerInput) => request<FormerInfo & { offices_ended: number }>('PUT', `/members/${id}/former`, data),
  formerOfficesPreview: (id: number, leftOn: string) =>
    request<FormerOfficesPreview>('GET', `/members/${id}/former/offices`, undefined, { left_on: leftOn }),
  updateFormer: (id: number, data: FormerInput) => request<FormerInfo>('PATCH', `/members/${id}/former`, data),
  reactivate: (id: number) => request<{ id: number; level: Level; extra_roles: Level[] }>('DELETE', `/members/${id}/former`),
  createFormer: (data: PersonName & FormerInput & { birthday?: string; photo?: EncodedFile }) =>
    request<CreatedFormer>('POST', '/members/former', data),
  importFormer: (csv: string, apply: boolean) => request<FormerImportResult>('POST', '/members/former/import', { csv, apply }),
  importMembers: (csv: string, apply: boolean) => request<MemberImportResult>('POST', '/members/import', { csv, apply }),
  createUser: (
    data: PersonName & {
      username?: string;
      email?: string;
      phone?: string;
      address?: Address | null;
      level?: Level;
      initial_points?: number;
      initial_points_date?: string;
      rank_id?: number;
      birthday?: string;
      photo?: EncodedFile;
      /** Ohne Zugang anlegen: kein Startpasswort, später „Zugang einrichten“ oder mit einer Anfrage verbinden */
      no_access?: boolean;
      /** Zusatzrollen (nur mit promote_users und Rollen, die man vergeben darf) */
      extra_roles?: Level[];
    },
  ) => request<CreatedUser>('POST', '/users', data),
  /** Foto eines Mitglieds hochladen bzw. ersetzen (vorher mit preparePhoto verkleinert). */
  uploadMemberPhoto: (id: number, file: EncodedFile) => request<{ photo_url: string | null }>('PUT', `/members/${id}/photo`, { file }),
  removeMemberPhoto: (id: number) => request<{ photo_url: null }>('DELETE', `/members/${id}/photo`),

  // Dienstgrade (Issue #9)
  ranks: (all = false) => request<Rank[]>('GET', '/ranks', undefined, all ? { all: '1' } : undefined),
  createRank: (data: { title: string; min_points?: number | null }) => request<Rank>('POST', '/ranks', data),
  updateRank: (id: number, data: { title?: string; min_points?: number | null; active?: boolean }) =>
    request<Rank>('PATCH', `/ranks/${id}`, data),
  deleteRank: (id: number) => request<{ deleted: boolean }>('DELETE', `/ranks/${id}`),
  reorderRanks: (ids: number[]) => request<Rank[]>('PUT', '/ranks/order', { ids }),
  /** date: Tag des Wechsels (JJJJ-MM-TT); leer = heute. */
  setMemberRank: (id: number, rank_id: number | null, reason: string, date?: string) =>
    request<RankStatus>('PUT', `/members/${id}/rank`, { rank_id, reason, ...(date ? { date } : {}) }),
  /** Datum eines Eintrags im Verlauf nachträglich ändern (JJJJ-MM-TT); liefert den neuen Verlauf. */
  setRankHistoryDate: (memberId: number, entryId: number, date: string) =>
    request<RankHistoryEntry[]>('PATCH', `/members/${memberId}/rank-history/${entryId}`, { date }),
  /** Neuen Dienstgrad eines Eintrags im Verlauf ändern (null = kein); beim neuesten auch den aktuellen. */
  setRankHistoryRank: (memberId: number, entryId: number, rank_id: number | null) =>
    request<{ rank: RankStatus; history: RankHistoryEntry[] }>('PUT', `/members/${memberId}/rank-history/${entryId}/rank`, { rank_id }),
  /** Eintrag im Verlauf löschen; beim neuesten gilt wieder der Dienstgrad davor. */
  deleteRankHistoryEntry: (memberId: number, entryId: number) =>
    request<{ rank: RankStatus; history: RankHistoryEntry[] }>('DELETE', `/members/${memberId}/rank-history/${entryId}`),
  promotions: () => request<Promotion[]>('GET', '/promotions'),
  /** Abzeichen hochladen; bei SVG optional eine PNG-Fassung (Base64) für Benachrichtigungen. */
  uploadRankBadge: async (id: number, file: File, png?: string | null) =>
    request<Rank>('POST', `/ranks/${id}/badge`, { file: await encodeFile(file), ...(png ? { png } : {}) }),
  removeRankBadge: (id: number) => request<Rank>('DELETE', `/ranks/${id}/badge`),
  myRank: () => request<RankStatus & { ranks: Rank[]; history: RankHistoryEntry[] }>('GET', '/me/rank'),

  // Dokumente (Issue #2)
  documents: () => request<DocumentsResponse>('GET', '/documents'),
  /** Zum Bearbeiten (manage_documents): deutsche Namen, dazu translations */
  documentsSource: () => request<DocumentsResponse>('GET', '/documents?source=1'),
  /** text: aus der Datei gelesen (docText.ts), für die Suche */
  createDocument: async (file: File, meta: DocumentMeta, text?: string) =>
    request<DocumentInfo>('POST', '/documents', { ...meta, file: await encodeFile(file), text }),
  updateDocument: (id: number, meta: Partial<DocumentMeta>) => request<DocumentInfo>('PATCH', `/documents/${id}`, meta),
  replaceDocumentFile: async (id: number, file: File, text?: string) =>
    request<DocumentInfo>('POST', `/documents/${id}/file`, { file: await encodeFile(file), text }),
  /** Text der Dateien für die Suche (nur sichtbare Dokumente); die App lädt ihn erst beim Suchen */
  documentTexts: () => request<DocumentText[]>('GET', '/documents/texts'),
  /** Text einer älteren Datei nachtragen (nur zur genannten Fassung) */
  setDocumentText: (id: number, text: string, version: string) =>
    request<{ id: number; version: string; saved: boolean }>('PUT', `/documents/${id}/text`, { text, version }),
  deleteDocument: (id: number) => request<{ deleted: boolean }>('DELETE', `/documents/${id}`),
  createDocCategory: (title: string) => request<DocCategory>('POST', '/document-categories', { title }),
  /** title null: nur translations ändern */
  updateDocCategory: (id: number, title: string | null, translations?: TitleTranslations) =>
    request<DocCategory>('PATCH', `/document-categories/${id}`, title === null ? { translations } : { title, translations }),
  deleteDocCategory: (id: number) => request<{ deleted: boolean }>('DELETE', `/document-categories/${id}`),
  reorderDocCategories: (ids: number[]) => request<DocCategory[]>('PUT', '/document-categories/order', { ids }),

  // Schwarzes Brett (Issue #5, #172)
  board: () => request<{ items: BoardItem[] }>('GET', '/board'),
  postBoard: (input: BoardInput) => request<BoardMessage>('POST', '/board', input),
  updateBoard: (
    id: number,
    changes: Partial<
      Pick<
        BoardInput,
        'title' | 'blocks' | 'text' | 'expires_at' | 'audience' | 'audience_ids' | 'attachments' | 'translations' | 'reminder_hours'
      >
    >,
  ) => request<BoardMessage>('PATCH', `/board/${id}`, changes),
  /** mit Kompanien oder Personen: Zahl der Empfänger einer Nachricht nur für diese */
  boardMailInfo: (audience?: BoardAudience, ids: number[] = []) =>
    request<BoardMailInfo>(
      'GET',
      '/board/mail',
      undefined,
      audience === 'company' || audience === 'person' ? { audience, audience_ids: ids.join(',') } : undefined,
    ),
  boardAudiences: () => request<BoardAudiences>('GET', '/board/audiences'),
  boardHistory: (id: number) => request<BoardHistory>('GET', `/board/${id}/history`),
  /** Lesebestätigung (Issue #576): ganz gesehene Nachrichten melden; wer gelesen hat (Verfasser und post_board) */
  markBoardRead: async (ids: number[]) =>
    (await requestFull<{ marked: number }>('POST', '/board/read', { ids }, undefined, true, true, true, WRITE_TIMEOUT_MS)).data,
  boardReaders: (id: number) => request<BoardReaders>('GET', `/board/${id}/reads`),
  boardEnded: () => request<{ items: BoardEnded[]; keep_days: number }>('GET', '/board/history'),
  // E-Mails aus der Verwaltung (send_mail)
  mailOptions: () => request<MailOptions>('GET', '/mails/options'),
  mailPreview: (selection: Record<MailField, MailSelection>) => request<MailPreview>('POST', '/mails/preview', selection),
  sendMail: (input: { subject: string; text: string; attachments: string[] } & Record<MailField, MailSelection>) =>
    request<MailDetail>('POST', '/mails', input),
  // Dateianhänge (Schwarzes Brett, E-Mails)
  attachmentLimits: () => request<{ max_bytes: number }>('GET', '/attachments/limits'),
  uploadAttachment: async (file: File) => request<Attachment>('POST', '/attachments', { file: await encodeFile(file) }),
  mails: () => request<{ items: MailListItem[]; keep_days: number }>('GET', '/mails'),
  mail: (id: number) => request<MailDetail>('GET', `/mails/${id}`),
  createMailGroup: (input: MailGroupInput) => request<MailGroup[]>('POST', '/mails/groups', input),
  updateMailGroup: (key: string, input: MailGroupInput) => request<MailGroup[]>('PATCH', `/mails/groups/${encodeURIComponent(key)}`, input),
  deleteMailGroup: (key: string) => request<MailGroup[]>('DELETE', `/mails/groups/${encodeURIComponent(key)}`),
  // Formatierte Inhalte (Issue #172): Bilder, Signatur, Mails vom Brett
  richImageLimits: () => request<RichImageLimits>('GET', '/rich-images/limits'),
  uploadRichImage: async (file: File) => request<RichImage>('POST', '/rich-images', { file: await encodeFile(file) }),
  signature: () => request<{ signature: Signature | null }>('GET', '/me/signature'),
  saveSignature: (content: string) => request<{ signature: Signature | null }>('PUT', '/me/signature', { content }),
  deleteSignature: () => request<{ signature: null }>('DELETE', '/me/signature'),
  mailPreference: () => request<MailPreference>('GET', '/me/mail'),
  setMailPreference: (board: boolean) => request<MailPreference>('PUT', '/me/mail', { board }),
  setNotificationMails: (types: PushType[]) => request<MailPreference>('PUT', '/me/mail/notifications', { types }),
  polls: () => request<Poll[]>('GET', '/polls'),
  poll: (id: number) => request<Poll>('GET', `/polls/${id}`),
  createPoll: (data: PollInput) => request<Poll>('POST', '/polls', data),
  updatePoll: (id: number, data: PollInput) => request<Poll>('PATCH', `/polls/${id}`, data),
  closePoll: (id: number) => request<Poll>('POST', `/polls/${id}/close`, {}),
  deletePoll: (id: number) => request<{ deleted: boolean }>('DELETE', `/polls/${id}`),
  vote: (id: number, answer: { option_ids?: number[]; text?: string }) => request<Poll>('PUT', `/polls/${id}/vote`, answer),
  withdrawVote: (id: number) => request<Poll>('DELETE', `/polls/${id}/vote`),
  deleteBoard: (id: number) => request<{ deleted: boolean }>('DELETE', `/board/${id}`),

  // Geburtstage (Issue #1)
  birthdays: (days?: number) =>
    request<BirthdayEntry[]>('GET', '/birthdays', undefined, days === undefined ? undefined : { days: String(days) }),
  myBirthday: () => request<{ birthday: Birthday | null }>('GET', '/me/birthday'),
  saveMyBirthday: (data: BirthdayInput) => request<{ birthday: Birthday | null }>('PUT', '/me/birthday', data),
  deleteMyBirthday: () => request<{ birthday: null }>('DELETE', '/me/birthday'),
  setMemberBirthday: (id: number, data: { month: number; day: number; year: number | null }) =>
    request<{ birthday: Birthday | null }>('PUT', `/members/${id}/birthday`, data),
  deleteMemberBirthday: (id: number) => request<{ birthday: null }>('DELETE', `/members/${id}/birthday`),
  myJoinYear: () => request<{ join_year: JoinYear | null }>('GET', '/me/join-year'),
  saveMyJoinYear: (data: { date: string; profile?: ProfileVisibility }) =>
    request<{ join_year: JoinYear | null }>('PUT', '/me/join-year', data),
  deleteMyJoinYear: () => request<{ join_year: null }>('DELETE', '/me/join-year'),
  /** Eigene Anordnung der Kacheln einer Seite für eine Spaltenzahl (tiles.tsx) */
  saveTiles: (page: string, cols: number, tiles: TilePlace[]) =>
    request<{ page: string; layouts: TileLayouts }>('PUT', '/me/tiles', { page, cols, tiles }),
  /** Sprache am Konto (Plan „Mehrsprachigkeit“); null löscht die Wahl */
  setMyLocale: (l: Locale | null) => request<{ locale: Locale | null }>('PUT', '/me/locale', { locale: l }),
  /**
   * Fassung eines Inhalts in einer Sprache über die Route des Inhalts (Einstellungen → Sprachen → Übersetzungen): fields
   * wie im Editor (title, location, description bzw. bei Umfragen options als Liste); bei Kategorien geht der deutsche
   * Name mit (title), weil die Route ihn verlangt.
   */
  saveContentTranslation: (kind: ContentKind, id: string, lang: Locale, fields: Record<string, string | string[]>, title: string) => {
    const translations = { [lang]: fields };
    const path: Record<ContentKind, string> = {
      event: `/events/${id}`,
      calendar_entry: `/calendar/entries/${id}`,
      poll: `/polls/${id}`,
      document: `/documents/${id}`,
      document_category: `/document-categories/${id}`,
      album: `/admin/gallery/albums/${id}`,
    };
    return request<unknown>('PATCH', path[kind], kind === 'document_category' ? { title, translations } : { translations });
  },
  /** Alle übersetzbaren Namen mit Text der Basissprache (Einstellungen → Sprachen → Übersetzungen) */
  translationOverview: (lang: Locale) => request<TranslationOverview>('GET', '/admin/translations', undefined, { locale: lang }),
  /** Eigene Namen in einer weiteren Sprache (Einrichten auf …); text '' löscht die Übersetzung */
  saveTranslations: (locale: Locale, items: { kind: NameKind; ref: string; field?: string; text: string }[]) =>
    request<{ translations: NameTranslations | [] }>('PUT', '/admin/translations', { locale, items }),
  resetTiles: (page: string) => request<{ page: string; layouts: TileLayouts }>('DELETE', '/me/tiles', undefined, { page }),
  /** Vorgabe für alle (manage_settings) */
  saveTileDefault: (page: string, cols: number, tiles: TilePlace[]) =>
    request<{ page: string; layouts: TileLayouts }>('PUT', '/admin/tiles', { page, cols, tiles }),
  resetTileDefault: (page: string) => request<{ page: string; layouts: TileLayouts }>('DELETE', '/admin/tiles', undefined, { page }),
  setMemberJoinYear: (id: number, date: string) => request<{ join_year: JoinYear | null }>('PUT', `/members/${id}/join-year`, { date }),
  deleteMemberJoinYear: (id: number) => request<{ join_year: null }>('DELETE', `/members/${id}/join-year`),

  // Inventar (Issue #6)
  inventory: () => request<InventoryItem[]>('GET', '/inventory'),
  inventoryLocations: () => request<string[]>('GET', '/inventory/locations'),
  inventoryMaterials: () => request<InventoryMaterial[]>('GET', '/inventory/materials'),
  updateInventoryMaterial: (id: number, data: { title?: string; unit?: string; category?: string; reason?: string }) =>
    request<InventoryMaterial>('PATCH', `/inventory/materials/${id}`, data),
  deleteInventoryMaterial: (id: number, reason: string) =>
    request<{ deleted: boolean }>('DELETE', `/inventory/materials/${id}`, { reason }),
  /** Verlauf aller Einträge bzw. eines Eintrags, neueste zuerst; before: nächste Seite (ältere als diese ID). */
  inventoryLog: (itemId?: number, before?: number) =>
    request<InventoryLogEntry[]>(
      'GET',
      itemId === undefined ? '/inventory/log' : `/inventory/${itemId}/log`,
      undefined,
      before === undefined ? undefined : { before: String(before) },
    ),
  createInventory: (data: InventoryInput) => request<InventoryItem>('POST', '/inventory', data),
  updateInventory: (id: number, data: InventoryInput & { adjust?: number }) => request<InventoryItem>('PATCH', `/inventory/${id}`, data),
  deleteInventory: (id: number, reason: string) => request<{ deleted: boolean }>('DELETE', `/inventory/${id}`, { reason }),
  moveInventory: (id: number, data: { quantity: number | string; location: string; reason?: string }) =>
    request<{ source: InventoryItem | null; target: InventoryItem }>('POST', `/inventory/${id}/move`, data),
  // Ausrüstung je Mitglied (Issue #575)
  inventoryIssues: () => request<InventoryIssue[]>('GET', '/inventory/issues'),
  inventoryRecipients: () => request<{ id: number; name: string }[]>('GET', '/inventory/recipients'),
  issueInventory: (id: number, data: { user_id: number; quantity: number | string; date?: string; note?: string; reason?: string }) =>
    request<{ item: InventoryItem; issue: InventoryIssue }>('POST', `/inventory/${id}/issue`, data),
  returnInventoryIssue: (id: number, data: { quantity?: number | string; location?: string; reason?: string }) =>
    request<{ item: InventoryItem; issue: InventoryIssue | null }>('POST', `/inventory/issues/${id}/return`, data),
  memberEquipment: (id: number) => request<InventoryIssue[]>('GET', `/members/${id}/equipment`),
  myEquipment: () => request<InventoryIssue[]>('GET', '/me/equipment'),
  inventoryReservations: () => request<InventoryReservation[]>('GET', '/inventory/reservations'),
  inventoryAvailability: (materialId: number, from: string, to: string, exclude?: number) =>
    request<{ material_id: number; title: string; unit: string | null; stock: number; free: number }>(
      'GET',
      '/inventory/availability',
      undefined,
      { material_id: String(materialId), from, to, ...(exclude === undefined ? {} : { exclude: String(exclude) }) },
    ),
  createInventoryReservation: (data: InventoryReservationInput) => request<InventoryReservation>('POST', '/inventory/reservations', data),
  updateInventoryReservation: (id: number, data: InventoryReservationInput) =>
    request<InventoryReservation>('PATCH', `/inventory/reservations/${id}`, data),
  cancelInventoryReservation: (id: number) => request<InventoryReservation>('POST', `/inventory/reservations/${id}/cancel`),
  issueInventoryReservation: (
    id: number,
    data: { parts: { item_id: number; quantity: number | string }[]; note?: string; reason?: string },
  ) => request<InventoryReservation>('POST', `/inventory/reservations/${id}/issue`, data),
  memberInventoryReservations: (id: number) => request<InventoryReservation[]>('GET', `/members/${id}/inventory-reservations`),
  myInventoryReservations: () => request<InventoryReservation[]>('GET', '/me/inventory-reservations'),

  // Anwesenheit (Issue #21)
  attendanceLists: () => request<AttendanceSummary[]>('GET', '/attendance'),
  attendanceEvents: () => request<AttendanceEvent[]>('GET', '/attendance/events'),
  attendance: (id: number) => request<AttendanceDetail>('GET', `/attendance/${id}`),
  saveAttendance: (data: AttendanceInput) => requestRepeatable<AttendanceDetail>('PUT', '/attendance', data),
  setEventKinds: (kinds: string[], hidden: string[]) =>
    request<{ kinds: string[]; hidden?: string[] }>('PUT', '/admin/event-kinds', { kinds, hidden }),
  deleteAttendance: (id: number) => request<{ deleted: boolean }>('DELETE', `/attendance/${id}`),
  myAttendance: () => request<MyAttendance>('GET', '/me/attendance'),
  attendanceGroups: () => request<AttendanceGroup[]>('GET', '/attendance/groups'),
  setAttendanceGroups: (groups: Record<string, string | null>) => request<AttendanceGroup[]>('PUT', '/attendance/groups', { groups }),

  // Titel (Issue #22)
  titles: () => request<Title[]>('GET', '/titles'),
  createTitle: (title: string) => request<Title>('POST', '/titles', { title }),
  updateTitle: (id: number, data: { title?: string; active?: boolean }) => request<Title>('PATCH', `/titles/${id}`, data),
  deleteTitle: (id: number) => request<{ deleted: boolean }>('DELETE', `/titles/${id}`),
  reorderTitles: (ids: number[]) => request<Title[]>('PUT', '/titles/order', { ids }),
  setMemberTitles: (id: number, title_ids: number[]) => request<{ titles: TitleRef[] }>('PUT', `/members/${id}/titles`, { title_ids }),

  // Ämter (Issue #112): Zeitstrahl öffentlich, Pflege mit manage_offices
  offices: () => request<OfficesOverview>('GET', '/offices'),

  // Eigene Seiten (Issue #287)
  pages: () => request<{ pages: PageSummary[] }>('GET', '/pages').then((r) => r.pages),
  page: (id: number) => request<PageDetail>('GET', `/pages/${id}`),
  /** Zum Bearbeiten: deutsche Fassung und die Fassungen je weiterer Sprache */
  pageSource: (id: number) => request<PageDetail>('GET', `/pages/${id}?source=1`),
  createPage: (data: PageInput) => request<PageDetail>('POST', '/pages', data),
  updatePage: (id: number, data: PageInput) => request<PageDetail>('PATCH', `/pages/${id}`, data),
  deletePage: (id: number) => request<{ deleted: boolean }>('DELETE', `/pages/${id}`),
  reorderPages: (ids: number[]) => request<{ pages: PageSummary[] }>('PUT', '/pages/order', { ids }).then((r) => r.pages),
  // Webseite (Issue #273)
  website: () => request<WebsiteSettings>('GET', '/admin/website'),
  updateWebsite: (data: { home_page_id: number | null }) => request<WebsiteSettings>('PATCH', '/admin/website', data),
  installWebsiteEntry: () => request<WebsiteSettings>('POST', '/admin/website/entry'),
  // Sponsoren (Issue #279)
  sponsors: () => request<Sponsor[]>('GET', '/sponsors'),
  createSponsor: (data: { name: string; url: string }) => request<Sponsor>('POST', '/sponsors', data),
  updateSponsor: (id: number, data: { name?: string; url?: string }) => request<Sponsor>('PATCH', `/sponsors/${id}`, data),
  deleteSponsor: (id: number) => request<{ deleted: boolean }>('DELETE', `/sponsors/${id}`),
  reorderSponsors: (ids: number[]) => request<Sponsor[]>('PUT', '/sponsors/order', { ids }),
  uploadSponsorLogo: async (id: number, file: File) => request<Sponsor>('POST', `/sponsors/${id}/logo`, { file: await encodeFile(file) }),
  removeSponsorLogo: (id: number) => request<Sponsor>('DELETE', `/sponsors/${id}/logo`),
  // Kompanien (Issue #280)
  companies: () => request<Company[]>('GET', '/companies'),
  createCompany: (data: CompanyInput) => request<Company>('POST', '/companies', data),
  updateCompany: (id: number, data: CompanyInput) => request<Company>('PATCH', `/companies/${id}`, data),
  deleteCompany: (id: number) => request<{ deleted: boolean }>('DELETE', `/companies/${id}`),
  reorderCompanies: (ids: number[]) => request<Company[]>('PUT', '/companies/order', { ids }),
  uploadCompanyLogo: async (id: number, file: File) => request<Company>('POST', `/companies/${id}/logo`, { file: await encodeFile(file) }),
  removeCompanyLogo: (id: number) => request<Company>('DELETE', `/companies/${id}/logo`),
  setCompanyMembers: (id: number, user_ids: number[]) => request<Company>('PUT', `/companies/${id}/members`, { user_ids }),
  setMemberCompanies: (id: number, company_ids: number[]) =>
    request<{ companies: CompanyRef[] }>('PUT', `/members/${id}/companies`, { company_ids }),
  createOfficeGroup: (title: string, singular = '') => request<OfficeGroup>('POST', '/office-groups', { title, singular }),
  updateOfficeGroup: (id: number, title: string, singular: string) =>
    request<OfficeGroup>('PATCH', `/office-groups/${id}`, { title, singular }),
  setOfficeGroupJoint: (id: number, joint_terms: boolean) => request<OfficeGroup>('PATCH', `/office-groups/${id}`, { joint_terms }),
  createOfficeGroupTerm: (groupId: number, input: OfficeGroupTermInput) =>
    request<OfficeGroupTerm>('POST', `/office-groups/${groupId}/terms`, input),
  updateOfficeGroupTerm: (id: number, input: OfficeGroupTermInput) => request<OfficeGroupTerm>('PATCH', `/office-group-terms/${id}`, input),
  deleteOfficeGroupTerm: (id: number) => request<{ deleted: boolean }>('DELETE', `/office-group-terms/${id}`),
  deleteOfficeGroup: (id: number) => request<{ deleted: boolean }>('DELETE', `/office-groups/${id}`),
  reorderOfficeGroups: (ids: number[]) => request<OfficeGroup[]>('PUT', '/office-groups/order', { ids }),
  createOffice: (data: { title: string; group_id: number | null }) => request<Office>('POST', '/offices', data),
  updateOffice: (id: number, data: { title?: string; singular?: string; group_id?: number | null; title_id?: number | null }) =>
    request<Office>('PATCH', `/offices/${id}`, data),
  deleteOffice: (id: number) => request<{ deleted: boolean }>('DELETE', `/offices/${id}`),
  reorderOffices: (ids: number[]) => request<Office[]>('PUT', '/offices/order', { ids }),
  officeTitlePreview: (id: number, titleId: number | null) =>
    request<{ add: { name: string; title: string }[]; remove: { name: string; title: string }[] }>(
      'GET',
      `/offices/${id}/title-preview`,
      undefined,
      titleId === null ? {} : { title_id: String(titleId) },
    ),
  createOfficeTerm: (officeId: number, data: OfficeTermInput) => request<OfficeTerm>('POST', `/offices/${officeId}/terms`, data),
  updateOfficeTerm: (id: number, data: OfficeTermInput) => request<OfficeTerm>('PATCH', `/office-terms/${id}`, data),
  deleteOfficeTerm: (id: number) => request<{ deleted: boolean }>('DELETE', `/office-terms/${id}`),
  importOffices: (csv: string, apply: boolean, link = true) => request<OfficeImportResult>('POST', '/offices/import', { csv, apply, link }),
  /** Freie Namen in Amtszeiten, die zu Mitgliedern oder Ehemaligen passen (nur Vorschläge) */
  officeLinkSuggestions: () => request<OfficeLinkSuggestion[]>('GET', '/offices/link-suggestions'),
  /** Einen freien Namen in allen Amtszeiten mit dem Konto verknüpfen */
  linkOfficeName: (name: string, user_id: number) => request<{ linked: number }>('POST', '/offices/link', { name, user_id }),

  // Listen (Issue #121): ansehen mit view_lists, ändern mit manage_lists
  lists: () => request<PrintListSummary[]>('GET', '/lists'),
  list: (id: number) => request<PrintList>('GET', `/lists/${id}`),
  createList: (data: PrintListInput) => request<PrintList>('POST', '/lists', data),
  saveList: (id: number, data: PrintListInput) => request<PrintList>('PUT', `/lists/${id}`, data),
  copyList: (id: number) => request<PrintList>('POST', `/lists/${id}/copy`),
  deleteList: (id: number) => request<{ deleted: boolean }>('DELETE', `/lists/${id}`),
  syncListMembers: (id: number, apply: boolean) => request<ListSyncResult>('POST', `/lists/${id}/sync-members`, { apply }),
  // Listen zum Ausfüllen (Issue #572): angemeldet; was die Person sieht und ändern darf, prüft der Server
  fillLists: () => request<FillListSummary[]>('GET', '/fill-lists'),
  fillList: (id: number) => request<FillList>('GET', `/fill-lists/${id}`),
  setListCell: (id: number, row: string, column: string, value: string, claim = true) =>
    request<FillList>('PUT', `/lists/${id}/cells`, { row, column, value, claim }),

  // Arbeitsdienste: ansehen und melden (Mitglieder), pflegen (manage_work_duties)
  workDuties: () => request<WorkDuty[]>('GET', '/work-duties'),
  workDutiesManage: () => request<{ upcoming: WorkDuty[]; past: WorkDuty[] }>('GET', '/work-duties/manage'),
  workDutyEvents: () => request<WorkDutyEvent[]>('GET', '/work-duties/events'),
  workDuty: (id: number) => request<WorkDuty>('GET', `/work-duties/${id}`),
  createWorkDuty: (data: WorkDutyInput) => request<WorkDuty>('POST', '/work-duties', data),
  updateWorkDuty: (id: number, data: Partial<WorkDutyInput>) => request<WorkDuty>('PATCH', `/work-duties/${id}`, data),
  deleteWorkDuty: (id: number) => request<{ deleted: boolean }>('DELETE', `/work-duties/${id}`),
  setWorkDutyPeople: (id: number, userIds: number[]) => request<WorkDuty>('PUT', `/work-duties/${id}/people`, { user_ids: userIds }),
  setWorkDutyStatus: (id: number, userId: number, status: WorkDutyStatus | null) =>
    request<WorkDuty>('PUT', `/work-duties/${id}/status`, { user_id: userId, status }),
  signUpWorkDuty: (id: number) => request<WorkDuty>('POST', `/work-duties/${id}/signup`),
  withdrawWorkDuty: (id: number) => request<WorkDuty>('DELETE', `/work-duties/${id}/signup`),
  cancelWorkDuty: (id: number, note: string) => request<WorkDuty>('PUT', `/work-duties/${id}/cancel`, { note }),
  uncancelWorkDuty: (id: number) => request<WorkDuty>('DELETE', `/work-duties/${id}/cancel`),
  bookWorkDutyPoints: (id: number) => request<WorkDuty>('POST', `/work-duties/${id}/points`),
  bookWorkDutyPenalties: (id: number) => request<WorkDuty>('POST', `/work-duties/${id}/penalties`),

  roles: () => request<RoleAdmin[]>('GET', '/admin/roles'),
  createRole: (data: RoleInput) => request<RoleAdmin[]>('POST', '/admin/roles', data),
  /** Reihenfolge der eigenen Rollen (alle Schlüssel ohne Gast, Mitglied, Admin) */
  reorderRoles: (keys: Level[]) => request<RoleAdmin[]>('PUT', '/admin/roles/order', { keys }),
  updateRole: (key: Level, data: RoleInput) => request<RoleAdmin[]>('PATCH', `/admin/roles/${encodeURIComponent(key)}`, data),
  deleteRole: (key: Level, replacement?: Level) =>
    request<RoleAdmin[]>('DELETE', `/admin/roles/${encodeURIComponent(key)}`, undefined, replacement ? { replacement } : undefined),
  givePoints: (data: {
    user_ids: number[];
    points?: number;
    catalog_id?: number;
    reason?: string;
    date?: string;
    apply_factor?: boolean;
    /** Aus dem Vorschlag einer Anwesenheitsliste: bucht nur für, wer dafür noch keine Punkte hat. */
    attendance_id?: number;
    /** Kennung der Buchung (bookingOutbox.ts): dieselbe noch einmal bucht nicht doppelt. */
    request_id?: string;
  }) => (data.request_id ? requestRepeatable : request)<PointEntry[]>('POST', '/points', data),
  deletePoints: (id: number) => request<{ deleted: boolean }>('DELETE', `/points/${id}`),

  givePenalty: (data: { user_ids: number[]; amount_cents: number; reason: string; date?: string; request_id?: string }) =>
    (data.request_id ? requestRepeatable : request)<Penalty[]>('POST', '/penalties', data),
  openPenalties: () => request<OpenPenalty[]>('GET', '/penalties/open'),
  setPenaltyStatus: (id: number, status: 'open' | 'paid') => request<Penalty>('PATCH', `/penalties/${id}`, { status }),
  deletePenalty: (id: number) => request<{ deleted: boolean }>('DELETE', `/penalties/${id}`),

  features: () => request<FeatureInfo[]>('GET', '/admin/features'),
  setFeatures: (data: Partial<Record<Feature, boolean>>) => request<FeatureInfo[]>('PUT', '/admin/features', data),
  settings: () => request<AdminSettings>('GET', '/admin/settings'),
  activity: (from?: string, to?: string) =>
    request<ActivityOverview>('GET', '/admin/activity', undefined, { ...(from ? { from } : {}), ...(to ? { to } : {}) }),
  activityEntries: (from: string, to: string, userId?: number) =>
    request<{ from: string; to: string; entries: ActivityEntry[]; truncated: boolean }>('GET', '/admin/activity/entries', undefined, {
      from,
      to,
      ...(userId ? { user_id: String(userId) } : {}),
    }),
  setActivityPersonal: (personal: boolean) => request<{ personal: boolean }>('PUT', '/admin/activity/settings', { personal }),
  changes: (q: { from: string; to: string; userId?: number; area?: string }) =>
    request<ChangeLog>('GET', '/admin/changes', undefined, {
      from: q.from,
      to: q.to,
      ...(q.userId ? { user_id: String(q.userId) } : {}),
      ...(q.area ? { area: q.area } : {}),
    }),
  reportSections: () => request<ReportSectionChoice[]>('GET', '/admin/report/sections'),
  report: (q: { from: string; to: string; sections: string[] }) =>
    request<Report>('GET', '/admin/report', undefined, { from: q.from, to: q.to, sections: q.sections.join(',') }),
  setChangeLogSettings: (data: Partial<Pick<ChangeLogSettings, 'enabled' | 'keep_days'>>) =>
    request<ChangeLogSettings>('PUT', '/admin/changes/settings', data),
  maintenance: () => request<MaintenanceState>('GET', '/admin/maintenance'),
  navigation: () => request<NavigationAdmin>('GET', '/admin/navigation'),
  saveNavigation: (body: {
    navigation: NavigationSetting | null;
    guest_navigation?: NavigationSetting | null;
    names?: NavNames;
    start?: NavStart;
    show_labels?: boolean;
    intern_order?: string[] | null;
    admin_order?: AdminOrder | null;
  }) => request<NavigationAdmin>('PUT', '/admin/navigation', body),
  setMaintenance: (on: boolean, reason?: string) =>
    request<MaintenanceState>('POST', '/admin/maintenance', reason === undefined ? { on } : { on, reason }),
  /** Laufzeit-Konfiguration neu laden (z. B. „Erneut versuchen“ auf der Wartungsseite). */
  config: () => request<AppConfig>('GET', '/config'),
  updateSettings: (data: AdminSettingsInput) => request<AdminSettings>('PATCH', '/admin/settings', data),
  // E-Mail (Issue #172): Kompanieadresse und SMTP
  mailSettings: () => request<MailSettings>('GET', '/admin/mail'),
  updateMailSettings: (
    data: Partial<
      Omit<MailSettings, 'password_set' | 'configured' | 'unavailable' | 'server_max_size' | 'pending' | 'from_name_default'>
    > & { password?: string },
  ) => request<MailSettings>('PATCH', '/admin/mail', data),
  checkMail: () => request<{ ok: boolean; message: string; size: number | null; settings: MailSettings }>('POST', '/admin/mail/check', {}),
  testMail: (to?: string) => request<{ sent: boolean; message: string }>('POST', '/admin/mail/test', to ? { to } : {}),
  /** „Mit Google verbinden“: speichert den Client und liefert die Adresse der Anmeldung bei Google. */
  googleConnect: (clientId: string, clientSecret: string) =>
    request<{ url: string }>('POST', '/admin/google/connect', { client_id: clientId, client_secret: clientSecret }),
  googleDisconnect: () => request<AdminSettings>('POST', '/admin/google/disconnect', {}),
  testCalendar: () => request<{ count: number; sample: { start: string; title: string }[] }>('POST', '/admin/calendar/test'),
  testNews: () => request<{ count: number }>('POST', '/admin/news/test'),
  syncGallery: (onlyProcess = false) =>
    request<{ albums: number; photos: number; processed: number; pending: number; failed: number; error: string }>(
      'POST',
      '/admin/gallery/sync',
      { only_process: onlyProcess },
    ),
  galleryFailed: () => request<{ photos: FailedPhoto[]; total: number }>('GET', '/admin/gallery/failed'),
  // Alben der App und hochgeladene Bilder (Issue #285)
  galleryAlbums: () => request<{ albums: GalleryAdminAlbum[] }>('GET', '/admin/gallery/albums'),
  galleryAdminAlbum: (id: number) => request<GalleryAdminAlbumDetail>('GET', `/admin/gallery/albums/${id}`),
  createGalleryAlbum: (input: { title: string; year: number; translations?: TitleTranslations }) =>
    request<GalleryAdminAlbumDetail>('POST', '/admin/gallery/albums', input),
  updateGalleryAlbum: (id: number, input: { title?: string; year?: number; translations?: TitleTranslations }) =>
    request<GalleryAdminAlbumDetail>('PATCH', `/admin/gallery/albums/${id}`, input),
  deleteGalleryAlbum: (id: number) => request<{ deleted: boolean }>('DELETE', `/admin/gallery/albums/${id}`),
  uploadGalleryPhoto: async (albumId: number, file: File, intern: boolean) =>
    request<GalleryAdminAlbumDetail>('POST', `/admin/gallery/albums/${albumId}/photos`, { file: await encodeFile(file), intern }),
  deleteGalleryPhoto: (id: number) => request<{ deleted: boolean }>('DELETE', `/admin/gallery/photos/${id}`),
  /** Hochgeladenes Bild oder Video nachträglich intern oder öffentlich stellen (manage_gallery oder review_gallery) */
  setGalleryPhotoIntern: (id: number, intern: boolean) =>
    request<{ id: number; intern: boolean }>('PATCH', `/gallery/photos/${id}`, { intern }),
  /** Titelbild eines Albums für die Übersicht wählen; null: automatisch (manage_gallery) */
  setGalleryAlbumCover: (albumId: number, photoId: number | null) =>
    request<{ id: number; cover_id: number | null }>('PUT', `/gallery/albums/${albumId}/cover`, { photo_id: photoId }),
  /** Alben als Ziel zum Verschieben (manage_gallery) */
  galleryMoveTargets: () =>
    request<{ albums: { id: number; title: string; year: string; source: 'app' | 'drive' }[] }>('GET', '/gallery/albums'),
  /** Hochgeladene Bilder und Videos in ein anderes Album verschieben (manage_gallery) */
  moveGalleryPhotos: (ids: number[], albumId: number) =>
    request<{ moved: number; album_id: number }>('POST', '/gallery/photos/move', { ids, album_id: albumId }),
  /** Hochgeladene Bilder und Videos löschen, mehrere auf einmal (manage_gallery) */
  deleteGalleryPhotos: (ids: number[]) => request<{ deleted: number }>('POST', '/gallery/photos/delete', { ids }),
  // Einreichungen (Issue #286)
  // Videos in Stücken hochladen (Issue #350), siehe videoUpload.ts
  startVideoUpload: (input: { album_id: number; name: string; size: number; purpose: 'album' | 'submission' }) =>
    request<{ id: string; chunk_size: number; max_bytes: number; parallel?: number }>('POST', '/gallery/video-uploads', input),
  videoUploadChunk: (upload: string, offset: number, data: string) =>
    request<{ received: number }>('POST', '/gallery/video-uploads/chunk', { upload, offset, data }),
  finishVideoUpload: <T extends GalleryAdminAlbumDetail | GallerySubmission>(input: {
    upload: string;
    poster: string | null;
    width: number;
    height: number;
    duration: number;
    intern?: boolean;
    consent?: boolean;
  }) => request<T>('POST', '/gallery/video-uploads/finish', input),
  cancelVideoUpload: (upload: string) => request<{ cancelled: boolean }>('POST', '/gallery/video-uploads/cancel', { upload }),
  gallerySubmissions: () => request<GallerySubmissionsOwn>('GET', '/gallery/submissions'),
  submitGalleryPhoto: async (albumId: number, file: File) =>
    request<GallerySubmission>('POST', '/gallery/submissions', { album_id: albumId, file: await encodeFile(file), consent: true }),
  withdrawGallerySubmission: (id: number) => request<{ deleted: boolean }>('DELETE', `/gallery/submissions/${id}`),
  galleryReview: () => request<GalleryReview>('GET', '/gallery/review'),
  approveGallerySubmission: (id: number, intern: boolean) =>
    request<GallerySubmission>('POST', `/gallery/review/${id}/approve`, { intern }),
  rejectGallerySubmission: (id: number, reason: string) => request<GallerySubmission>('POST', `/gallery/review/${id}/reject`, { reason }),
  removeGallerySubmission: (id: number, reason = '') => request<{ removed: boolean }>('POST', `/gallery/review/${id}/remove`, { reason }),
  retryGallery: () => request<{ retried: number; pending: number }>('POST', '/admin/gallery/retry', {}),

  status: () => request<AdminStatus>('GET', '/admin/status'),
  updateStatus: () => request<UpdateStatus>('GET', '/admin/update'),
  newerChanges: () => request<NewerChanges>('GET', '/admin/update/changelog'),
  checkUpdates: () => request<UpdateStatus>('POST', '/admin/update/check'),
  installUpdate: (version: string, major = false, withoutDrive = false) =>
    request<{ installed: string }>('POST', '/admin/update/install', { version, major, without_drive: withoutDrive }),
  // Update-Paket hochladen statt herunterladen, siehe updateUpload.ts
  startUpdateUpload: (size: number) =>
    request<{ id: string; chunk_size: number; max_bytes: number }>('POST', '/admin/update/upload', { size }),
  updateUploadChunk: (upload: string, offset: number, data: string) =>
    request<{ received: number }>('POST', '/admin/update/upload/chunk', { upload, offset, data }),
  checkUpdateUpload: (upload: string) => request<UpdateUploadInfo>('POST', '/admin/update/upload/check', { upload }),
  installUpdateUpload: (upload: string, major = false, withoutDrive = false) =>
    request<{ installed: string }>('POST', '/admin/update/upload/install', { upload, major, without_drive: withoutDrive }),
  cancelUpdateUpload: (upload: string) => request<{ cancelled: boolean }>('POST', '/admin/update/upload/cancel', { upload }),
  installHeldUpdate: () => request<{ installed: string }>('POST', '/admin/update/held', {}),
  dismissHeldUpdate: () => request<UpdateStatus>('DELETE', '/admin/update/held'),
  rollback: (version: string, withoutDrive = false) =>
    request<{ installed: string }>('POST', '/admin/update/rollback', { version, without_drive: withoutDrive }),
  updateOptions: (data: { auto?: boolean; channel?: 'stable' | 'early'; status_reports?: boolean }) =>
    request<UpdateStatus>('PATCH', '/admin/update', data),
  backup: () => request<Record<string, unknown>>('GET', '/admin/backup'),
  /** Auskunft nach Art. 15 DSGVO: alle eigenen Daten bzw. die einer Person (create_users), als JSON */
  myData: () => request<unknown>('GET', '/me/data'),
  memberData: (id: number) => request<unknown>('GET', `/members/${id}/data`),
  /** Aufbewahrungsfrist für Ehemalige (nur Admins) */
  formerRetention: () => request<FormerRetention>('GET', '/admin/former/retention'),
  /** preview: nur zeigen, wen die Frist beim nächsten Lauf löscht, ohne zu speichern */
  setFormerRetention: (data: { years: number; preview?: boolean }) => request<FormerRetention>('PUT', '/admin/former/retention', data),
  /** Inhalt aus filePayload() (backupFile.ts); verschlüsselte Sicherungen mit dem Passwort für Sicherungen */
  restoreBackup: (payload: { backup: string } | { backup_base64: string }, passphrase?: string) =>
    request<{ restored: boolean }>('POST', '/admin/backup', { ...payload, ...(passphrase ? { passphrase } : {}), confirm: true }),
  backupEncryption: () => request<BackupEncryptionStatus>('GET', '/admin/backup/encryption'),
  setBackupEncryption: (passphrase: string, passphrase_confirm: string) =>
    request<BackupEncryptionStatus>('PUT', '/admin/backup/encryption', { passphrase, passphrase_confirm }),
  removeBackupEncryption: () => request<BackupEncryptionStatus>('DELETE', '/admin/backup/encryption'),
  verifyBackupEncryption: (passphrase: string) => request<{ ok: boolean }>('POST', '/admin/backup/encryption/verify', { passphrase }),
  backupDrive: () => request<BackupDriveStatus>('GET', '/admin/backup/drive'),
  setBackupDrive: (enabled: boolean) => request<BackupDriveStatus>('PUT', '/admin/backup/drive', { enabled }),
  uploadBackupDrive: () => request<BackupDriveStatus>('POST', '/admin/backup/drive/upload', {}),
  backupServer: () => request<BackupServerStatus>('GET', '/admin/backup/server'),
  setBackupServer: (enabled: boolean) => request<BackupServerStatus>('PUT', '/admin/backup/server', { enabled }),
  createBackupServer: () => request<BackupServerStatus>('POST', '/admin/backup/server/create', {}),
  restoreBackupServer: (id: string) => request<{ restored: boolean }>('POST', '/admin/backup/server/restore', { id, confirm: true }),
  deleteBackupServer: (id: string) => request<BackupServerStatus>('POST', '/admin/backup/server/delete', { id }),
  clearErrorLog: () => request<{ errorLog: ErrorLogEntry[] }>('DELETE', '/admin/error-log'),
  requestLog: () => request<RequestLogSummary>('GET', '/admin/request-log'),
  setRequestLog: (on: boolean) => request<RequestLogState>('PUT', '/admin/request-log', { on }),
  clearRequestLog: () => request<RequestLogSummary>('DELETE', '/admin/request-log'),
  setupDone: () => request<{ done: boolean }>('POST', '/admin/setup/done', {}),

  // Benachrichtigungen (Web Push): Konten über /me/push, Gäste über /push mit dem auth-Geheimnis des Geräts.
  // Mit dem Geheimnis auch für Konten: Ein Abo eines hier nicht mehr angemeldeten Kontos gibt der Server dann frei.
  pushStatus: (device: PushDevice | null) =>
    request<PushStatus>('POST', pushPath('/status'), device ? { endpoint: device.endpoint, auth: device.keys.auth } : {}),
  pushSubscribe: (device: PushDevice, types: PushType[], details?: boolean) =>
    request<PushSubscriptionInfo>('POST', pushPath(''), { endpoint: device.endpoint, keys: device.keys, types, details }),
  pushUpdate: (device: PushDevice, data: { types?: PushType[]; details?: boolean }) =>
    request<PushSubscriptionInfo>('PUT', pushPath(''), { endpoint: device.endpoint, auth: guestAuth(device), ...data }),
  pushUnsubscribe: (device: PushDevice) =>
    request<{ deleted: boolean }>('DELETE', pushPath(''), { endpoint: device.endpoint, auth: guestAuth(device) }),
  // Beim Abmelden: ohne Weiterleitung, wenn die Sitzung schon beendet ist.
  pushStatusQuiet: async (device: PushDevice) =>
    (
      await requestFull<PushStatus>(
        'POST',
        pushPath('/status'),
        { endpoint: device.endpoint, auth: device.keys.auth },
        undefined,
        true,
        true,
      )
    ).data,
  pushForget: async (device: PushDevice) =>
    // logout: nur für den Grund im Änderungsprotokoll („Vom Konto abgemeldet“)
    (await requestFull<{ deleted: boolean }>('DELETE', pushPath(''), { endpoint: device.endpoint, logout: true }, undefined, true, true))
      .data,
  pushTest: (device: PushDevice) =>
    request<{ sent: boolean }>('POST', pushPath('/test'), { endpoint: device.endpoint, auth: guestAuth(device) }),
  pushAdmin: () => request<PushAdmin>('GET', '/admin/push'),
  setPushReminderHour: (reminder_hour: number) => request<PushAdmin>('PATCH', '/admin/push', { reminder_hour }),
  birthdaySettings: () => request<BirthdaySettings>('GET', '/admin/birthdays'),
  setBirthdayUpcomingDays: (upcoming_days: number) => request<BirthdaySettings>('PATCH', '/admin/birthdays', { upcoming_days }),
  setBirthdayNotify: (change: { birthday_notify?: boolean; birthday_hour?: number }) => request<PushAdmin>('PATCH', '/admin/push', change),

  // Fehlermeldungen an die Betreuer der App (Issue #64), auch ohne Anmeldung
  reportForm: () => request<ReportForm>('GET', '/reports/form'),
  // Zugang beantragen (Issue #314)
  /** Eigene Zugänge für KI-Assistenten */
  jubilees: (year?: number) => request<JubileeList>('GET', '/jubilees', undefined, year === undefined ? undefined : { year: String(year) }),
  jubileeSettings: () => request<{ levels: number[] }>('GET', '/jubilees/settings'),
  saveJubileeSettings: (levels: number[]) => request<{ levels: number[] }>('PATCH', '/jubilees/settings', { levels }),
  honorJubilee: (userId: number, years: number, date: string) =>
    request<{ id: number; user_id: number; years: number; honored_on: string }>('PUT', '/jubilees/honors', {
      user_id: userId,
      years,
      date,
    }),
  unhonorJubilee: (id: number) => request<{ deleted: boolean }>('DELETE', `/jubilees/honors/${id}`),
  myCalendarFeed: () => request<CalendarFeed>('GET', '/me/calendar-feed'),
  renewCalendarFeed: () => request<CalendarFeed>('POST', '/me/calendar-feed'),
  /** Angemeldete Geräte (eigenständige Version, config.auth.devices) */
  myDevices: () => request<{ devices: Device[] }>('GET', '/me/devices'),
  endDevice: (id: number) => request<{ deleted: boolean }>('DELETE', `/me/devices/${id}`),
  endOtherDevices: () => request<{ ended: number }>('DELETE', '/me/devices'),
  /** Zweiter Faktor (Admins, config.auth.secondFactor) */
  secondFactor: () => request<{ enabled: boolean; recovery_left: number }>('GET', '/me/second-factor'),
  beginSecondFactor: (current_password: string) => request<SecondFactorSetup>('POST', '/me/second-factor', { current_password }),
  confirmSecondFactor: (code: string) => request<{ recovery_codes: string[] }>('POST', '/me/second-factor/confirm', { code }),
  disableSecondFactor: (current_password: string, code: string) =>
    request<{ enabled: false }>('POST', '/me/second-factor/disable', { current_password, code }),
  resetSecondFactor: (id: number) => request<{ deleted: boolean }>('DELETE', `/members/${id}/second-factor`),
  myAiAccess: () => request<AiAccess>('GET', '/me/ai-access'),
  revokeMyAiAccess: (id: number) => request<{ deleted: boolean }>('DELETE', `/me/ai-access/${id}`),
  /** Alle Zugänge und der Schalter (manage_settings) */
  adminAiAccess: () => request<AiAccess>('GET', '/admin/ai-access'),
  setAiAccess: (enabled: boolean) => request<{ enabled: boolean }>('PUT', '/admin/ai-access', { enabled }),
  revokeAiAccess: (id: number) => request<{ deleted: boolean }>('DELETE', `/admin/ai-access/${id}`),
  /** Anmeldung eines KI-Assistenten: Anfrage zeigen und zustimmen bzw. ablehnen; Antwort ist die Rücksprung-Adresse. */
  oauthRequest: (key: string) => request<OAuthRequest>('GET', `/oauth/requests/${encodeURIComponent(key)}`),
  decideOAuthRequest: (key: string, approve: boolean, scope?: 'read' | 'write', areas?: string[]) =>
    request<{ redirect: string }>('POST', `/oauth/requests/${encodeURIComponent(key)}`, approve ? { approve, scope, areas } : { approve }),
  /** „Passwort vergessen“: Link per Mail anfordern (Antwort immer gleich) und damit ein neues Passwort festlegen */
  requestPasswordReset: (username: string) => request<{ requested: true }>('POST', '/auth/password-reset', { username }),
  confirmPasswordReset: (token: string, password: string) =>
    request<{ changed: true }>('POST', '/auth/password-reset/confirm', { token, password }),
  registrationForm: () => request<RegistrationForm>('GET', '/registration/form'),
  register: (data: RegistrationInput) => request<{ status: 'confirm_email' | 'pending' }>('POST', '/registration', data),
  confirmRegistration: (token: string) => request<{ status: 'pending' }>('POST', '/registration/confirm', { token }),
  registrationStatus: (username: string, password: string) =>
    request<RegistrationStatus>('POST', '/registration/status', { username, password }),
  registrations: () => request<RegistrationList>('GET', '/registrations'),
  /** Freigeben: neues Konto, oder mit user_id das Mitglied ohne Zugang mit der Anfrage verbinden */
  approveRegistration: (id: number, data: { level?: Level; username?: string; user_id?: number; company_ids?: number[] }) =>
    request<{
      member: { id: number; name: string; username: string; level: Level };
      mailed: boolean;
      linked?: boolean;
      /** Kompanien der Person nach der Freigabe; nur mit dem Bereich Kompanien */
      companies?: { id: number; name: string }[];
    }>('POST', `/registrations/${id}/approve`, data),
  rejectRegistration: (id: number, reason: string) =>
    request<{ rejected: boolean; mailed: boolean }>('POST', `/registrations/${id}/reject`, { reason }),
  registrationSettings: () => request<RegistrationSettings>('GET', '/admin/registration'),
  setRegistrationSettings: (data: { enabled?: boolean; default_role?: Level }) =>
    request<RegistrationSettings>('PUT', '/admin/registration', data),
  sendReport: (data: ReportInput) => request<{ queued: boolean }>('POST', '/reports', data),
  myReports: () => request<MyReport[]>('GET', '/reports/mine'),
  reviewReports: () => request<{ forward: boolean; reports: ReviewReport[] }>('GET', '/reports/review'),
  reportScreenshot: (id: number) => request<{ type: string; data: string }>('GET', `/reports/review/${id}/screenshot`),
  closeReport: (id: number, reason: string) => request<ReviewReport>('POST', `/reports/review/${id}/close`, { reason }),
  forwardReport: (id: number) => request<ReviewReport>('POST', `/reports/review/${id}/forward`),
};

export type ReportStatus = 'open' | 'closed' | 'forwarded';

/** Eigene Fehlermeldung mit Stand (GET /reports/mine) */
export interface MyReport {
  id: number;
  status: ReportStatus;
  description: string;
  /** Unix-Zeit */
  created: number;
  reason: string | null;
  reviewed_at: number | null;
}

/** Fehlermeldung im Eingang der Admins (review_reports) */
export interface ReviewReport {
  id: number;
  status: ReportStatus;
  description: string;
  expected: string;
  page: string;
  version: string;
  variant: string;
  user_agent: string;
  role: string;
  last_error: string | null;
  user_id: number | null;
  name: string | null;
  /** Name geht beim Weiterleiten an die Betreuer mit */
  share_name: boolean;
  /** Bildschirmfoto vorhanden (nur offene) */
  screenshot: boolean;
  created: number;
  reason: string | null;
  reviewed_by: string | null;
  reviewed_at: number | null;
}

/** Formular „Fehler melden“: Zeitmarke (Zeitfalle) und die Angaben, die der Server beifügt. */
export interface ReportForm {
  token: string;
  /** Frühestens so viele Sekunden nach dem Öffnen absendbar */
  minSeconds: number;
  /** Höchstgröße des Bildschirmfotos in Bytes */
  maxBytes: number;
  /** Die Admins können Meldungen an die Betreuer weiterleiten; fehlt bei älteren Servern */
  forward?: boolean;
  details: { version: string; role: string };
}

/** Zugang beantragen (Issue #314) */
export interface RegistrationForm {
  token: string;
  minSeconds: number;
  /** Mailversand eingerichtet: Bestätigung der Adresse und Ergebnis per Mail */
  email_confirmation: boolean;
  privacy_url: string | null;
  /** Aktive Kompanien zum Auswählen (Bereich Kompanien); leer oder fehlt: keine Auswahl */
  companies?: { id: number; name: string }[];
}

export interface RegistrationInput {
  token: string;
  consent: boolean;
  first_name: string;
  last_name: string;
  email: string;
  username: string;
  password: string;
  message?: string;
  /** Pflicht, wenn das Formular Kompanien anbietet: Kompanie(n) (company_ids), keine Kompanie oder passiv */
  company_choice?: 'company' | 'none' | 'passive';
  /** Gewählte Kompanien bei company_choice company */
  company_ids?: number[];
  /** Verstecktes Feld gegen Programme (bleibt leer) */
  website?: string;
}

export interface RegistrationStatus {
  status: 'unconfirmed' | 'pending' | 'rejected' | 'none';
  reason?: string;
}

export interface RegistrationRequest {
  id: number;
  name: string;
  first_name: string;
  last_name: string;
  email: string;
  username: string;
  username_taken: boolean;
  email_taken: boolean;
  message: string;
  created_at: string;
  email_confirmed: boolean;
  expires_at: string;
  /** Mitglieder ohne Zugang, die passen könnten (beste zuerst); fehlt bei älteren Servern */
  matches?: RegistrationMatch[];
  /** Kompanien, die die Person gewählt hat; nur mit dem Bereich Kompanien */
  companies?: { id: number; name: string }[];
  /** Wahl im Formular; null bei Anfragen ohne Angabe; nur mit dem Bereich Kompanien */
  company_choice?: 'company' | 'none' | 'passive' | null;
}

/** Vorschlag zum Verbinden: gleiche E-Mail-Adresse, gleicher Name oder ähnlicher Name (gleicher Nachname, Vorname beginnt gleich) */
export interface RegistrationMatch {
  id: number;
  name: string;
  match: 'email' | 'name' | 'similar';
}

export interface RegistrationList {
  requests: RegistrationRequest[];
  default_role: Level;
  email_confirmation: boolean;
  /** Alle Mitglieder ohne Zugang zum Auswählen; fehlt bei älteren Servern */
  no_access_members?: { id: number; name: string }[];
  /** Alle Kompanien zum Ändern beim Freigeben; nur mit dem Bereich Kompanien */
  companies?: { id: number; name: string; active: boolean }[];
}

export interface RegistrationSettings {
  enabled: boolean;
  default_role: Level;
  email_confirmation: boolean;
  pending: number;
  link: string;
}

export interface ReportInput {
  token: string;
  consent: boolean;
  description: string;
  expected?: string;
  page: string;
  userAgent: string;
  lastError?: string | null;
  includeName?: boolean;
  screenshot?: { type: string; data: string } | null;
  /** Verstecktes Feld gegen Programme (bleibt leer) */
  website?: string;
}

export type PushType =
  | 'board'
  | 'board_public'
  | 'board_reminder'
  | 'polls'
  | 'birthdays'
  | 'passive_birthdays'
  | 'jubilees'
  | 'gallery_review'
  | 'gallery_submissions'
  | 'registrations'
  | 'reports_review'
  | 'reports'
  | 'updates'
  | 'backup'
  | 'penalties'
  | 'points'
  | 'ranks'
  | 'titles'
  | 'events'
  | 'reminder'
  | 'responses'
  | 'waitlist'
  | 'lists'
  | 'work_duties'
  | 'news';

/** Angaben des Browsers zu seinem Push-Abo (PushSubscription.toJSON()). */
export interface PushDevice {
  endpoint: string;
  keys: { p256dh: string; auth: string };
}

export interface PushSubscriptionInfo {
  types: PushType[];
  details: boolean;
}

export interface PushStatus {
  supported: boolean;
  publicKey: string;
  types: { key: PushType; label: string }[];
  subscription: PushSubscriptionInfo | null;
}

export interface PushAdmin {
  supported: boolean;
  missing: string[];
  devices: number;
  accounts: number;
  guests: number;
  queued: number;
  reminderHour: number;
  /** Benachrichtigung am Geburtstag; null ohne den Bereich Geburtstage */
  birthdays: { enabled: boolean; hour: number } | null;
  /** Protokoll: je Art der letzte Versand, zuletzt vom Push-Dienst angenommen bzw. abgelehnt (null = noch nie) */
  log: {
    types: { type: string; label: string; at: string; devices: number }[];
    accepted: { at: string; count: number } | null;
    rejected: { at: string; count: number; reason: string } | null;
  };
}

const pushPath = (suffix: string): string => (config?.user ? '/me/push' : '/push') + suffix;
// Nur Gäste weisen sich mit dem Geheimnis aus; Konten über die Anmeldung.
const guestAuth = (device: PushDevice): string | undefined => (config?.user ? undefined : device.keys.auth);

export type StatusLevel = 'ok' | 'warn' | 'error' | 'off';

/** Sicherungen in Google Drive (Einstellungen → Datensicherung). */
export interface BackupDriveStatus {
  /** Datensicherung und Verbindung über „Mit Google verbinden“ vorhanden */
  available: boolean;
  /** Google hat erlaubt, eigene Dateien anzulegen (drive.file) */
  access: boolean;
  enabled: boolean;
  /** mit Passwort für Sicherungen verschlüsselt */
  encrypted: boolean;
  email: string;
  folder_url: string | null;
  last_ok: number | null;
  last_try: number | null;
  error: string | null;
  /** Messung des letzten erfolgreichen Hochladens; null, solange es keine gibt */
  last_upload: BackupUploadStats | null;
  every_days: number;
  keep: number;
}

/** Wie lange das Hochladen einer Sicherung nach Google Drive gedauert hat (Sekunden) */
export interface BackupUploadStats {
  bytes: number;
  chunks: number;
  /** neue Versuche nach vorübergehenden Fehlern (z. B. HTTP 502 von Google) */
  retries: number;
  /** Sitzung bei Google beginnen (eine kleine Anfrage: Verbindungsaufbau und Antwortzeit) */
  start_seconds: number;
  /** Datei von der Platte des Servers lesen */
  read_seconds: number;
  /** alle Stücke senden, bis Google sie bestätigt */
  send_seconds: number;
  slowest_seconds: number;
  total_seconds: number;
}

/** Eine Sicherung im geschützten Ordner auf dem Server: wöchentlich oder vor einem Update */
export interface ServerBackupFile {
  id: string;
  kind: 'weekly' | 'update';
  created: number;
  size: number;
  /** Version vor dem Update (nur kind update, ältere Namen ohne) */
  version: string | null;
}

/** Sicherungen auf dem eigenen Server */
export interface BackupServerStatus {
  /** Datensicherung hier vorhanden */
  available: boolean;
  enabled: boolean;
  /** Wiederherstellen ist hier möglich */
  can_restore: boolean;
  last_ok: number | null;
  last_try: number | null;
  error: string | null;
  every_days: number;
  keep: number;
  files: ServerBackupFile[];
}

/** Aufbewahrungsfrist für Ehemalige: 0 = aus; due wird beim nächsten Lauf gelöscht, soon in den nächsten 30 Tagen fällig */
export interface FormerRetention {
  years: number;
  due: { id: number; name: string; left_on: string }[];
  soon: { id: number; name: string; left_on: string }[];
}

/** Passwort für Sicherungen (Einstellungen → Datensicherung) */
export interface BackupEncryptionStatus {
  /** PHP hat sodium */
  available: boolean;
  configured: boolean;
  /** Eingerichtet, auch ohne sodium (dann nur entfernen) */
  stored: boolean;
  /** Seit dem Einrichten einmal richtig geprüft; erst dann löscht Drive alte unverschlüsselte Sicherungen */
  verified: boolean;
  /** Fingerabdruck des Schlüssels, z. B. „3f2a 9c41 07be d5e0“ */
  fingerprint: string | null;
  set_at: number | null;
  min_length: number;
}

export interface MaintenanceContract {
  /** Letzter Tag mit Wartung (JJJJ-MM-TT) */
  until: string;
  /** Nächste Verlängerung; null = verlängert sich nicht */
  renewal: { date: string; months: number; amountCents: number; currency: string } | null;
}

export interface UpdateStatus {
  configured: boolean;
  current: string;
  channel: 'early' | 'stable';
  auto: boolean;
  checked_at: number | null;
  error: string;
  latest: string | null;
  available: boolean;
  major: boolean;
  majorVersion?: string;
  withdrawn: boolean;
  /** Bei zurückgezogener Version: Ziel des automatischen Wechsels (null = keins da). */
  fallback: string | null;
  /** Wartungsabo laut Update-Liste: letzter Tag (JJJJ-MM-TT) oder „unbefristet“; null = keine Angabe. */
  maintenance: string | null;
  /** Das Wartungsabo ist abgelaufen: keine neuen Versionen mehr. */
  maintenanceEnded: boolean;
  /** Wartungsvertrag laut Cockpit (Antwort auf die Statusmeldung); null = keine Angabe, dann gilt maintenance. */
  contract?: MaintenanceContract | null;
  /** Der Vertrag verlängert sich nicht und sein letzter Tag ist vorbei. */
  contractEnded?: boolean;
  /** Nach dem Zurückrollen: latest wird nicht automatisch eingespielt. */
  skipped: boolean;
  /** Automatische Updates sind hier erlaubt (WordPress kann sie sperren). */
  autoAllowed: boolean;
  problems: string[];
  versions: { version: string; published: string }[];
  last: { from: string; to: string; kind: string; at: number; ok: boolean; error: string } | null;
  /** Automatisches Update, zurückgestellt, weil die Sicherung in Google Drive scheiterte. */
  held: { version: string; kind: 'auto' | 'withdrawn'; at: number; error: string } | null;
  /** Gerade läuft ein Update (auch eines, dessen Anfrage durch ein Zeitlimit abgebrochen ist). */
  running: boolean;
  /** Nur während running: Schritt des laufenden Updates für die Fortschrittsanzeige */
  progress: UpdateProgress | null;
}

/** Erkanntes Update-Paket (hochgeladen) */
export interface UpdateUploadInfo {
  version: string;
  current: string;
  /** neue Hauptversion: einspielen nur nach Bestätigung */
  major: boolean;
  /** älter als die installierte: Zurückrollen */
  older: boolean;
  /** schon für alle freigegeben (stable) */
  released: boolean;
}

export type UpdateStep = 'download' | 'backup' | 'drive' | 'install';
export interface UpdateProgress {
  version: string;
  step: UpdateStep;
  steps: UpdateStep[];
  at: number;
  /** Bytes: geschrieben (backup) oder hochgeladen (drive); sonst null */
  done: number | null;
  /** Größe in Bytes; null: unbekannt */
  total: number | null;
  /** total ist geschätzt (Größe der letzten Sicherung) */
  estimate: boolean;
}

export interface AdminStatus {
  items: { key: string; label: string; level: StatusLevel; text: string }[];
  support: string;
  updates: UpdateStatus;
  statusReports: {
    enabled: boolean;
    available: boolean;
    payload: Record<string, unknown>;
    /** Letzte Meldung: Zeitpunkt, angenommen?, Lebenszeichen oder Ereignis */
    last: { at: number; ok: boolean; kind: 'heartbeat' | 'event' } | null;
  };
  setupDone: boolean;
  /** Fehlerprotokoll dieser Installation, neueste zuerst (bleibt auf dem Server) */
  errorLog: ErrorLogEntry[];
  /**
   * Genaue Versionen (PHP, Datenbank, bei WordPress Core, Theme und Plugins) für die Sicherheitsprüfung durch
   * KI-Assistenten; die App zeigt sie nicht an. Was sich nicht ermitteln lässt, ist null.
   */
  versions?: SoftwareVersions;
}

export interface PlatformPlugin {
  slug: string;
  file: string;
  name: string | null;
  version: string | null;
  active: boolean;
}

export interface SoftwareVersions {
  app: string;
  variant: 'wordpress' | 'standalone';
  php: string;
  database: { product: 'MySQL' | 'MariaDB' | 'SQLite' | null; version: string | null; server: string | null; comment: string | null };
  wordpress: {
    version: string | null;
    theme: {
      slug: string;
      name: string | null;
      version: string | null;
      parent: { slug: string; name: string | null; version: string | null } | null;
    } | null;
    plugins: PlatformPlugin[] | null;
    mustUsePlugins: PlatformPlugin[] | null;
    dropins: PlatformPlugin[] | null;
  } | null;
}

/** Anfragen-Protokoll (nur WordPress zeichnet auf): an für wenige Tage, danach von selbst aus. */
export interface RequestLogState {
  on: boolean;
  /** läuft bis (Unix-Zeit), null wenn aus */
  until: number | null;
  on_days: number;
  keep_days: number;
}

export type RequestKind = 'app-api' | 'app' | 'cron' | 'admin' | 'login' | 'rest' | 'page' | 'other';

export interface RequestLogRow {
  /** Adresse (Methode und Pfad ohne Parameterwerte) bzw. Name des Crawlers oder Dienstes */
  name: string;
  count: number;
  /** Dauer gesamt und im Schnitt in Millisekunden */
  ms: number;
  avg: number;
  /** Art und Aufrufe ohne Browser nur bei Adressen; längste Dauer bei Adressen und Aufgaben im Cron-Lauf */
  kind?: RequestKind;
  max?: number;
  bots?: number;
}

export interface RequestLogSummary extends RequestLogState {
  total: number;
  from: number | null;
  to: number | null;
  kinds: Record<RequestKind, { count: number; ms: number; avg: number }>;
  days: ({ date: string } & Record<RequestKind, number>)[];
  /** Anfragen je Stunde (0–23, Ortszeit der Kompanie) */
  hours: number[];
  paths: RequestLogRow[];
  slowest: RequestLogRow[];
  agents: RequestLogRow[];
  /** Herkunft der Aufrufe von wp-cron.php: User-Agent und gekürzte IP */
  cron: { agent: string; ip: string; count: number }[];
  /**
   * Was in den Läufen von wp-cron.php Zeit braucht: Hook (App-Aufgaben als kompanie_app_task:<Aufgabe>), count = Läufe
   * mit dieser Aufgabe. Name '' ist der Rest (WordPress laden, Plan lesen).
   */
  cron_hooks: RequestLogRow[];
}

export interface ErrorLogEntry {
  /** zuletzt aufgetreten */
  at: number;
  /** zuerst aufgetreten (bei mehreren gleichen direkt hintereinander) */
  first: number;
  count: number;
  /** Fehlercode wie in den Statusmeldungen, z. B. CALENDAR_FETCH */
  code: string;
  /** Ursache wie in den Statusmeldungen, z. B. ics_http_404; leer, wenn unbekannt */
  detail: string;
  message: string;
}

/** site: Beiträge dieser WordPress-Seite (nur im Plugin); app: in der App geschrieben */
export type NewsSourceType = 'none' | 'wordpress' | 'rss' | 'site' | 'app';
/** Quelle des internen Kalenders, die der Admin wählt */
export type CalendarSourceChoice = 'app' | 'google' | 'ics';

export interface AdminSettings {
  /** Gemeinsamer Google-Zugang für Galerie und Kalender: „Mit Google verbinden“ oder Dienstkonto */
  google: {
    /** Weiterleitungs-URI, die der Admin im OAuth-Client bei Google einträgt */
    redirect_uri: string;
    client_id: string;
    client_secret_set: boolean;
    connected: boolean;
    email: string;
    calendar_access: boolean;
    /** Voller Drive-Zugriff (Galerie schreiben); ältere Verbindungen nur lesen. Fehlt bei älteren Servern */
    write_access?: boolean;
    service_account_email: string;
    /** Ergebnis der letzten Rückkehr von Google (Unix-Zeit in at) */
    last_result: { ok: boolean; message: string; at: number } | null;
  };
  calendar: {
    /**
     * app: Termine in der App gepflegt; google: eigener API-Schlüssel; google_connection: Google-Zugang (OAuth mit
     * Kalender-Berechtigung oder Dienstkonto)
     */
    source: 'app' | 'ics' | 'google' | 'google_connection' | 'none';
    /** Gewählte Quelle; leer, solange keine gewählt ist (dann gilt das Eingetragene); fehlt bei älteren Servern */
    choice?: CalendarSourceChoice | '';
    /** Kalender-IDs ohne API-Schlüssel, aber die OAuth-Verbindung darf den Kalender nicht lesen (neu verbinden) */
    connection_needs_calendar_access: boolean;
    ics_url_set: boolean;
    google_api_key_set: boolean;
    calendar_ids: string;
    cache_minutes: number;
    /** Zu- und Absagen eingeschaltet (Vorgabe aus); fehlt bei älteren Servern (dann immer an) */
    responses?: boolean;
    /** Erinnerung an alle ohne Zu- oder Absage (Push); fehlt bei älteren Servern */
    response_reminder?: boolean;
    /** Vorlauf der Erinnerung in Tagen vor Beginn (1 bis 30) */
    response_reminder_days?: number;
    /** Kalender-Abo mit persönlicher Adresse (Issue #571, Vorgabe an); fehlt bei älteren Servern */
    feed?: boolean;
  };
  gallery: {
    configured: boolean;
    root: string;
    /** Quelle (Issue #285): Google Drive (dazu Alben der App) oder nur der eigene Server; fehlt bei älteren Servern */
    source?: GallerySourceType;
    /** Ablageort hochgeladener Bilder und Einreichungen: eigener Server oder (Drive als Quelle, voller Zugriff) Google Drive */
    store?: 'server' | 'drive';
    /** Belegter Platz der hochgeladenen Bilder in Bytes */
    media_bytes?: number;
    /**
     * Ablage in Google Drive: aktiv; Drive als Quelle, aber die Verbindung darf nur lesen (neu verbinden); Dateien, die
     * noch auf dem Server auf Drive warten; letzter Fehler. Fehlt bei älteren Servern
     */
    drive?: { active: boolean; needs_reconnect: boolean; waiting: number; error: string };
    /** Knöpfe zum Herunterladen in der Galerie; fehlt bei älteren Servern */
    downloads?: boolean;
    /** Einreichen von Bildern und Videos durch Mitglieder erlaubt; fehlt bei älteren Servern */
    submissions?: boolean;
    service_account_email: string;
    oauth_connected: boolean;
    oauth_email: string;
    /** Darf der Google-Zugang auch den Kalender lesen (OAuth mit calendar.readonly bzw. Dienstkonto)? */
    calendar_access: boolean;
    status: { albums?: number; photos?: number; pending?: number; failed?: number; last_sync?: number; error?: string };
  };
  /** sources: was diese Installation kann (fehlt bei älteren Servern; null bei älteren WordPress-Servern) */
  news: { source: NewsSourceType; url: string; sources?: NewsSourceType[] } | null;
  /** Links auf Impressum und Datenschutzerklärung; leer, solange keiner eingetragen ist (fehlt bei älteren Servern) */
  legal?: { imprint_url: string; privacy_url: string };
  /** Eingeschaltete Sprachen (Deutsch immer zuerst) und alle, die die App kann */
  languages?: { enabled: Locale[]; available: Locale[] };
}

/** Bild der Galerie, das sich nicht aufbereiten ließ (Einstellungen → Galerie). */
export type GallerySourceType = 'drive' | 'server';

/** Eingereichtes Bild oder Video (Issue #286, #350); user_id und user_name nur beim Prüfen */
export interface GallerySubmission {
  id: number;
  album_id: number;
  album: string;
  name: string;
  status: 'pending' | 'approved' | 'rejected';
  reason: string;
  created_at: string;
  reviewed_at: string | null;
  thumb: string | null;
  photo_id: number | null;
  type: 'image' | 'video';
  /** nur beim Prüfen offener Videos: zum Ansehen vor der Freigabe */
  video?: string;
  user_id?: number;
  user_name?: string;
  /** nur beim Prüfen: ob das freigegebene Bild in der Galerie intern ist (null ohne Bild) */
  intern?: boolean | null;
}

export interface GallerySubmissionsOwn {
  /** Einreichen erlaubt (Einstellungen → Galerie); fehlt bei älteren Servern (dann erlaubt) */
  enabled?: boolean;
  albums: { id: number; title: string; year: string }[];
  submissions: GallerySubmission[];
}

export interface GalleryReview {
  pending: GallerySubmission[];
  approved: GallerySubmission[];
}

/** Album in Einstellungen → Galerie: aus Drive oder nur in der App, mit Zahl der hochgeladenen Bilder */
export interface GalleryAdminAlbum {
  id: number;
  title: string;
  year: string;
  source: 'drive' | 'app';
  /** in der App änderbar; fehlt bei älteren Servern */
  editable?: boolean;
  uploads: number;
  drive_photos: number;
  /** Mit weiteren Sprachen: Titel je Sprache, '' = deutsch */
  translations?: TitleTranslations;
}

export interface GalleryAdminAlbumDetail {
  id: number;
  title: string;
  year: string;
  source: 'drive' | 'app';
  /** in der App änderbar; fehlt bei älteren Servern */
  editable?: boolean;
  /** thumb '' bei einem Video ohne Standbild */
  uploads: { id: number; type: 'image' | 'video'; name: string; intern: boolean; thumb: string; status: string; error: string }[];
  /** Mit weiteren Sprachen: Titel je Sprache, '' = deutsch */
  translations?: TitleTranslations;
}

export interface FailedPhoto {
  id: number;
  name: string;
  /** „Jahr · Album“ */
  album: string;
  intern: boolean;
  error: string;
  attempts: number;
  /** Video in einem Format, das die Galerie nicht abspielt (nur MP4 und WebM); fehlt bei älteren Servern */
  unsupported?: boolean;
  drive_url: string;
}

export interface AdminSettingsInput {
  /** Eingeschaltete Sprachen, durch Komma getrennt (Deutsch kommt immer dazu) */
  languages?: string;
  calendar_source?: CalendarSourceChoice;
  calendar_ics_url?: string;
  google_api_key?: string;
  calendar_ids?: string;
  calendar_cache_minutes?: number;
  calendar_responses?: '0' | '1';
  calendar_response_reminder?: '0' | '1';
  calendar_response_reminder_days?: number;
  calendar_feed?: '0' | '1';
  drive_service_account?: string;
  drive_oauth?: '';
  gallery_root?: string;
  gallery_source?: GallerySourceType;
  gallery_store?: 'server';
  gallery_downloads?: '0' | '1';
  gallery_submissions?: '0' | '1';
  news_source?: NewsSourceType;
  news_url?: string;
  legal_imprint_url?: string;
  legal_privacy_url?: string;
}
