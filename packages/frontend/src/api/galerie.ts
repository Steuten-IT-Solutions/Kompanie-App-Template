// Typen der API (../api.ts): Galerie.
import type { TitleTranslations } from './uebersetzungen';

export interface GalleryAlbumSummary {
  id: number;
  title: string;
  /** Album der App (in der App änderbar) oder aus Google Drive; fehlt bei älteren Servern */
  source?: 'app' | 'drive';
  /** in der App änderbar (Alben der App, mit Drive als Ablage auch aus Drive); fehlt bei älteren Servern */
  editable?: boolean;
  /** Bilder und Videos zusammen */
  count: number;
  /** davon Videos; fehlt bei älteren Servern */
  video_count?: number;
  intern_count: number;
  cover: string | null;
}

export interface GalleryYear {
  year: string;
  albums: GalleryAlbumSummary[];
}

export interface GalleryPhoto {
  id: number;
  /** fehlt bei älteren Servern (dann ein Bild) */
  type?: 'image' | 'video';
  /** Vorschaubild; bei Videos '' ohne Vorschaubild */
  thumb: string;
  large: string;
  /** Video: Adresse zum Abspielen (Ausschnitte aus Drive), Dateityp und Dauer in Sekunden (0 unbekannt) */
  video?: string;
  mime?: string;
  duration?: number;
  /** Originalauflösung für die Großansicht: wird nach large nachgeladen; 404, wenn es sie nicht gibt (large bleibt) */
  original?: string;
  width: number;
  height: number;
  intern: boolean;
  /** in der App hochgeladen: intern/öffentlich lässt sich in der App umstellen (aus Drive nur über den Ordner); fehlt bei älteren Servern */
  upload?: boolean;
  /** in der App verschieben, intern stellen und löschen (mit Drive als Ablage auch Bilder aus Drive); fehlt bei älteren Servern */
  editable?: boolean;
  name: string;
  /** false: noch nicht aufbereitet; die Adressen erzeugen das Bild oder liefern vorerst einen Platzhalter */
  ready: boolean;
}

export interface GalleryAlbum {
  id: number;
  title: string;
  year: string;
  /** Album der App (in der App änderbar) oder aus Google Drive; fehlt bei älteren Servern */
  source?: 'app' | 'drive';
  /** in der App änderbar; fehlt bei älteren Servern */
  editable?: boolean;
  /** Knöpfe zum Herunterladen zeigen (je Bild in der Großansicht, das Album als ZIP); fehlt bei älteren Servern */
  downloads?: boolean;
  /** In der App gewähltes Titelbild der Übersicht, wenn hier zu sehen; null: automatisch; fehlt bei älteren Servern */
  cover_id?: number | null;
  photos: GalleryPhoto[];
}

/** Bild der Galerie, das sich nicht aufbereiten ließ (Einstellungen → Galerie). */
export type GallerySourceType = 'drive' | 'server';

/** Eingereichtes Bild oder Video (Issue #286, #350); user_id und user_name nur beim Prüfen */
export interface GallerySubmission {
  id: number;
  album_id: number;
  album: string;
  name: string;
  status: 'pending' | 'approved' | 'rejected';
  reason: string;
  created_at: string;
  reviewed_at: string | null;
  thumb: string | null;
  photo_id: number | null;
  type: 'image' | 'video';
  /** nur beim Prüfen offener Videos: zum Ansehen vor der Freigabe */
  video?: string;
  user_id?: number;
  user_name?: string;
  /** nur beim Prüfen: ob das freigegebene Bild in der Galerie intern ist (null ohne Bild) */
  intern?: boolean | null;
}

export interface GallerySubmissionsOwn {
  /** Einreichen erlaubt (Einstellungen → Galerie); fehlt bei älteren Servern (dann erlaubt) */
  enabled?: boolean;
  albums: { id: number; title: string; year: string }[];
  submissions: GallerySubmission[];
}

export interface GalleryReview {
  pending: GallerySubmission[];
  approved: GallerySubmission[];
}

/** Album in Einstellungen → Galerie: aus Drive oder nur in der App, mit Zahl der hochgeladenen Bilder */
export interface GalleryAdminAlbum {
  id: number;
  title: string;
  year: string;
  source: 'drive' | 'app';
  /** in der App änderbar; fehlt bei älteren Servern */
  editable?: boolean;
  uploads: number;
  drive_photos: number;
  /** Mit weiteren Sprachen: Titel je Sprache, '' = deutsch */
  translations?: TitleTranslations;
}

export interface GalleryAdminAlbumDetail {
  id: number;
  title: string;
  year: string;
  source: 'drive' | 'app';
  /** in der App änderbar; fehlt bei älteren Servern */
  editable?: boolean;
  /** thumb '' bei einem Video ohne Standbild */
  uploads: { id: number; type: 'image' | 'video'; name: string; intern: boolean; thumb: string; status: string; error: string }[];
  /** Mit weiteren Sprachen: Titel je Sprache, '' = deutsch */
  translations?: TitleTranslations;
}

export interface FailedPhoto {
  id: number;
  name: string;
  /** „Jahr · Album“ */
  album: string;
  intern: boolean;
  error: string;
  attempts: number;
  /** Video in einem Format, das die Galerie nicht abspielt (nur MP4 und WebM); fehlt bei älteren Servern */
  unsupported?: boolean;
  drive_url: string;
}
