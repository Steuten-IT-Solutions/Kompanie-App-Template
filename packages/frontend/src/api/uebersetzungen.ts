// Typen der API (../api.ts): Übersetzungen.
import type { Locale } from '../i18n';
import type { NameKind } from '../names';

/** Art eines übersetzbaren Namens (wie TranslationService::KINDS) */
export type TranslationKind = NameKind | ContentKind | BlocksKind;
/** Inhalte aus Blöcken (TranslationOverview::BLOCKS): je Inhalt ein Eintrag mit Stand, übersetzt Block für Block */
export type BlocksKind = 'page' | 'board';
/** Inhalte mit einfachen Feldern in der Übersicht der Übersetzungen (TranslationOverview::CONTENT) */
export type ContentKind = 'event' | 'calendar_entry' | 'poll' | 'document' | 'document_category' | 'album';

/** Ein übersetzbarer Name (GET /admin/translations) */
export interface TranslationItem {
  kind: TranslationKind;
  ref: string;
  field: string;
  /** Text der Basissprache */
  source: string;
  /** Eingetragene Übersetzung ('' ohne) */
  text: string;
  /** Was Leser ohne Eintrag sehen (übersetzte Vorgabe oder der Text der Basissprache) */
  fallback: string;
  max: number;
  /** Nur bei Inhalten: deutscher Titel (bei Terminen mit Datum), Name des Felds, mehrzeilig */
  context?: string;
  label?: string;
  multiline?: boolean;
  /** Nur bei Inhalten aus Blöcken: übersetzbare Felder samt Titel, davon übersetzt */
  total?: number;
  done?: number;
}

export interface TranslationOverview {
  locale: Locale;
  source_locale: Locale;
  groups: { kind: TranslationKind; items: TranslationItem[] }[];
}

/** Name eines Dokuments, einer Kategorie oder eines Albums je weitere Sprache ({title}; Plan „Mehrsprachigkeit“, PR 9e) */
export type TitleTranslations = Partial<Record<Locale, Record<string, string>>>;
