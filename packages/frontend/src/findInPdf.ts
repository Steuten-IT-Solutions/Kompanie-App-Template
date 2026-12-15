// Fundstellen der Suche in einer PDF (Anzeige views/PdfViewer.tsx): wo auf welcher Seite die gefundenen Wörter stehen.
//
// Die Liste der Dokumente zeigt je Fundstelle einen Ausschnitt aus dem gespeicherten Text der Datei (docSearch.ts). Ein
// Tipp darauf öffnet die PDF und springt zu dieser Fundstelle. Dafür liest die Anzeige den Text der PDF noch einmal mit
// pdf.js, diesmal mit der Lage jedes Textstücks auf der Seite, und zählt die Wörter genauso wie beim Hochladen
// (pdfText.ts, docText.ts): Stücke hintereinander, Zeilenende als Umbruch, am Zeilenende getrennte Wörter
// („Fahnen-“ / „weihe“) als ein Wort. So ist die dritte Fundstelle in der Liste auch in der Datei die dritte.
//
// Eigenes Modul ohne pdf.js, damit es sich ohne Browser testen lässt.

import { MAX_SNIPPETS, wordMatches } from './docSearch';

/** Rechteck auf einer Seite in Prozent ihrer Breite und Höhe (von links oben). */
export interface Box {
  x: number;
  y: number;
  w: number;
  h: number;
}

/** Ein Stück Text einer Seite, wie pdf.js es liefert, mit seiner Lage. */
export interface TextPiece {
  /** Seite, ab 1 */
  page: number;
  str: string;
  /** pdf.js erkennt hier ein Zeilenende */
  eol: boolean;
  box: Box;
  /**
   * Wo jedes Zeichen beginnt, als Anteil der Breite (Länge str.length + 1, von 0 bis 1). Fehlt es, gilt jedes Zeichen als
   * gleich breit.
   */
  edges?: number[];
}

/** Eine Fundstelle: Seite und die markierten Rechtecke (mehrere, wenn das Wort am Zeilenende getrennt ist). */
export interface PdfHit {
  page: number;
  boxes: Box[];
}

/** Ein Wort; am Zeilenende mit Bindestrich getrennte Wörter zählen als eines (wie tidyText in docText.ts). */
const WORD = /[\p{L}\p{N}]*\p{L}(?:-\s*\n\s*\p{Ll}[\p{L}\p{N}]*)+|[\p{L}\p{N}]+/gu;

/** Fundstellen der Begriffe (aus dem Suchindex) in der Reihenfolge im Text. */
export function findHits(pieces: readonly TextPiece[], terms: readonly string[], max = MAX_SNIPPETS): PdfHit[] {
  if (terms.length === 0) return [];
  // Text wie beim Hochladen (pdfText.ts) und dazu, wo jedes Stück darin beginnt
  let text = '';
  const starts: number[] = [];
  pieces.forEach((p, i) => {
    if (i > 0 && p.page !== pieces[i - 1].page) text += '\n';
    starts.push(text.length);
    text += p.str + (p.eol ? '\n' : '');
  });

  const hits: PdfHit[] = [];
  let first = 0;
  for (const m of text.matchAll(WORD)) {
    if (hits.length >= max) break;
    if (!wordMatches(m[0].replace(/-\s*\n\s*/g, ''), terms)) continue;
    const from = m.index ?? 0;
    const to = from + m[0].length;
    // Stücke, in denen das Wort steht (die Stücke liegen der Reihe nach im Text)
    while (first < pieces.length - 1 && starts[first] + pieces[first].str.length <= from) first++;
    const boxes: Box[] = [];
    let page = pieces[first]?.page ?? 1;
    for (let i = first; i < pieces.length && starts[i] < to; i++) {
      const p = pieces[i];
      const a = Math.max(from, starts[i]) - starts[i];
      const b = Math.min(to, starts[i] + p.str.length) - starts[i];
      if (b <= a || p.str.length === 0) continue;
      if (boxes.length === 0) page = p.page;
      // Breite anteilig: nach gemessener Breite der Zeichen, sonst nach ihrer Zahl
      const at = (k: number) => p.box.w * (p.edges?.[k] ?? k / p.str.length);
      if (p.page === page) boxes.push({ x: p.box.x + at(a), y: p.box.y, w: at(b) - at(a), h: p.box.h });
    }
    hits.push({ page, boxes });
  }
  return hits;
}
