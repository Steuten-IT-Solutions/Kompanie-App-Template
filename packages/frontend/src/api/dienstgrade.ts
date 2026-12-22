// Typen der API (../api.ts): Dienstgrade und Beförderungen.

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
