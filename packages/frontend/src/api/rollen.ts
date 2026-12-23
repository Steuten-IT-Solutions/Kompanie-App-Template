// Typen der API (../api.ts): Rollen und Aufnahmen.
import type { Capability, Level } from './app';

export interface RoleInfo {
  key: Level;
  label: string;
  points_factor: number;
  /** Als Zusatzrolle vergebbar (eigene Rollen, nicht Gast, Mitglied, Admin; Issue #66) */
  extra?: boolean;
  /** Gehört zur Kompanie (Recht member, nicht Admin): nur dazu gibt es Zusatzrollen; fehlt bei älteren Servern */
  company?: boolean;
  /** Beim Anlegen von Konten wählbar (Mitglied immer, eigene Rollen nach Einstellung) */
  new_accounts?: boolean;
  /** Wer Mitglieder anlegen darf, macht Personen dieser Rolle zum Mitglied (z. B. Anwärter) */
  promotable?: boolean;
}

/** Für Einstellungen → Rollen (nur Admins). */
export interface RoleAdmin extends RoleInfo {
  capabilities: Capability[];
  /** Personen mit dieser Rolle, als Grundrolle oder als Zusatzrolle */
  users: number;
  /** Davon als Zusatzrolle */
  extra_users?: number;
  system: boolean;
  deletable: boolean;
  /** Anwärter-Rolle (als Grund- oder Zusatzrolle, Aufnahmen); fehlen bei älteren Servern */
  admission_extra?: boolean;
  /** Voraussetzung für die Aufnahme: Teilnahmen an Terminen dieser Art (null: keine) … */
  admission_kind?: string | null;
  admission_count?: number;
  /** … und Mindestdauer als Anwärter in Monaten (0: keine); 0/null, wenn admission_rule mehr ausdrückt */
  admission_months?: number;
  /** Voraussetzung als Baum aus UND/ODER-Gruppen (fehlt bei älteren Servern) */
  admission_rule?: AdmissionRuleNode;
}

export type RoleInput = {
  label?: string;
  capabilities?: Capability[];
  points_factor?: number | string;
  new_accounts?: boolean;
  promotable?: boolean;
  admission_extra?: boolean;
  admission_kind?: string | null;
  admission_count?: number | string;
  admission_months?: number | string;
  admission_rule?: AdmissionRuleNode;
};

/** Voraussetzung für die Aufnahme (Server: Domain\AdmissionRule): Gruppen mit UND/ODER, beliebig tief. */
export type AdmissionRuleNode =
  | { type: 'group'; op: 'and' | 'or'; items: AdmissionRuleNode[] }
  | { type: 'attendance'; kind: string; count: number }
  | { type: 'duration'; months: number };

/** Ausgewertete Voraussetzung einer Person: jeder Knoten mit Stand, Gruppen mit ihren ausgewerteten items. */
export interface AdmissionRuleResult {
  type: 'group' | 'attendance' | 'duration';
  status: 'fulfilled' | 'open' | 'unknown';
  /** Tag, an dem der Knoten erfüllt wurde */
  on: string | null;
  op?: 'and' | 'or';
  items?: AdmissionRuleResult[];
  kind?: string;
  count?: number;
  attended?: number;
  missing?: number;
  months?: number;
  /** Dauer: Tag, ab dem sie erfüllt ist (null ohne „Anwärter seit“) */
  due?: string | null;
  /** erfüllt oder bald erfüllt (höchstens 1 Teilnahme fehlt bzw. Dauer in höchstens 30 Tagen); fehlt bei älteren Servern */
  soon?: boolean;
}

/** Stand eines Anwärters für die Aufnahme als Mitglied (GET /admissions, Mitgliedsseite). */
export interface Admission {
  id: number;
  name: string;
  /** Bezeichnung und Schlüssel der Anwärter-Rolle */
  role: string;
  role_key: Level;
  /** base: Grundrolle wird Mitglied; extra: die Zusatzrolle wird entfernt */
  way: 'base' | 'extra';
  /** Anwärter seit (JJJJ-MM-TT); null, wenn unbekannt */
  since: string | null;
  kind: string | null;
  /** Nötige Teilnahmen (0: keine) und Mindestdauer in Monaten (0: keine) */
  count: number;
  months: number;
  attended: number;
  missing: number;
  /** Tag, ab dem die Mindestdauer erfüllt ist */
  months_on: string | null;
  /** Tag, an dem alles erfüllt war */
  fulfilled_on: string | null;
  /** fulfilled: erfüllt; open: noch nicht; none: Rolle ohne Voraussetzung */
  status: 'fulfilled' | 'open' | 'none';
  /** Noch nicht erfüllt, aber kurz davor („Bald erfüllt“); fehlt bei älteren Servern */
  soon?: boolean;
  /** Ausgewertete Voraussetzung (null ohne; fehlt bei älteren Servern) */
  result?: AdmissionRuleResult | null;
}
