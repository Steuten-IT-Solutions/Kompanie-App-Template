// Eintritt im persönlichen Zeitstrahl (src/joinEntry.ts): Jahr aus dem Eintrag und Platz zwischen den Amtszeiten.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { insertJoin, joinYearOf } from '../src/joinEntry.ts';

test('Jahr aus Jahr oder Datum, sonst null', () => {
  assert.equal(joinYearOf('2005'), 2005);
  assert.equal(joinYearOf('2005-04-01'), 2005);
  assert.equal(joinYearOf(''), null, 'Ehemalige ohne Eintritt');
  assert.equal(joinYearOf(null), null);
  assert.equal(joinYearOf(undefined), null);
});

const e = (key: string, start_year: number, current = false) => ({ key, term: { current, start_year } });
const keys = (list: { key: string }[]) => list.map((x) => x.key);

test('Eintritt nach Jahr zwischen den Amtszeiten, laufende bleiben oben', () => {
  const list = [e('laufend', 2010, true), e('a', 2020), e('b', 2012), e('c', 2001)];
  assert.deepEqual(keys(insertJoin(list, 2008, e('eintritt', 2008))), ['laufend', 'a', 'b', 'eintritt', 'c']);
  assert.deepEqual(keys(insertJoin(list, 1990, e('eintritt', 1990))), ['laufend', 'a', 'b', 'c', 'eintritt']);
  assert.deepEqual(keys(insertJoin(list, 2025, e('eintritt', 2025))), ['laufend', 'eintritt', 'a', 'b', 'c']);
});

test('Im selben Jahr wie ein Amt steht der Eintritt darunter', () => {
  assert.deepEqual(keys(insertJoin([e('a', 2012), e('b', 2001)], 2012, e('eintritt', 2012))), ['a', 'eintritt', 'b']);
});

test('Ohne Ämter nur der Eintritt', () => {
  assert.deepEqual(keys(insertJoin([], 2005, e('eintritt', 2005))), ['eintritt']);
});
