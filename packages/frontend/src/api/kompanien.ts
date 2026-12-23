// Typen der API (../api.ts): Kompanien und Sponsoren.
import type { DirectoryEntry } from './mitglieder';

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

export interface Sponsor {
  id: number;
  name: string;
  url: string;
  /** Adresse des Logos (wechselt mit jedem Logo); null ohne */
  logo_url: string | null;
  logo_type: 'png' | 'svg' | null;
}
