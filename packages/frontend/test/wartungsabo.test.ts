// Wartungsabo unter Einstellungen → Zustand und Updates (src/wartungsabo.ts).
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { contractText, dayText, maintenanceText } from '../src/wartungsabo.ts';

test('ohne Angabe nichts anzeigen', () => {
  assert.equal(maintenanceText(null, false), null);
  assert.equal(maintenanceText(undefined, undefined), null);
});

test('laufende Wartung nennt das Datum', () => {
  assert.equal(maintenanceText('2027-06-30', false), 'Ablauf Wartungsvertrag: 30.06.2027. Bis dahin bekommt die App neue Versionen.');
});

test('nach dem Ende: weiterlaufen, keine Sicherheitsupdates', () => {
  const t = maintenanceText('2026-11-20', true) ?? '';
  assert.match(t, /^Ablauf Wartungsvertrag: 20\.11\.2026 \(abgelaufen\)\./);
  assert.match(t, /auch Sicherheitsupdates/);
});

test('unbefristet und unbekannte Angaben', () => {
  assert.equal(maintenanceText('unbefristet', false), 'Ablauf Wartungsvertrag: unbefristet.');
  assert.equal(dayText('morgen'), 'morgen');
});

// Vertrag laut Cockpit (Antwort auf die Statusmeldung): Verlängerung mit Betrag oder Ablauf.
test('Vertrag mit Verlängerung nennt Datum, Monate und Betrag', () => {
  const renewal = { date: '2027-01-01', months: 12, amountCents: 12000, currency: 'EUR' };
  const text = contractText({ until: '2026-12-31', renewal }, false) ?? '';
  assert.match(text, /^Der Wartungsvertrag verlängert sich am 01\.01\.2027 um 12 Monate für 120,00\s€\.$/);
  assert.match(contractText({ until: '2026-12-31', renewal: { ...renewal, months: 1 } }, false) ?? '', /um einen Monat für/);
});

test('Vertrag ohne Verlängerung nennt das Ende, danach den Ablauf', () => {
  assert.match(contractText({ until: '2026-12-31', renewal: null }, false) ?? '', /^Der Wartungsvertrag läuft am 31\.12\.2026 aus\./);
  assert.match(contractText({ until: '2026-12-31', renewal: null }, true) ?? '', /Ablauf Wartungsvertrag: 31\.12\.2026 \(abgelaufen\)/);
  assert.equal(contractText(null, false), null);
});
