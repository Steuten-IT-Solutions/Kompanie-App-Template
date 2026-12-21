import { formatNumber } from '../format';

// Gemeinsame Hilfen für Inventar, Vormerkungen und Ausrüstung (eigene Datei, damit sich die Ansichten nicht im Kreis
// importieren).

export const numberFmt = { format: (n: number) => formatNumber(n, { maximumFractionDigits: 3 }) };

/** Menge mit Einheit, z. B. „2,5 kg“. */
export function formatQuantity(quantity: number, unit: string | null): string {
  const n = numberFmt.format(quantity);
  return unit ? `${n} ${unit}` : n;
}

/** Menge als Text für ein Eingabefeld (ohne Tausenderpunkte). */
export const asText = (n: number) => numberFmt.format(n).replace(/\./g, '');

/** Heute als JJJJ-MM-TT (Ortszeit des Geräts). */
export const todayIso = (): string => {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};
