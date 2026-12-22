// Typen der API (../api.ts): Eigenes Konto: Geräte, KI-Zugang, zweiter Faktor.

/** Ein Zugang für KI-Assistenten (Plan „MCP-Server“); Zeiten als Unix-Zeit (Sekunden). */
export interface AiToken {
  id: number;
  client: string;
  scope: 'read' | 'write';
  created_at: number;
  last_used_at: number | null;
  valid_until: number;
  expired: boolean;
  /** Beim Verbinden angehakte Bereiche; null = alle (Zugang von vor den Häkchen; ältere Server: fehlt) */
  areas?: string[] | null;
  /** Nur in der Liste aller Zugänge (Einstellungen) */
  user_id?: number;
  user_name?: string;
}

/** Ein Gerät, auf dem die Person angemeldet ist; browser und system leer, solange unbekannt; Zeiten in Unix-Sekunden */
export interface Device {
  id: number;
  current: boolean;
  browser: string;
  system: string;
  remember: boolean;
  created_at: number;
  last_seen_at: number;
}

/** Schlüssel für die Authenticator-App; uri als QR-Code */
export interface SecondFactorSetup {
  secret: string;
  uri: string;
}

export interface AiAccess {
  enabled: boolean;
  /** Adresse des MCP-Endpunkts zum Eintragen im KI-Assistenten (ältere Server: fehlt) */
  mcp_url?: string;
  /** Anmeldung per OAuth möglich (ältere Server: fehlt) */
  oauth?: boolean;
  tokens: AiToken[];
}

/** Anfrage eines KI-Assistenten, die die angemeldete Person annimmt oder ablehnt (#/ki-zugang/<Schlüssel>). */
export interface OAuthRequest {
  client: string;
  client_host: string;
  redirect_host: string;
  scope: 'read' | 'write';
  installation: string;
  /** Bereiche zum Anhaken: nur die, in denen die Person etwas lesen oder ändern könnte (ältere Server: fehlt) */
  areas?: { key: string; label: string }[];
}
