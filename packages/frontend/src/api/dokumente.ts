// Typen der API (../api.ts): Dokumente.
import type { TitleTranslations } from './uebersetzungen';

export type DocVisibility = 'members' | 'managers';

export interface DocCategory {
  id: number;
  title: string;
  sort: number;
  /** Nur zum Bearbeiten (?source=1) mit weiteren Sprachen: Name je Sprache, '' = deutsch */
  translations?: TitleTranslations;
}

export interface DocumentInfo {
  id: number;
  title: string;
  category_id: number | null;
  /** Stand (JJJJ-MM-TT) */
  date: string;
  visibility: DocVisibility;
  ext: string;
  /** pdf und image zeigt die App an, file wird nur heruntergeladen */
  kind: 'pdf' | 'image' | 'file';
  mime: string;
  size: number;
  version: string;
  /** Auslieferung mit Prüfung der Anmeldung; wechselt mit jeder Fassung */
  url: string;
  updated_at: string;
  /** Nur zum Bearbeiten (?source=1) mit weiteren Sprachen: Titel je Sprache, '' = deutsch */
  translations?: TitleTranslations;
}

/** Text einer Datei für die Suche: '' = Datei ohne Text (Scan, Bild), null = noch nicht ausgelesen */
export interface DocumentText {
  id: number;
  version: string;
  text: string | null;
}

export interface DocumentMeta {
  title: string;
  category_id: number | null;
  date: string;
  visibility: DocVisibility;
  /** Titel je weitere Sprache; nur die genannten Sprachen ändern sich */
  translations?: TitleTranslations;
}

export interface DocumentsResponse {
  categories: DocCategory[];
  documents: DocumentInfo[];
  /** Höchstgröße einer Datei (nur für wer Dokumente pflegt) */
  max_bytes?: number;
}

/** Datei für die API: Name und Inhalt als Base64. */
export type EncodedFile = { name: string; data: string };
