// Suche in der Dokumentenliste (src/docSearch.ts): Umlaute, Wortanfänge, Wortteile, Tippfehler, mehrere Wörter.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { buildIndex, indexTerms, normalizeTerm, searchDocuments, tokenize, typoDistance } from '../src/docSearch.ts';

const docs = [
  { id: 1, title: 'Satzung 2026', category: 'Satzungen' },
  { id: 2, title: 'Protokoll Versammlung 15.05.2026', category: 'Protokolle Versammlung' },
  { id: 3, title: 'Bericht der Kassenprüfer', category: 'Protokolle JHV' },
  { id: 4, title: 'Anmeldung Schützenfest', category: '' },
  { id: 5, title: 'Lageplan Straße', category: '' },
  { id: 6, title: 'Klasse und Masse', category: '' },
];
const index = buildIndex(docs);
const ids = (query: string) => [...(searchDocuments(index, query)?.keys() ?? [])].sort((a, b) => a - b);

test('Leere Eingabe filtert nicht', () => {
  assert.equal(searchDocuments(index, ''), null);
  assert.equal(searchDocuments(index, '  · '), null);
});

test('Vergleich ohne Groß-/Kleinschreibung, Umlaute und ß ausgeschrieben', () => {
  assert.equal(normalizeTerm('Straße'), 'strasse');
  assert.equal(normalizeTerm('SCHÜTZEN'), 'schuetzen');
  assert.equal(normalizeTerm('Café'), 'cafe');
  assert.deepEqual(ids('schuetzenfest'), [4]);
  assert.deepEqual(ids('Schützenfest'), [4]);
  assert.deepEqual(ids('strasse'), [5]);
  assert.deepEqual(ids('SATZUNG'), [1]);
});

test('Wörter trennen an allem außer Buchstaben und Ziffern', () => {
  assert.deepEqual(tokenize('Protokoll 15.05.2026 – Kassenprüfer!'), ['Protokoll', '15', '05', '2026', 'Kassenprüfer']);
});

test('Wortanfänge und Wortteile langer Wörter', () => {
  assert.deepEqual(ids('Kasse'), [3]);
  assert.deepEqual(ids('Prüfer'), [3]);
  // Kürzer als 5 Zeichen kein eigener Wortteil; über einen Tippfehler („nfest“) kommt „Schützenfest“ trotzdem
  assert.deepEqual(ids('fest'), [4]);
  assert.deepEqual(indexTerms('Kassenprüfer').slice(0, 2), ['kassenpruefer', 'assenpruefer']);
  assert.equal(indexTerms('Kassenprüfer').at(-1), 'uefer');
  // Kurze Wörter nur als Ganzes
  assert.deepEqual(indexTerms('Klasse'), ['klasse']);
});

test('Tippfehler nur, wenn es exakt nichts gibt', () => {
  assert.deepEqual(ids('Kasenprüfer'), [3]);
  assert.deepEqual(ids('Satzunk'), [1]);
  // „Kasse“ trifft exakt „Kassenprüfer“, deshalb nicht auch „Klasse“ und „Masse“
  assert.deepEqual(ids('kasse'), [3]);
  assert.equal(typoDistance('abc'), 0);
  assert.equal(typoDistance('kasse'), 1);
  assert.equal(typoDistance('kassenpruefer'), 2);
});

test('Mehrere Wörter müssen alle vorkommen, auch in der Kategorie', () => {
  assert.deepEqual(ids('Protokoll 2026'), [2]);
  assert.deepEqual(ids('2026'), [1, 2]);
  assert.deepEqual(ids('JHV Bericht'), [3]);
  assert.deepEqual(ids('Satzung Protokoll'), []);
});

test('Treffer im Titel zählen mehr als in der Kategorie', () => {
  const ix = buildIndex([
    { id: 1, title: 'Liste', category: 'Satzungen' },
    { id: 2, title: 'Satzung', category: 'Weiteres' },
  ]);
  const hits = searchDocuments(ix, 'satzung')!;
  assert.ok(hits.get(2)! > hits.get(1)!);
});
