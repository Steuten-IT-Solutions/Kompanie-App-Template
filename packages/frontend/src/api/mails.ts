// Typen der API (../api.ts): E-Mails.
import type { Level } from './app';
import type { PushType } from './benachrichtigungen';
import type { Attachment, BoardMailSummary } from './brett';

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
