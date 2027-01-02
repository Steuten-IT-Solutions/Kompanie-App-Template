// Anmeldung, die auf dem Gerät nicht ankommt (src/loginRepair.ts): wann prüfen, wann zurücksetzen, wann nur ein Hinweis.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  AFTER_FAILURE,
  AFTER_LOGIN,
  AFTER_RESET,
  RESET_KEY,
  RETRY_MS,
  afterCheck,
  afterStart,
  readResetAt,
  restore,
  snapshot,
  takeLoginParam,
  withLoginParam,
} from '../src/loginRepair.ts';

test('withLoginParam setzt den Wert, auch neben anderen Parametern und vor der Raute', () => {
  assert.equal(withLoginParam('https://example.org/app/', '1'), 'https://example.org/app/?anmeldung=1');
  assert.equal(
    withLoginParam('https://example.org/?kompanie_app=index#/termine', '1'),
    'https://example.org/?kompanie_app=index&anmeldung=1#/termine',
  );
  assert.equal(withLoginParam('https://example.org/app/?anmeldung=1', AFTER_RESET), 'https://example.org/app/?anmeldung=zurueckgesetzt');
  // Relativ: bezogen auf die aktuelle Adresse, Ergebnis ohne Domain
  assert.equal(withLoginParam('./', '1', 'https://example.org/verein/app/#/x'), '/verein/app/?anmeldung=1');
});

test('takeLoginParam liest den Wert und lässt den Rest der Adresse stehen', () => {
  assert.deepEqual(takeLoginParam('https://example.org/app/?anmeldung=1#/termine'), {
    value: '1',
    rest: 'https://example.org/app/#/termine',
  });
  assert.deepEqual(takeLoginParam('https://example.org/?kompanie_app=index&anmeldung=zurueckgesetzt'), {
    value: 'zurueckgesetzt',
    rest: 'https://example.org/?kompanie_app=index',
  });
  assert.deepEqual(takeLoginParam('https://example.org/app/#/x'), { value: null, rest: 'https://example.org/app/#/x' });
});

test('afterStart prüft nur nach einer Anmeldung ohne angemeldete Person, nie in der Vorschau', () => {
  assert.equal(afterStart(AFTER_LOGIN, false, false), 'check');
  assert.equal(afterStart(AFTER_LOGIN, true, false), 'none');
  assert.equal(afterStart(AFTER_LOGIN, false, true), 'none');
  assert.equal(afterStart(AFTER_RESET, false, false), 'ask-login');
  assert.equal(afterStart(AFTER_RESET, true, false), 'none');
  assert.equal(afterStart(AFTER_FAILURE, false, false), 'failed');
  assert.equal(afterStart(AFTER_FAILURE, true, false), 'none');
  assert.equal(afterStart(AFTER_FAILURE, false, true), 'none');
  assert.equal(afterStart(null, false, false), 'none');
  assert.equal(afterStart('etwas', false, false), 'none');
});

test('afterCheck: angemeldet → neu laden, nicht angemeldet → zurücksetzen, beim zweiten Mal nur ein Hinweis', () => {
  const now = 1_800_000_000_000;
  assert.equal(afterCheck(200, null, now), 'reload');
  assert.equal(afterCheck(401, null, now), 'reset');
  assert.equal(afterCheck(403, null, now), 'reset');
  assert.equal(afterCheck(401, now - 60_000, now), 'hint');
  assert.equal(afterCheck(401, now - RETRY_MS, now), 'reset');
  // Zeitpunkt in der Zukunft (Uhr am Gerät verstellt): nicht als „eben zurückgesetzt“ werten
  assert.equal(afterCheck(401, now + 60_000, now), 'reset');
  // Keine Verbindung, Wartung, Störung: nichts tun
  assert.equal(afterCheck(null, null, now), 'none');
  assert.equal(afterCheck(503, null, now), 'none');
  assert.equal(afterCheck(500, null, now), 'none');
});

function memory(init: Record<string, string> = {}) {
  const data = new Map(Object.entries(init));
  return {
    get length() {
      return data.size;
    },
    key: (i: number) => [...data.keys()][i] ?? null,
    getItem: (k: string) => data.get(k) ?? null,
    setItem: (k: string, v: string) => void data.set(k, v),
    removeItem: (k: string) => void data.delete(k),
    clear: () => data.clear(),
    data,
  };
}

test('readResetAt liest nur gültige Zeitpunkte', () => {
  assert.equal(readResetAt(memory({ [RESET_KEY]: '123' })), 123);
  assert.equal(readResetAt(memory({ [RESET_KEY]: 'kaputt' })), null);
  assert.equal(readResetAt(memory()), null);
  assert.equal(readResetAt(null), null);
});

test('snapshot und restore retten Einstellungen und Warteschlangen über das Zurücksetzen', () => {
  const store = memory({ 'kompanie-locale': 'en', 'kompanie-offline/anwesenheit': '{"user":3,"items":{}}' });
  const saved = snapshot(store);
  store.clear();
  store.setItem('kompanie-locale', 'de');
  restore(store, saved);
  // Was inzwischen neu gesetzt wurde, bleibt; Fehlendes kommt zurück.
  assert.equal(store.getItem('kompanie-locale'), 'de');
  assert.equal(store.getItem('kompanie-offline/anwesenheit'), '{"user":3,"items":{}}');
});
