import { can, config } from '../../api';
import brand from '../../generated/brand';

export const sec = brand.labels.sections;

/** Bereich an und das Recht dazu (Punkte bzw. Strafen vergeben sind getrennte Rechte). */
export const canPoints = (): boolean => !!config?.features.points && can('manage_points');
export const canPenalties = (): boolean => !!config?.features.penalties && can('manage_penalties');
export const canRanks = (): boolean => !!config?.features.ranks && can('manage_ranks');
// Leserechte (Rechte in Lesen und Schreiben aufgeteilt): Punkte und Strafen der Mitglieder sehen, ohne zu buchen
export const seePoints = (): boolean => !!config?.features.points && can('view_points');
export const seePenalties = (): boolean => !!config?.features.penalties && can('view_penalties');

export type Run = (action: () => Promise<unknown>, msg: string) => Promise<void>;
