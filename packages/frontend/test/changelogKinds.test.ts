// Arten der Änderungen in „Was ist neu“ (src/changelogKinds.ts): Reihenfolge, Zählung, unbekannte Arten.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { ChangelogSection } from '../src/changelogFocus.ts';
import { kindCounts, kindKey, sortSections } from '../src/changelogKinds.ts';

const section = (art: string, n: number): ChangelogSection => ({
  art,
  eintraege: Array.from({ length: n }, (_, i) => ({ id: `e${art}${i}`, titel: null, html: '' })),
});

test('kindKey kennt die fünf Arten des Changelogs', () => {
  assert.equal(kindKey('Neu'), 'neu');
  assert.equal(kindKey('Geändert'), 'geaendert');
  assert.equal(kindKey('Behoben'), 'behoben');
  assert.equal(kindKey('Entfernt'), 'entfernt');
  assert.equal(kindKey('Sicherheit'), 'sicherheit');
  assert.equal(kindKey('Sonstiges'), null);
});

test('sortSections ordnet fest: Neu, Geändert, Behoben, Entfernt, Sicherheit, Unbekanntes zuletzt', () => {
  const sorted = sortSections([section('Behoben', 1), section('Sonstiges', 1), section('Sicherheit', 1), section('Neu', 2)]);
  assert.deepEqual(
    sorted.map((a) => a.art),
    ['Neu', 'Behoben', 'Sicherheit', 'Sonstiges'],
  );
});

test('sortSections lässt leere Unterabschnitte weg', () => {
  assert.deepEqual(
    sortSections([section('Neu', 0), section('Behoben', 1)]).map((a) => a.art),
    ['Behoben'],
  );
});

test('kindCounts zählt je Art in fester Reihenfolge, ohne leere und unbekannte', () => {
  assert.deepEqual(kindCounts([section('Behoben', 3), section('Neu', 6), section('Geändert', 0), section('Sonstiges', 4)]), [
    { key: 'neu', count: 6 },
    { key: 'behoben', count: 3 },
  ]);
  assert.deepEqual(kindCounts([]), []);
});
