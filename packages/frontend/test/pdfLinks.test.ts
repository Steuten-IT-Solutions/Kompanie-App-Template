// Links in einer PDF (src/pdfLinks.ts): nur sichere Adressen, Lage auf der Seite, Text-Adressen ohne Doppel.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { TextPiece } from '../src/findInPdf.ts';
import { findTextLinks, mergeLinks, percentBox, safeHref } from '../src/pdfLinks.ts';

/** Ein Stück Text: 1 % Breite je Zeichen, y = Zeile × 10 % */
function piece(page: number, line: number, x: number, str: string, eol = true): TextPiece {
  return { page, str, eol, box: { x, y: line * 10, w: str.length, h: 5 } };
}

test('Nur Web, E-Mail und Telefon lassen sich öffnen', () => {
  assert.equal(safeHref('https://example.org/a?b=1'), 'https://example.org/a?b=1');
  assert.equal(safeHref('www.example.org'), 'https://www.example.org/');
  assert.equal(safeHref('mailto:info@example.org'), 'mailto:info@example.org');
  assert.equal(safeHref('tel:+492151123'), 'tel:+492151123');
  assert.equal(safeHref('javascript:alert(1)'), null);
  assert.equal(safeHref('JavaScript:alert(1)'), null);
  assert.equal(safeHref('file:///etc/passwd'), null);
  assert.equal(safeHref('data:text/html,x'), null);
  assert.equal(safeHref('seite2.html'), null);
  assert.equal(safeHref(''), null);
  assert.equal(safeHref(undefined), null);
});

test('Rechteck in Prozent der Seite, Ecken in beliebiger Reihenfolge', () => {
  assert.deepEqual(percentBox([150, 80, 50, 40], 200, 400), { x: 25, y: 10, w: 50, h: 10 });
  assert.equal(percentBox([10, 10, 10, 20], 200, 400), null);
  assert.equal(percentBox([1, 2], 200, 400), null);
});

test('Adressen im Text mit Lage, Satzzeichen am Ende gehören nicht dazu', () => {
  const links = findTextLinks([
    piece(1, 1, 10, 'Mehr unter www.example.org.'),
    piece(1, 2, 0, 'Fragen an info@example.org, Danke'),
    piece(2, 1, 0, '(siehe https://de.wikipedia.org/wiki/Anker_(Begriff))'),
  ]);
  assert.deepEqual(
    links.map((l) => [l.page, l.href]),
    [
      [1, 'https://www.example.org/'],
      [1, 'mailto:info@example.org'],
      [2, 'https://de.wikipedia.org/wiki/Anker_(Begriff)'],
    ],
  );
  // „www.example.org“ beginnt beim 12. Zeichen und ist 15 Zeichen lang
  assert.deepEqual(links[0].boxes, [{ x: 21, y: 10, w: 15, h: 5 }]);
  assert.deepEqual(links[1].boxes, [{ x: 10, y: 20, w: 16, h: 5 }]);
});

test('Adresse über zwei Stücke derselben Zeile', () => {
  const links = findTextLinks([piece(1, 1, 0, 'Seite: https://exam', false), piece(1, 1, 19, 'ple.org/x')]);
  assert.equal(links.length, 1);
  assert.equal(links[0].href, 'https://example.org/x');
  assert.equal(links[0].boxes.length, 2);
});

test('Text ohne Adresse und gefährliche Schemata ergeben keine Links', () => {
  assert.deepEqual(findTextLinks([piece(1, 1, 0, 'javascript:alert(1) und file:///x und 3.5 Punkte')]), []);
});

test('Text-Adressen, die ein echter Link schon abdeckt, fallen weg', () => {
  const file = [{ page: 1, boxes: [{ x: 20, y: 9, w: 20, h: 8 }], href: 'https://www.example.org/start' }];
  const text = findTextLinks([piece(1, 1, 10, 'Mehr unter www.example.org.'), piece(1, 2, 0, 'Fragen an info@example.org')]);
  const merged = mergeLinks(file, text);
  assert.deepEqual(
    merged.map((l) => l.href),
    ['https://www.example.org/start', 'mailto:info@example.org'],
  );
});
