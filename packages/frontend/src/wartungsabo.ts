/**
 * Wartungsabo laut Update-Liste (UpdateStatus.maintenance): Text für Admins unter Einstellungen → Zustand und Updates.
 * Nach dem Ende gibt es keine neuen Versionen mehr, auch keine Sicherheitsupdates; die App läuft weiter.
 */
import type { MaintenanceContract } from './api';
import { formatNumber } from './format';
import { t } from './i18n';

/** JJJJ-MM-TT → TT.MM.JJJJ (ohne Zeitzone: das Datum steht so in der Liste) */
export function dayText(iso: string): string {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);
  return m ? `${m[3]}.${m[2]}.${m[1]}` : iso;
}

/** null = keine Angabe (nichts anzeigen) */
export function maintenanceText(maintenance: string | null | undefined, ended: boolean | undefined): string | null {
  if (!maintenance) return null;
  if (maintenance === 'unbefristet') return t('Ablauf Wartungsvertrag: unbefristet.');
  if (ended) {
    return t(
      'Ablauf Wartungsvertrag: {date} (abgelaufen). Die App läuft mit dieser Version weiter; neue Versionen, auch Sicherheitsupdates, gibt es erst nach einer Verlängerung.',
      { date: dayText(maintenance) },
    );
  }
  return t('Ablauf Wartungsvertrag: {date}. Bis dahin bekommt die App neue Versionen.', { date: dayText(maintenance) });
}

/**
 * Wartungsvertrag laut Cockpit: wann und für welchen Betrag er sich verlängert, sonst wann er ausläuft. Hat Vorrang vor
 * der Angabe aus der Update-Liste, weil er aktuell ist (stündlich mit der Statusmeldung) und den Betrag kennt.
 */
export function contractText(contract: MaintenanceContract | null | undefined, ended: boolean | undefined): string | null {
  if (!contract) return null;
  const r = contract.renewal;
  if (r) {
    const amount = formatNumber(r.amountCents / 100, { style: 'currency', currency: r.currency });
    return r.months === 1
      ? t('Der Wartungsvertrag verlängert sich am {date} um einen Monat für {amount}.', { date: dayText(r.date), amount })
      : t('Der Wartungsvertrag verlängert sich am {date} um {months} Monate für {amount}.', {
          date: dayText(r.date),
          months: r.months,
          amount,
        });
  }
  if (ended) {
    return t(
      'Ablauf Wartungsvertrag: {date} (abgelaufen). Die App läuft mit dieser Version weiter; neue Versionen, auch Sicherheitsupdates, gibt es erst nach einer Verlängerung.',
      { date: dayText(contract.until) },
    );
  }
  return t('Der Wartungsvertrag läuft am {date} aus. Danach gibt es keine neuen Versionen mehr, auch keine Sicherheitsupdates.', {
    date: dayText(contract.until),
  });
}
