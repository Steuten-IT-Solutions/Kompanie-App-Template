// Typen der API (../api.ts): Schwarzes Brett, Anhänge, Bilder im Text.
import type { Block, BlockInput, BlockTranslation } from './seiten';
import type { PollType } from './umfragen';

/** Stand des Mailversands einer Nachricht (Issue #172, nur mit post_board). */
export interface BoardMailSummary {
  recipients: number;
  sent: number;
  failed: number;
  pending: number;
  /** nicht mehr verschickt, weil die Nachricht gelöscht wurde */
  cancelled: number;
}

/** Nachricht am Schwarzen Brett (Issue #5, Umbau #172). */
export interface BoardMessage {
  kind: 'message';
  id: number;
  /** Titel (reiner Text): Banner, Benachrichtigung, Betreff der Mail */
  title: string;
  /** Bereinigter formatierter Inhalt (HTML, Bilder mit Adresse) der Textblöcke für alle (ältere Apps) */
  text: string;
  /** Inhalt aus Blöcken, nur die sichtbaren (fehlt bei älteren Servern: text) */
  blocks?: Block[];
  /** Reiner Textauszug */
  excerpt: string;
  /** null, wenn unbekannt; „gelöschtes Konto“, wenn das Konto gelöscht wurde */
  author_name: string | null;
  created_at: string;
  /** wechselt, wenn sich Titel oder Inhalt ändern (nicht beim Enddatum) */
  updated_at: string;
  /** Sichtbar bis (standardmäßig 24 Stunden nach created_at); danach blendet die App den Eintrag aus, auch offline */
  expires_at: string;
  /**
   * Sichtbarkeit: members (intern, wer das Brett liest), public (alle, auch ohne Anmeldung), company (nur ausgewählte
   * Kompanien) oder person (nur ausgewählte Personen); fehlt bei älteren Servern (intern)
   */
  audience?: BoardAudience;
  /** nur mit post_board, bei company und person: die ausgewählten Kompanien bzw. Konten */
  audience_ids?: number[];
  /** Namen der ausgewählten Kompanien (alle, die die Nachricht lesen) bzw. Personen (nur mit post_board) */
  audience_names?: string[];
  /** Dateianhänge (fehlt bei älteren Servern) */
  attachments?: Attachment[];
  /** nur mit post_board: wer zuletzt geändert hat */
  last_edit?: { name: string | null; at: string } | null;
  /** nur mit post_board: Mailversand (null: ohne Mail) */
  mail?: BoardMailSummary | null;
  /** in der Sprache der App fehlt etwas (dann deutsch): all = nichts übersetzt, some = ein Teil */
  untranslated?: 'all' | 'some';
  /** nur mit post_board, wenn die App in einer weiteren Sprache läuft: die deutsche Fassung zum Bearbeiten */
  source?: { title: string; blocks: Block[] };
  /** nur mit post_board, wenn weitere Sprachen an sind: Fassungen je Sprache (Texte der Blöcke nach Kennung) */
  translations?: Record<string, { title: string; blocks: BlockTranslation }>;
  /** Lesebestätigung (Issue #576): nur wer mitzählt (angemeldet, liest das Brett, nicht der Verfasser): schon gelesen? */
  read?: boolean;
  /** nur Verfasser und post_board: gelesen von read der total Personen, die sie lesen dürfen (fehlt bei älteren Nachrichten) */
  reads?: { read: number; total: number };
  /** nur Verfasser und post_board: Erinnerung an alle, die noch nicht gelesen haben (null: keine) */
  reminder?: BoardReminder | null;
}

/** Erinnerung an eine Nachricht: hours nach dem Schreiben; at bis zum Versand, danach sent_at. */
export interface BoardReminder {
  hours: number;
  at: string | null;
  sent_at: string | null;
}

/** Wer eine Nachricht gelesen hat (GET /board/{id}/reads): gelesene nach Zeitpunkt, die übrigen nach Namen. */
export interface BoardReaders {
  read: { name: string | null; at: string }[];
  unread: { name: string | null }[];
  reminder: BoardReminder | null;
}

