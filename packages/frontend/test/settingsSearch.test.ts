// Suche in den Einstellungen (src/settingsSearch.ts)
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { test } from 'node:test';
import { searchSettings, SETTINGS_ENTRIES } from '../src/settingsSearch.ts';

const pages = [
  { id: 'email', title: 'E-Mail', group: 'Verbindungen' },
  { id: 'google', title: 'Google-Zugang', group: 'Verbindungen' },
  { id: 'sprachen', title: 'Sprachen', group: 'App' },
  { id: 'datensicherung', title: 'Datensicherung', group: 'Betrieb' },
];
const found = (q: string) => searchSettings(pages, q).map((h) => h.page);

test('Findet Titel, Gruppe, Einstellungen und andere Wörter dafür', () => {
  assert.deepEqual(found('mail'), ['email']);
  assert.deepEqual(found('verbindungen'), ['email', 'google']);
  assert.deepEqual(found('smtp'), ['email']);
  assert.deepEqual(found('backup'), ['datensicherung']);
  assert.deepEqual(found('ubersetz'), ['sprachen'], 'ohne Akzente');
  assert.deepEqual(found('  '), []);
  assert.deepEqual(found('gibtesnicht'), []);
});

test('Mehrere Wörter müssen alle passen; genannt werden nur die passenden Einstellungen', () => {
  assert.deepEqual(searchSettings(pages, 'sicherung server'), [
    { page: 'datensicherung', title: 'Datensicherung', labels: ['Sicherungen auf dem Server'] },
  ]);
  assert.deepEqual(found('smtp backup'), []);
});

test('Seiten, die nicht angezeigt werden, findet auch die Suche nicht', () => {
  assert.deepEqual(searchSettings(pages, 'Erfassung je Person'), []);
});

test('Jede genannte Einstellung und jede Seite gibt es noch in der App', () => {
  const src = new URL('../src/', import.meta.url);
  const code = readdirSync(src, { recursive: true, encoding: 'utf8' })
    .filter((f) => /\.tsx$/.test(f))
    .map((f) => readFileSync(new URL(f.replaceAll('\\', '/'), src), 'utf8'))
    .join('\n');
  for (const e of SETTINGS_ENTRIES) {
    assert.ok(code.includes(`t('${e.label}'`), `„${e.label}“ steht nicht mehr in der App`);
    assert.ok(code.includes(`{ id: '${e.page}', group: `), `Seite ${e.page} gibt es nicht mehr`);
  }
});
