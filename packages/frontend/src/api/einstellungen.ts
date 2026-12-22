// Typen der API (../api.ts): Einstellungen der Admins.
import type { Locale } from '../i18n';
import type { GallerySourceType } from './galerie';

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