/** Abgelaufene oder gelöschte Nachricht im Verlauf (nur post_board). */
export interface BoardEnded {
  id: number;
  title: string;
  text: string;
  /** alle Blöcke (fehlt bei älteren Servern) */
  blocks?: Block[];
  excerpt: string;
  author_name: string | null;
  created_at: string;
  updated_at: string;
  expires_at: string;
  deleted_at: string | null;
  deleted_by_name: string | null;
  active: boolean;
  audience?: BoardAudience;
  audience_ids?: number[];
  audience_names?: string[];
  attachments?: Attachment[];
}

/** Sichtbarkeit einer Nachricht am Brett: intern (members), öffentlich (public), Kompanie (company) oder einzeln (person) */
export type BoardAudience = 'members' | 'public' | 'company' | 'person';

/** Auswahl beim Schreiben (GET /board/audiences, post_board) */
export interface BoardAudiences {
  /** aktive Kompanien (leer, wenn der Bereich Kompanien aus ist) */
  companies: { id: number; name: string; short_name: string }[];
  /** Personen, die das Brett lesen, nach Namen */
  people: { id: number; name: string }[];
}

export type BoardRevisionAction =
  | 'created'
  | 'title'
  | 'content'
  | 'expires'
  | 'audience'
  | 'attachments'
  | 'deleted'
  | 'mailed'
  | 'translation'
  | 'reminder'
  | 'reminded';

/** Eintrag im Verlauf einer Nachricht. before/after: Titel, Inhalt (HTML), Enddatum oder eine Momentaufnahme. */
export interface BoardRevision {
  id: number;
  action: BoardRevisionAction;
  user_name: string | null;
  at: string;
  before: unknown;
  after: unknown;
}

export interface BoardMailLogEntry {
  name: string | null;
  email: string;
  status: 'pending' | 'sent' | 'failed' | 'cancelled';
  attempts: number;
  error: string | null;
  at: string | null;
}

export interface BoardHistory {
  message: BoardEnded;
  revisions: BoardRevision[];
  mail: BoardMailSummary | null;
  mail_log: BoardMailLogEntry[];
}

export interface BoardInput {
  title: string;
  /** Inhalt aus Blöcken (hat Vorrang vor text) */
  blocks?: BlockInput[];
  /** formatierter Inhalt (HTML), ältere Form */
  text?: string;
  /** UTC (…Z); ohne Angabe 24 Stunden */
  expires_at?: string | null;
  /** ohne Angabe intern (members) */
  audience?: BoardAudience;
  /** bei company und person: ausgewählte Kompanien bzw. Konten (mindestens eine) */
  audience_ids?: number[];
  push?: boolean;
  mail?: boolean;
  /** Kennungen der Anhänge (eigene Entwürfe aus uploadAttachment) */
  attachments?: string[];
  /** Fassungen in weiteren Sprachen (leerer Titel: der deutsche) */
  translations?: Record<string, { title?: string; blocks?: BlockTranslation }>;
  /** Erinnerung nach so vielen Stunden (1–23 oder ganze Tage bis 30 × 24), vor dem Enddatum; null: keine */
  reminder_hours?: number | null;
}

/** Dateianhang (Schwarzes Brett, E-Mails): Download über url nach Anmeldung */
export interface Attachment {
  uid: string;
  name: string;
  size: number;
  mime: string;
  url: string;
}

/** Haken „E-Mail senden“ */
export interface BoardMailInfo {
  available: boolean;
  recipients: number;
  reason: string | null;
  server_max_size: number | null;
}

/** Technische Grenzen des Servers für Bilder (Bytes; null = keine). */
export interface RichImageLimits {
  post_max_size: number | null;
  upload_max_filesize: number | null;
  memory_limit: number | null;
  max_allowed_packet: number | null;
  max_image_bytes: number | null;
}

export interface RichImage {
  uid: string;
  url: string;
  width: number;
  height: number;
}

export interface Signature {
  content: string;
  updated_at: string | null;
}

/** Laufende Umfrage am Schwarzen Brett (Issue #4), nur für Mitglieder. */
export interface BoardPoll {
  kind: 'poll';
  id: number;
  title: string;
  type: PollType;
  ends_at: string | null;
  /** wie ends_at; null = läuft, bis sie beendet wird */
  expires_at: string | null;
  has_voted: boolean;
  created_at: string;
  updated_at: string;
}

/** Eintrag am Schwarzen Brett; unbekannte Arten überspringt die App. */
export type BoardItem = BoardMessage | BoardPoll;
