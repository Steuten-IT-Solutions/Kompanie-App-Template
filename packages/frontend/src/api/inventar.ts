// Typen der API (../api.ts): Inventar und Ausrüstung.

/** Eintrag im Inventar (Issue #6): ein Ort je Eintrag. */
export interface InventoryItem {
  id: number;
  /** Material der Materialliste (Bezeichnung, Einheit und Kategorie gelten für alle Orte) */
  material_id: number | null;
  title: string;
  quantity: number;
  unit: string | null;
  location: string;
  category: string | null;
  note: string | null;
  created_by_name: string | null;
  created_at: string;
  updated_by_name: string | null;
  updated_at: string;
}

/** Ein Material der Materialliste im Inventar. */
export interface InventoryMaterial {
  id: number;
  title: string;
  unit: string | null;
  category: string | null;
}

/** Felder zum Anlegen und Ändern; Mengen auch als Text mit Komma. Anlegen mit material_id oder title (+ unit, category). */
export interface InventoryInput {
  material_id?: number;
  title?: string;
  quantity?: number | string;
  location?: string;
  unit?: string;
  category?: string;
  note?: string;
  reason?: string;
}

export type InventoryChange = { old: string | number | null; new: string | number | null };

export interface InventoryMove {
  from: string;
  to: string;
  quantity: number;
  source_id: number;
  target_id: number;
  source_removed?: boolean;
}

/** Ausgegebene Ausrüstung (Issue #575): Material aus dem Inventar bei einer Person. */
export interface InventoryIssue {
  id: number;
  item_id: number;
  material_id: number | null;
  /** null: Konto gelöscht (name ist der gespeicherte Name) */
  user_id: number | null;
  name: string;
  deleted: boolean;
  title: string;
  category: string | null;
  unit: string | null;
  /** Ort, von dem es ausgegeben wurde (Vorgabe beim Zurücknehmen) */
  location: string;
  quantity: number;
  issued_on: string;
  note: string | null;
  issued_by_name: string | null;
  /** Aus dieser Vormerkung ausgegeben (sonst null) */
  reservation_id?: number | null;
  /** Zurück bis (letzter Tag der Vormerkung), sonst null */
  due_on?: string | null;
  /** Rückgabedatum vorbei */
  overdue?: boolean;
}

/**
 * Vormerkung: Material für eine Person an ganzen Tagen. state: reserved (kommt noch), due (heute abzuholen), expired
 * (nicht abgeholt), issued (ausgegeben, noch nicht ganz zurück), returned, cancelled.
 */
export interface InventoryReservation {
  id: number;
  material_id: number;
  user_id: number | null;
  name: string;
  deleted: boolean;
  title: string;
  category: string | null;
  unit: string | null;
  quantity: number;
  starts_on: string;
  ends_on: string;
  note: string | null;
  state: 'reserved' | 'due' | 'expired' | 'issued' | 'returned' | 'cancelled';
  overdue: boolean;
  issues: { id: number; item_id: number; location: string; quantity: number }[];
  created_by_name: string | null;
  created_at: string;
}

export interface InventoryReservationInput {
  material_id?: number;
  user_id?: number;
  quantity?: number | string;
  starts_on?: string;
  ends_on?: string;
  note?: string;
}

/** Ausgeben bzw. Zurücknehmen im Verlauf (changes.issue / changes.return) */
export interface InventoryIssueLog {
  issue_id: number;
  user_id: number | null;
  name: string;
  quantity: number;
  date?: string;
  note?: string;
}

export interface InventoryLogEntry {
  id: number;
  item_id: number;
  action: 'create' | 'update' | 'move' | 'delete' | 'issue' | 'return';
  changes: Partial<Record<'title' | 'quantity' | 'unit' | 'location' | 'category' | 'note', InventoryChange>> & {
    move?: InventoryMove;
    issue?: InventoryIssueLog;
    return?: InventoryIssueLog;
  };
  reason: string | null;
  title: string;
  unit: string | null;
  location: string;
  user_id: number;
  user_name: string | null;
  created_at: string;
}
