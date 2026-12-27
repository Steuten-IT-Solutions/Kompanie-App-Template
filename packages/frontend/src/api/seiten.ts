// Typen der API (../api.ts): Eigene Seiten und Blöcke.
import type { Sponsor } from './kompanien';

/** Eigene Seite (Issue #287): public für alle, members nur für Mitglieder; Stand nur für die Pflege (manage_pages). */
export type PageAudience = 'public' | 'members';
export interface PageSummary {
  id: number;
  title: string;
  audience: PageAudience;
  updated_at?: string;
  updated_by_name?: string | null;
  /** Titel je weiterer Sprache, soweit eingetragen (Plan „Mehrsprachigkeit“, PR 9b) */
  title_i18n?: Record<string, string>;
  /** Nur für die Pflege: weitere Sprachen, in denen noch etwas fehlt */
  untranslated_locales?: string[];
  /** Nur für die Pflege: false = noch nie veröffentlicht oder zurückgezogen, sonst sieht sie niemand */
  published?: boolean;
  /** Nur für die Pflege: Es gibt einen Entwurf (neben der veröffentlichten Fassung oder allein) */
  draft?: boolean;
  /** Nur für die Pflege: false = nur auf der Webseite, kein Punkt der Navigation */
  in_app?: boolean;
}
/** Fassung eines Inhalts aus Blöcken in einer weiteren Sprache: Kennung des Blocks => übersetzte Felder. */
export type BlockTranslation = Record<string, Record<string, unknown>>;
export interface PageDetail extends PageSummary {
  /** Text der Textblöcke für alle (für ältere Apps), Bilder als Adressen */
  body: string;
  /** Inhalt aus Blöcken, nur die für die Person sichtbaren; fehlt bei älteren Servern */
  blocks?: Block[];
  /** Fehlt etwas in der Sprache der App: all (nichts übersetzt) oder some; dann steht dort Deutsch */
  untranslated?: 'all' | 'some';
  /** Nur mit pageSource: Fassungen je weiterer Sprache zum Bearbeiten */
  translations?: Record<string, { title: string; blocks: BlockTranslation }>;
}
export type PageInput = {
  title?: string;
  audience?: PageAudience;
  body?: string;
  blocks?: BlockInput[];
  updated_at?: string;
  in_app?: boolean;
  /** true: als Entwurf merken; false: Entwurf verwerfen */
  draft?: boolean;
  /** true: veröffentlichen (Entwurf samt Angaben); false: zurückziehen */
  published?: boolean;
  /** Fassungen je weiterer Sprache ('' löscht ein Feld) */
  translations?: Record<string, { title?: string; blocks?: BlockTranslation }>;
};

