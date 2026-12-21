// Links in einer PDF (Anzeige views/PdfViewer.tsx) anklickbar machen.
//
// Die Anzeige zeichnet jede Seite als Bild; Links darin wären nur noch Pixel. Deshalb legt sie über jeden Link ein
// unsichtbares <a> an derselben Stelle. Zwei Quellen:
// - echte Links der Datei (pdf.js: Link-Anmerkungen mit Adresse oder Sprungziel in derselben PDF),
// - Adressen, die nur als Text dastehen („www.beispiel.de“, „info@beispiel.de“). Programme wie Adobe Reader und der
//   PDF-Leser von Chrome machen die auch anklickbar; viele Einladungen und Protokolle haben nur solche.
//
// Geöffnet werden nur Webadressen, E-Mail und Telefon (http, https, mailto, tel): Eine PDF kann auch javascript:- oder
// file:-Adressen enthalten, die in der App nichts zu suchen haben.
//
// Eigenes Modul ohne pdf.js, damit es sich ohne Browser testen lässt.

import { boxesFor, joinPieces, type Box, type TextPiece } from './findInPdf';

/** Ein Link auf einer Seite: Ziel ist eine Adresse (href) oder eine Seite derselben PDF (target, ab 1). */
export interface PdfLink {
  page: number;
  boxes: Box[];
  href?: string;
  target?: number;
}

const ALLOWED = new Set(['http:', 'https:', 'mailto:', 'tel:']);

/** Adresse, wenn sie sich gefahrlos öffnen lässt („www.…“ wird https://www.…), sonst null. */
export function safeHref(raw: string | null | undefined): string | null {
  const s = raw?.trim();
  if (!s) return null;
  const withScheme = /^www\./i.test(s) ? `https://${s}` : s;
  try {
    const url = new URL(withScheme);
    return ALLOWED.has(url.protocol) ? url.href : null;
  } catch {
    return null;
  }
}

/** Rechteck in Punkten der gezeichneten Seite (x1, y1, x2, y2 in beliebiger Reihenfolge) in Prozent der Seite. */
export function percentBox(rect: readonly number[], width: number, height: number): Box | null {
  if (rect.length < 4 || width <= 0 || height <= 0) return null;
  const [x1, y1, x2, y2] = rect;
  const x = Math.min(x1, x2);
  const y = Math.min(y1, y2);
  const w = Math.abs(x2 - x1);
  const h = Math.abs(y2 - y1);
  if (!(w > 0 && h > 0)) return null;
  return { x: (x / width) * 100, y: (y / height) * 100, w: (w / width) * 100, h: (h / height) * 100 };
}

/**
 * Webadressen und E-Mail-Adressen im Text. Satzzeichen am Ende („…de.“, „(www.x.de)“) gehören nicht dazu; eine
 * Klammer bleibt, wenn sie in der Adresse geöffnet wurde (Wikipedia-Adressen).
 */
const ADDRESS = /\b(?:https?:\/\/|www\.)[^\s<>"„“”«»]+|[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.\p{L}{2,}/giu;
const TRAILING = ".,;:!?'’]}";

function trimAddress(s: string): string {
  let out = s;
  for (;;) {
    const last = out.slice(-1);
    const count = (ch: string) => out.split(ch).length - 1;
    // Schließende Klammer nur abschneiden, wenn sie nicht in der Adresse geöffnet wurde
    if (last === '') return out;
    if (TRAILING.includes(last) || (last === ')' && count('(') < count(')'))) out = out.slice(0, -1);
    else return out;
  }
}

/** Adressen, die als Text in der PDF stehen, mit ihrer Lage. */
export function findTextLinks(pieces: readonly TextPiece[]): PdfLink[] {
  const { text, starts } = joinPieces(pieces);
  const links: PdfLink[] = [];
  let first = 0;
  for (const m of text.matchAll(ADDRESS)) {
    const raw = trimAddress(m[0]);
    const href = safeHref(raw.includes('@') && !/^[a-z]+:\/\//i.test(raw) && !/^www\./i.test(raw) ? `mailto:${raw}` : raw);
    if (!href) continue;
    const from = m.index ?? 0;
    const found = boxesFor(pieces, starts, from, from + raw.length, first);
    first = found.first;
    if (found.boxes.length > 0) links.push({ page: found.page, boxes: found.boxes, href });
  }
  return links;
}

/** Liegt die Mitte von a in b? (Text-Adresse, die schon ein echter Link der Datei abdeckt.) */
export function covered(a: Box, b: Box): boolean {
  const cx = a.x + a.w / 2;
  const cy = a.y + a.h / 2;
  return cx >= b.x && cx <= b.x + b.w && cy >= b.y && cy <= b.y + b.h;
}

/** Echte Links der Datei und dazu die Text-Adressen, die keiner von ihnen schon abdeckt. */
export function mergeLinks(fileLinks: readonly PdfLink[], textLinks: readonly PdfLink[]): PdfLink[] {
  const extra = textLinks.filter(
    (t) => !fileLinks.some((f) => f.page === t.page && t.boxes.some((tb) => f.boxes.some((fb) => covered(tb, fb)))),
  );
  return [...fileLinks, ...extra];
}
