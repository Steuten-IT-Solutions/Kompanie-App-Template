// Hinweis „Neues App-Symbol“ in der installierten App (src/iconHint.ts)
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { iconHintDue, iconHintSeen, iconInstalled, iconVersion } from '../src/iconHint.ts';

function memory() {
  const data = new Map<string, string>();
  return { getItem: (k: string) => data.get(k) ?? null, setItem: (k: string, v: string) => void data.set(k, v) };
}

test('Kennung: eigenes Logo vor dem aus dem Paket, Testsystem eigens', () => {
  assert.equal(iconVersion('paket', null, false), 'paket');
  assert.equal(iconVersion('paket', 'https://example.org/app/marke/logo?v=abc', false), 'abc');
  assert.equal(iconVersion('paket', 'https://example.org/app/index.php?r=/marke/logo&v=abc', false), 'abc');
  assert.equal(iconVersion('paket', 'https://example.org/app/marke/logo?v=abc', true), 'abc-test');
  // Umstieg auf das gemeinsame Paket: dasselbe Symbol, nur jetzt in der Installation
  assert.equal(iconVersion('neutral', 'https://example.org/app/marke/logo?v=0123456789ab0000', false), '0123456789ab');
});

test('erster Start merkt sich das Symbol, ein neues meldet sich bis zum Wegtippen', () => {
  const s = memory();
  assert.equal(iconHintDue('a', s), false);
  assert.equal(iconHintDue('a', s), false);
  assert.equal(iconHintDue('b', s), true);
  assert.equal(iconHintDue('b', s), true);
  iconHintSeen('b', s);
  assert.equal(iconHintDue('b', s), false);
  assert.equal(iconHintDue('c', s), true);
  // Zurück zum installierten Symbol: nichts zu tun
  assert.equal(iconHintDue('a', s), false);
});

test('neu installiert: das jetzige Symbol gilt', () => {
  const s = memory();
  iconHintDue('a', s);
  iconInstalled('b', s);
  assert.equal(iconHintDue('b', s), false);
  assert.equal(iconHintDue('a', s), true);
});