/** Vorgefertigte Blöcke (eigene Seiten): all für alle, die den Inhalt sehen; members nur für Mitglieder. */
export type BlockAudience = 'all' | 'members';
export interface BlockBase {
  id: string;
  audience: BlockAudience;
}
export interface TextBlock extends BlockBase {
  type: 'text';
  /** Formatierter Text (bereinigt), Bilder als Adressen */
  html: string;
}
export type CountdownDesign = 'card' | 'boxes' | 'sheet' | 'line' | 'flip' | 'rings' | 'banner';
export type CountdownUnit = 'day' | 'hour' | 'minute' | 'second';
export interface CountdownBlock extends BlockBase {
  type: 'countdown';
  title: string;
  /** date: freies Datum; event: Termin aus dem Bereich Termine */
  source: 'date' | 'event';
  date?: string;
  time?: string | null;
  end_date?: string | null;
  end_time?: string | null;
  event_id?: number;
  /** Titel des Termins; null, wenn er fehlt oder nicht sichtbar ist */
  event_title?: string | null;
  running_text: string;
  after: 'text' | 'hide';
  after_text: string;
  /** Aussehen: card (Karte, Vorgabe), boxes (Kästen), sheet (Kalenderblatt), line (eine Zeile), flip (Klappzahlen),
   * rings (Kreise), banner (Banner mit Foto); fehlt bei älteren Servern */
  design?: CountdownDesign;
  /** Gewählte Angaben (Tage, Stunden, Minuten, Sekunden); null oder fehlt: automatisch immer zwei passende */
  units?: CountdownUnit[] | null;
  /** Nur bei rings: each = ein Kreis je Angabe, one = ein Kreis für alles */
  ring?: 'each' | 'one';
  /** Startzeitpunkt der Kreise (Pflicht bei rings), Datum JJJJ-MM-TT und Uhrzeit HH:MM in der Zeitzone der Installation */
  from_date?: string | null;
  from_time?: string | null;
  /** Startzeitpunkt der Kreise in UTC (vom Server berechnet) */
  from_at?: string | null;
  /** Nur bei banner: hochgeladenes Foto (Kennung im Bildspeicher) oder Foto aus der Galerie; eines davon */
  image?: string | null;
  photo_id?: number | null;
  /** Adresse des Banner-Fotos für den Lesenden; null ohne Recht darauf (dann die Hauptfarbe) */
  image_url?: string | null;
  /** Beginn und Ende in UTC (vom Server berechnet); starts_at null: wie nach dem Ende */
  starts_at: string | null;
  ends_at: string | null;
  /** Zeitzone der Installation (z. B. Europe/Berlin): Restzeit nach Kalender in dieser Zone; fehlt in der Vorschau */
  timezone?: string;
}
/** Knopf mit Link: https:, mailto:, tel: oder eine Seite der App (#/…) */
export interface ButtonBlock extends BlockBase {
  type: 'button';
  label: string;
  url: string;
  style: 'primary' | 'secondary';
}
/** Termin im Block „Nächste Termine“ (wie PublicEvent, ohne Beschreibung) */
export interface BlockEvent {
  id: number;
  title: string;
  start_date: string;
  start_time: string | null;
  end_date: string | null;
  end_time: string | null;
  all_day: boolean;
  start: string;
  end: string;
  location: string;
}
/** Nächste Termine: die nächsten count ab heute (vom Server, immer aktuell; leer ohne Recht auf Termine) */
export interface EventsBlock extends BlockBase {
  type: 'events';
  title: string;
  count: number;
  events: BlockEvent[];
}
/** Neueste Beiträge: die letzten count (vom Server, immer aktuell; leer ohne Recht auf News oder wenn die Quelle nicht antwortet) */
export interface NewsBlock extends BlockBase {
  type: 'news';
  title: string;
  count: number;
  news: { id: string; title: string; date: string; excerpt: string; image: string | null; link: string }[];
}
/** Person im Block „Ansprechpartner“: E-Mail und Handynummer nur mit view_personal */
export interface BlockContact {
  name: string;
  photo_url: string | null;
  email?: string;
  phone?: string;
}
/** Ansprechpartner: ausgewählte Ämter mit den Inhabern ihrer laufenden Amtszeit (vom Server) */
export interface ContactsBlock extends BlockBase {
  type: 'contacts';
  title: string;
  office_ids: number[];
  /** holder_title: Einzahl des Amts wie in GET /offices, fehlt bei älteren Servern */
  offices: { id: number; title: string; holder_title?: string | null; holders: BlockContact[] }[];
}
/** Hinweis-Kasten: kurzer reiner Text, farbig */
export interface NoticeBlock extends BlockBase {
  type: 'notice';
  title: string;
  text: string;
  tone: 'info' | 'warning' | 'success';
}
/** Trennlinie oder Abstand */
export interface DividerBlock extends BlockBase {
  type: 'divider';
  style: 'line' | 'space';
}
/** Ablauf/Zeitplan: Zeit (freier kurzer Text) und Programmpunkt */
export interface ScheduleBlock extends BlockBase {
  type: 'schedule';
  title: string;
  items: { time: string; text: string }[];
}
/** Zahlen/Fakten: Wert und Bezeichnung nebeneinander */
export interface FactsBlock extends BlockBase {
  type: 'facts';
  title: string;
  items: { value: string; label: string }[];
}
export type Block =
  | TextBlock
  | CountdownBlock
  | ButtonBlock
  | EventsBlock
  | NewsBlock
  | ContactsBlock
  | NoticeBlock
  | DividerBlock
  | ScheduleBlock
  | FactsBlock
  | PollBlock
  | AlbumBlock
  | DocumentBlock
  | SponsorsBlock
  | MapBlock
  | ImageBlock;
