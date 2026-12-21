// Fundstellen der Suche in einer PDF (src/findInPdf.ts): gleiche Zählung wie die Ausschnitte in der Liste, Lage auf der Seite.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { makeSnippets } from '../src/docSearch.ts';
import { tidyText } from '../src/docText.ts';
import { findHits, type TextPiece } from '../src/findInPdf.ts';

/** Ein Stück Text: 1 % Breite je Zeichen, y = Zeile × 10 % */
function piece(page: number, line: number, x: number, str: string, eol = true): TextPiece {
  return { page, str, eol, box: { x, y: line * 10, w: str.length, h: 5 } };
}

/** Text wie beim Hochladen (pdfText.ts + tidyText) */
function uploaded(pieces: TextPiece[]): string {
  const pages: string[] = [];
  for (const p of pieces) pages[p.page - 1] = (pages[p.page - 1] ?? '') + p.str + (p.eol ? '\n' : '');
  return tidyText(pages.join('\n'));
}

test('Fundstellen mit Seite und Lage, Wort anteilig im Stück', () => {
  const pieces = [piece(1, 1, 10, 'Die Fahne weht.'), piece(1, 2, 10, 'Nichts'), piece(2, 1, 0, 'Neue Fahnen')];
  const hits = findHits(pieces, ['fahne']);
  assert.equal(hits.length, 2);
  assert.deepEqual(hits[0], { page: 1, boxes: [{ x: 14, y: 10, w: 5, h: 5 }] });
  assert.deepEqual(hits[1], { page: 2, boxes: [{ x: 5, y: 10, w: 6, h: 5 }] });
});

test('Am Zeilenende getrennte Wörter zählen als eines, mit zwei Markierungen', () => {
  const pieces = [piece(1, 1, 0, 'Die Fahnen-'), piece(1, 2, 0, 'weihe und die Fahne')];
  const hits = findHits(pieces, ['fahne']);
  assert.equal(hits.length, 2);
  assert.equal(hits[0].boxes.length, 2);
  assert.deepEqual(hits[0].boxes[1], { x: 0, y: 20, w: 5, h: 5 });
});

test('Gleiche Reihenfolge wie die Ausschnitte in der Liste', () => {
  const pieces = [
    piece(1, 1, 0, 'Protokoll der Versammlung', false),
    piece(1, 1, 50, ' am 3. Mai'),
    piece(1, 2, 0, 'Die Kassenprüfer berichten über die Fahnen-'),
    piece(1, 3, 0, 'weihe. Die Fahne ist neu.'),
    piece(2, 1, 0, 'Nächste Versammlung im Juni, Fahne mitbringen.'),
  ];
  for (const terms of [['fahne'], ['versammlung'], ['pruefer'], ['mai', 'juni']]) {
    const listed = makeSnippets(uploaded(pieces), terms).map((s) => s.match);
    const found = findHits(pieces, terms);
    assert.equal(found.length, listed.length, terms.join());
  }
  assert.deepEqual(
    findHits(pieces, ['fahne']).map((h) => h.page),
    [1, 1, 2],
  );
});

test('Ohne Begriffe keine Fundstellen, Höchstzahl', () => {
  assert.deepEqual(findHits([piece(1, 1, 0, 'Fahne')], []), []);
  assert.equal(findHits([piece(1, 1, 0, 'Fahne Fahne Fahne')], ['fahne'], 2).length, 2);
});
