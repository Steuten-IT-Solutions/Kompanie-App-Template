// Typen der API (../api.ts): Zustand, Sicherung, Updates, Protokolle.

import type { DarkColors } from '../../../branding/theme.mjs';
import type { Locale } from '../i18n';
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
  /** Update-Schlüssel der Kompanie (nur gemeinsames Paket); null oder fehlt: Dieses Paket braucht keinen. */
  key?: { set: boolean; /** letzte Zeichen */ hint: string; /** Kompanie laut Cockpit */ name: string; error: string } | null;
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
  items: { key: string; label: string; level: StatusLevel; text: string; link?: string; link_label?: string }[];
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

/** Verbindung mit einer WordPress-Webseite über das Plugin „Kompanie-Verbindung“ */
export interface BrandingValues {
  name: string;
  short_name: string;
  description: string;
  greeting: string;
  guest_welcome: string;
  primary: string;
  accent: string;
  background: string;
  font: string;
}

/** Einstellungen → Aussehen: was die Installation selbst festlegt */
export interface Branding {
  /** Eingetragen; null = es gilt defaults */
  values: { [K in keyof BrandingValues]: BrandingValues[K] | null };
  /** Was sonst gilt; Akzent- und Hintergrundfarbe null = aus der Hauptfarbe berechnet */
  defaults: Omit<BrandingValues, 'accent' | 'background'> & { accent: string | null; background: string | null };
  /** Eigene Farben für die dunkle Darstellung; null = aus den hellen berechnet */
  dark: DarkColors | null;
  /** Begrüßung und Willkommenstext je weiterer Sprache (leer kann als [] kommen) */
  translations: Partial<Record<Locale, Record<string, string>>>;
  fonts: string[];
  /** version, url, icon_url: null ohne eigenes Logo */
  logo: { own: boolean; version: string | null; url: string | null; icon_url: string | null };
}

/** Gespeicherte Variante des Aussehens; Farben null = wie im Paket bzw. berechnet */
export interface BrandingPreset {
  id: number;
  name: string;
  /** Entspricht genau dem jetzigen Aussehen */
  active: boolean;
  /** Eigener Name der Kompanie in dieser Variante */
  title: string | null;
  primary: string | null;
  accent: string | null;
  background: string | null;
  dark: DarkColors | null;
  /** App-Symbol als data:-Adresse; null = mitgeliefertes Logo */
  icon: string | null;
  updated_at: string;
}

export interface BrandingPresets {
  presets: BrandingPreset[];
  max: number;
}

export type BrandingInput = Partial<Branding['values']> & {
  dark?: DarkColors | null;
  translations?: Partial<Record<Locale, Record<string, string>>>;
};

export interface SiteLink {
  /** false: Testkopie */
  available: boolean;
  connected: boolean;
  site: string | null;
  /** Unix-Zeit */
  since: number | null;
  /** Adresse zum Herunterladen des Plugins */
  plugin: string | null;
}

/** Anfragen-Protokoll: an für wenige Tage, danach von selbst aus. */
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