/** Eigenes Bild (nicht aus der Galerie), hochgeladen über POST /rich-images; url null nur für die Pflege, wenn es fehlt */
export interface ImageBlock extends BlockBase {
  type: 'image';
  image: string;
  alt: string;
  caption: string;
  size: 'small' | 'medium' | 'full';
  url: string | null;
  width: number;
  height: number;
}
/** Karte zur Anfahrt: Ort als Text, die App öffnet ihn in der Karten-App des Geräts */
export interface MapBlock extends BlockBase {
  type: 'map';
  title: string;
  place: string;
}
/** Dokument zum Herunterladen (vom Server); null nur für die Pflege, wenn es fehlt oder nicht sichtbar ist */
export interface DocumentBlock extends BlockBase {
  type: 'document';
  document_id: number;
  document: { id: number; title: string; ext: string; kind: 'pdf' | 'image' | 'file'; size: number; date: string; url: string } | null;
}
/** Sponsoren mit Logo und Link in ihrer Reihenfolge (vom Server) */
export interface SponsorsBlock extends BlockBase {
  type: 'sponsors';
  title: string;
  sponsors: Sponsor[];
}
/** Umfrage einbinden: Stand der Umfrage (vom Server); null nur für die Pflege, wenn sie fehlt */
export interface PollBlock extends BlockBase {
  type: 'poll';
  poll_id: number;
  poll: { id: number; title: string; status: 'running' | 'ended'; ends_at: string | null; has_voted: boolean } | null;
}
/** Album: einige Bilder mit Weg zum Album (vom Server); null nur für die Pflege, wenn es nichts zu sehen gibt */
export interface AlbumBlock extends BlockBase {
  type: 'album';
  album_id: number;
  count: number;
  album: {
    id: number;
    title: string;
    year: string;
    total: number;
    photos: { id: number; thumb: string; large: string; width: number; height: number }[];
  } | null;
}
/** Zum Speichern: wie gelesen, ohne die vom Server berechneten Felder (werden ignoriert). */
export type BlockInput =
  | (Omit<TextBlock, 'id'> & { id?: string })
  | (Omit<CountdownBlock, 'id' | 'starts_at' | 'ends_at' | 'event_title' | 'from_at' | 'image_url'> & { id?: string })
  | (Omit<ButtonBlock, 'id'> & { id?: string })
  | (Omit<EventsBlock, 'id' | 'events'> & { id?: string })
  | (Omit<NewsBlock, 'id' | 'news'> & { id?: string })
  | (Omit<ContactsBlock, 'id' | 'offices'> & { id?: string })
  | (Omit<NoticeBlock, 'id'> & { id?: string })
  | (Omit<DividerBlock, 'id'> & { id?: string })
  | (Omit<ScheduleBlock, 'id'> & { id?: string })
  | (Omit<FactsBlock, 'id'> & { id?: string })
  | (Omit<PollBlock, 'id' | 'poll'> & { id?: string })
  | (Omit<AlbumBlock, 'id' | 'album'> & { id?: string })
  | (Omit<DocumentBlock, 'id' | 'document'> & { id?: string })
  | (Omit<SponsorsBlock, 'id' | 'sponsors'> & { id?: string })
  | (Omit<MapBlock, 'id'> & { id?: string })
  | (Omit<ImageBlock, 'id' | 'url' | 'width' | 'height'> & { id?: string });
