// Typen der API (../api.ts): News.
import type { Block, BlockInput, BlockTranslation } from './seiten';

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
