// Suche in der Dokumentenliste (src/docSearch.ts): Umlaute, Wortanfänge, Wortteile, Tippfehler, mehrere Wörter.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { buildIndex, indexTerms, makeSnippets, normalizeTerm, searchDocuments, tokenize, typoDistance } from '../src/docSearch.ts';

const docs = [
  { id: 1, title: 'Satzung 2026', category: 'Satzungen', text: '' },
  { id: 2, title: 'Protokoll Versammlung 15.05.2026', category: 'Protokolle Versammlung', text: '' },
  { id: 3, title: 'Bericht der Kassenprüfer', category: 'Protokolle JHV', text: '' },
  { id: 4, title: 'Anmeldung Schützenfest', category: '', text: '' },
  { id: 5, title: 'Lageplan Straße', category: '', text: '' },
  { id: 6, title: 'Klasse und Masse', category: '', text: '' },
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

test('Treffer im Titel zählen mehr als in Kategorie oder Text', () => {
  const ix = buildIndex([
    { id: 1, title: 'Liste', category: 'Satzungen', text: '' },
    { id: 2, title: 'Satzung', category: 'Weiteres', text: '' },
    { id: 3, title: 'Brief', category: '', text: 'Die Satzung gilt ab Januar.' },
  ]);
  const hits = searchDocuments(ix, 'satzung')!;
  assert.ok(hits.get(2)!.score > hits.get(1)!.score);
  assert.ok(hits.get(2)!.score > hits.get(3)!.score, 'Titel vor Text');
});

const protokoll =
  'Die Versammlung beginnt um 19 Uhr. Zu Kassenprüfern werden Max und Erika gewählt. Der Vorstand berichtet über das ' +
  'Schützenfest im Juni und die Kosten für die neue Fahne. Die nächste Versammlung ist im Oktober.';

test('Suche im Text der Datei mit Ausschnitt um das gefundene Wort', () => {
  const texts = new Map([
    [1, protokoll],
    [2, 'Anwesenheitsliste der Mitglieder'],
  ]);
  const ix = buildIndex([
    { id: 1, title: 'Protokoll Mai', category: 'Protokolle', text: protokoll },
    { id: 2, title: 'Liste Juni', category: '', text: texts.get(2)! },
  ]);
  const hits = searchDocuments(ix, 'fahne', texts)!;
  assert.deepEqual([...hits.keys()], [1]);
  const snippet = hits.get(1)!.snippets[0];
  assert.deepEqual(hits.get(1)!.terms, ['fahne']);
  assert.equal(snippet.match, 'Fahne');
  assert.ok(snippet.before.startsWith('…'), snippet.before);
  assert.ok(snippet.before.endsWith('neue '), snippet.before);
  assert.equal(snippet.after, '. Die nächste Versammlung ist im Oktober.');
  // Wortteil und Tippfehler auch im Text, Ausschnitt mit dem Wort, wie es dort steht
  assert.equal(searchDocuments(ix, 'prüfer', texts)!.get(1)!.snippets[0].match, 'Kassenprüfern');
  assert.equal(searchDocuments(ix, 'schützenfst', texts)!.get(1)!.snippets[0].match, 'Schützenfest');
  // Wörter verteilt auf Titel und Text
  assert.deepEqual([...searchDocuments(ix, 'Mai Oktober', texts)!.keys()], [1]);
  // Steht ein Suchwort im Titel, kein Ausschnitt
  assert.deepEqual(searchDocuments(ix, 'Protokoll', texts)!.get(1)!.snippets, []);
});

test('Alle Fundstellen im Text, in der Reihenfolge im Text', () => {
  const text = 'Die Fahne wurde geweiht. Danach trug Max die Fahne. Fahnenträger ist Max.';
  const ix = buildIndex([{ id: 1, title: 'Bericht', category: '', text }]);
  const hit = searchDocuments(ix, 'fahne', new Map([[1, text]]))!.get(1)!;
  assert.deepEqual(
    hit.snippets.map((s) => s.match),
    ['Fahne', 'Fahne', 'Fahnenträger'],
  );
  // Jeder Ausschnitt mit eigenem Umfeld
  assert.ok(hit.snippets[1].before.endsWith('Max die '), hit.snippets[1].before);
});

test('Ausschnitt an Wortgrenzen, am Anfang und Ende ohne „…“', () => {
  assert.deepEqual(makeSnippets('Kurzer Text mit Fahne.', ['fahne']), [{ before: 'Kurzer Text mit ', match: 'Fahne', after: '.' }]);
  assert.deepEqual(makeSnippets('Nichts davon', ['fahne']), []);
  assert.deepEqual(makeSnippets('Fahne', []), []);
  // Höchstzahl
  assert.equal(makeSnippets('Fahne Fahne Fahne', ['fahne'], 2).length, 2);
});
