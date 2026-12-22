// Typen der API (../api.ts): Punkte, Strafen, Katalog.
import type { TitleRef } from './aemter';
import type { Level } from './app';
import type { RankRef } from './dienstgrade';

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

export interface CatalogItem {
  id: number;
  title: string;
  points: number;
  active: boolean;
  sort: number;
}
