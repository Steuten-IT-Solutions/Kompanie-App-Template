// Typen der API (../api.ts): Konfiguration, Rechte, Bereiche.
import type { OwnBranding } from '../brandLocale';
import type { Locale } from '../i18n';
import type { NameTranslations } from '../names';
import type { AdminOrder, NavNames, NavStart, NavigationSetting } from '../navigation';
import type { TileLayouts } from '../tileGrid';
import type { RoleInfo } from './rollen';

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
  | 'passive';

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
  /** Nur die Webseite gebucht: Die App ist bloß ihre Verwaltung (Features::websiteOnly im Kern); fehlt bei älteren Servern */
  websiteOnly?: boolean;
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
  /** Nur für Admins: Die Einrichtung fragt auch Sprache, Name, Logo und Farben ab (gemeinsames Paket, ADR 0012). */
  setupBranding?: boolean;
  /** Nur für Admins: Datensicherung als Datei herunterladen (Stück für Stück erzeugt); fehlt bei älteren Servern */
  backupUrl?: string | null;
  /** Wartungsmodus (Issue #42): an, Begründung (Klartext), seit (Unix-Zeit) */
  maintenance?: MaintenanceInfo;
  /** Eigener Name, Texte und Logo (Einstellungen → Aussehen); null bzw. fehlt = wie im Paket */
  branding?: OwnBranding | null;
  /** Testsystem (Einstellungen → Testsystem): verschickt nichts, Hinweis auf jeder Seite */
  testCopy?: boolean;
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
  /** false = gehört nicht zum gebuchten Angebot, lässt sich nicht einschalten */
  booked: boolean;
  /** Kontakt zum Dazubuchen, nur wenn nicht gebucht */
  contact: string | null;
}

/** Sponsor (Issue #279): Name (auch Alternativtext), Link (nur https, leer ohne), Logo. */
/** Zustand der Einstiegsdatei der Webseite (Issue #273, eigenständige Version). */
export type WebsiteEntryState = 'installed' | 'missing' | 'outdated' | 'occupied' | 'not_writable' | 'root';

/** News, Termine oder Galerie der App oder das Kontaktformular als Seite der Webseite, mit fester negativer id; visible: Besucher sehen sie */
export interface WebsiteArea {
  id: number;
  kind: 'news' | 'events' | 'gallery' | 'contact';
  title: string;
  visible: boolean;
}
/** Seite der Webseite: Adresse, Platz im Menü (Reihenfolge der Liste); public false: nur noch für Mitglieder, fehlt dort */
export interface WebsitePage {
  /** false: noch ein Entwurf (dann ist public auch false) */
  published: boolean;
  /** In Suchmaschinen: ausdrücklich gewählt, null = von selbst (nicht, solange die Seite Ansprechpartner zeigt) */
  index: boolean | null;
  /** Was daraus folgt */
  indexed: boolean;
  /** Eigene Seite, sonst eine Liste der App (WebsiteArea, id negativ) */
  kind: 'page' | WebsiteArea['kind'];
  id: number;
  title: string;
  slug: string;
  menu: boolean;
  public: boolean;
  home: boolean;
  url: string;
  /** Fassungen in weiteren Sprachen (sobald der Titel übersetzt ist); partly: es fehlen noch Texte */
  versions: Record<string, { title: string; slug: string; url: string; partly: boolean }>;
}
/** Zum Speichern (PATCH /admin/website), jeweils optional; ohne slug bildet der Server ihn aus dem Titel */
export interface WebsiteInput {
  home_page_id?: number | null;
  imprint_page_id?: number | null;
  privacy_page_id?: number | null;
  pages?: { id: number; slug: string; menu: boolean; index: boolean | null; slugs?: Record<string, string> }[];
  /** Kennung eines hochgeladenen Bildes (POST /rich-images); null: ohne */
  header_image?: string | null;
  /** Wohin Nachrichten aus dem Kontaktformular gehen; leer: ohne Formular */
  contact_email?: string;
}

/** Verwaltung → Webseite: Seiten, Menü, Impressum und Datenschutz, Einstiegsdatei (manage_website). */
export interface WebsiteSettings {
  home_page_id: number | null;
  home_page_title: string | null;
  /** Startseite gewählt, aber gelöscht oder nicht mehr für alle sichtbar */
  home_page_missing: boolean;
  /** Eigene Seiten, die für alle sichtbar sind (nur sie können auf die Webseite) */
  pages: { id: number; title: string; indexed: boolean }[];
  /** News und Termine, die ebenfalls auf die Webseite können */
  areas: WebsiteArea[];
  /** Kopfbild der Startseite */
  header_image: { uid: string; url: string; width: number; height: number } | null;
  /** Kontaktformular: Empfänger (leer: keiner); mail: Der Mailversand ist eingerichtet */
  contact: { email: string; mail: boolean };
  pages_enabled: boolean;
  /** Seiten der Webseite in der Reihenfolge des Menüs */
  site_pages: WebsitePage[];
  /** Weitere Sprachen der App; missing: was dort noch keine Fassung hat und der Webseite in dieser Sprache fehlt */
  languages: { locale: string; online: boolean; missing: ('home' | 'imprint' | 'privacy')[]; url: string }[];
  /** Seiten für Impressum und Datenschutz; null: der Link aus den Einstellungen gilt */
  imprint_page_id: number | null;
  privacy_page_id: number | null;
  /** online false: Es fehlt etwas (message), die Webseite zeigt nur einen Hinweis */
  legal: { imprint_url: string | null; privacy_url: string | null; online: boolean; message: string | null };
  /** Kurze Adressen (…/ueber-uns): short, wenn sie auf dem Server gehen; content: Regeln zum Eintragen von Hand */
  addresses: { short: boolean; state: 'installed' | 'missing' | 'outdated' | 'other' | 'not_writable' | 'root'; content: string };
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
