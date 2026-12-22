// Typen der API (../api.ts): Umfragen.
import type { Locale } from '../i18n';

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
