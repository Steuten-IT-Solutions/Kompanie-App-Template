// Typen der API (../api.ts): Zugang beantragen.
import type { Level } from './app';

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
