import { readdirSync } from 'node:fs';

// Die E2E-Tests laufen in der CI in vier Teilen gleichzeitig, jeder mit eigener, frischer Installation. Innerhalb eines Teils
// laufen die Dateien in der Reihenfolge ihrer Nummern. Eine Datei darf nur auf Daten von Dateien desselben Teils aufbauen:
// - 04 und 09 brauchen Punkte und Katalog aus 01; 11, 12 und 16 den öffentlichen Termin aus 09
// - 20 braucht die Dienstgrade aus 18
// Eine neue Datei in den Teil eintragen, zu dessen Daten sie passt, sonst in den kürzesten.
export const TEILE: Record<string, string[]> = {
  1: ['01', '04', '09', '10', '11', '12', '16'],
  2: ['06', '15', '18', '20'],
  3: ['02', '03', '05', '07', '08', '17', '25'],
  4: ['13', '14', '19', '21', '22', '23', '24'],
};

/** Testdateien des Teils (KOMPANIE_E2E_TEIL), ohne Angabe alle. Bricht ab, wenn eine Datei in keinem oder mehreren Teilen steht. */
export function testDateien(teil: string | undefined): string | string[] {
  const vorhanden = readdirSync(new URL('./app', import.meta.url))
    .filter((f) => f.endsWith('.spec.ts'))
    .map((f) => f.split('-')[0])
    .sort();
  const eingeteilt = Object.values(TEILE).flat().sort();
  if (vorhanden.join() !== eingeteilt.join()) {
    throw new Error(
      `e2e/teile.ts: Jede Datei in e2e/app/ muss in genau einem Teil stehen.\nVorhanden:  ${vorhanden.join(' ')}\nEingeteilt: ${eingeteilt.join(' ')}`,
    );
  }
  if (!teil) return 'app/*.spec.ts';
  const nummern = TEILE[teil];
  if (!nummern) throw new Error(`KOMPANIE_E2E_TEIL=${teil}: Es gibt nur die Teile ${Object.keys(TEILE).join(', ')}.`);
  return nummern.map((n) => `app/${n}-*.spec.ts`);
}
