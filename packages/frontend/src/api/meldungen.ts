// Typen der API (../api.ts): Fehlermeldungen.

export type ReportStatus = 'open' | 'closed' | 'forwarded';

/** Eigene Fehlermeldung mit Stand (GET /reports/mine) */
export interface MyReport {
  id: number;
  status: ReportStatus;
  description: string;
  /** Unix-Zeit */
  created: number;
  reason: string | null;
  reviewed_at: number | null;
}

/** Fehlermeldung im Eingang der Admins (review_reports) */
export interface ReviewReport {
  id: number;
  status: ReportStatus;
  description: string;
  expected: string;
  page: string;
  version: string;
  variant: string;
  user_agent: string;
  role: string;
  last_error: string | null;
  user_id: number | null;
  name: string | null;
  /** Name geht beim Weiterleiten an die Betreuer mit */
  share_name: boolean;
  /** Bildschirmfoto vorhanden (nur offene) */
  screenshot: boolean;
  created: number;
  reason: string | null;
  reviewed_by: string | null;
  reviewed_at: number | null;
}

/** Formular „Fehler melden“: Zeitmarke (Zeitfalle) und die Angaben, die der Server beifügt. */
export interface ReportForm {
  token: string;
  /** Frühestens so viele Sekunden nach dem Öffnen absendbar */
  minSeconds: number;
  /** Höchstgröße des Bildschirmfotos in Bytes */
  maxBytes: number;
  /** Die Admins können Meldungen an die Betreuer weiterleiten; fehlt bei älteren Servern */
  forward?: boolean;
  details: { version: string; role: string };
}

export interface ReportInput {
  token: string;
  consent: boolean;
  description: string;
  expected?: string;
  page: string;
  userAgent: string;
  lastError?: string | null;
  includeName?: boolean;
  screenshot?: { type: string; data: string } | null;
  /** Verstecktes Feld gegen Programme (bleibt leer) */
  website?: string;
}
