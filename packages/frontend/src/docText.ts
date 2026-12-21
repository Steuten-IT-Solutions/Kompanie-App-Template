import { strFromU8, unzipSync } from 'fflate';

/**
 * Text aus einer Datei der Dokumente lesen, für die Suche (Plan „Textsuche in der Dokumentenliste“).
 *
 * Das macht der Browser beim Hochladen und nicht der Server: Der Kern hat außer PHPMailer keine Bibliotheken, eine für PDF
 * bräuchte es auf dem Server zusätzlich, und `ZipArchive` fehlt auf manchen Webspaces. Im Browser gibt es beides schon:
 * pdf.js (Anzeige der PDFs) und fflate (ZIP für den Album-Download).
 *
 * - PDF: Text jeder Seite über pdf.js (pdfText.ts, erst bei Bedarf geladen). Gescannte PDFs haben keinen Text.
 * - Word, Excel, PowerPoint (docx, xlsx, pptx) und OpenDocument (odt, ods, odp) sind ZIP-Archive mit XML darin; der Text
 *   steht zwischen den Tags.
 * - Bilder und die alten Office-Formate (doc, xls, ppt): kein Text.
 *
 * Ergebnis ist immer eine Zeichenkette, '' heißt „kein Text“ (auch, wenn das Lesen scheitert): Die Datei soll trotzdem
 * hochgeladen werden, sie ist dann eben nur über Titel und Kategorie zu finden.
 */

/** Wie DocumentService::TEXT_MAX: mehr speichert der Server nicht. */
export const TEXT_MAX = 200_000;

/** Größte entpackte XML-Datei, die gelesen wird (Schutz vor „ZIP-Bomben“, die beim Entpacken riesig werden). */
const MAX_PART = 50 * 1024 * 1024;

/** Welche Dateien im Archiv Text enthalten, je Endung. */
const OFFICE_PARTS: Record<string, RegExp> = {
  docx: /^word\/(document|header\d*|footer\d*|footnotes|endnotes)\.xml$/,
  xlsx: /^xl\/(sharedStrings|worksheets\/sheet\d+)\.xml$/,
  pptx: /^ppt\/(slides\/slide\d+|notesSlides\/notesSlide\d+)\.xml$/,
  odt: /^content\.xml$/,
  ods: /^content\.xml$/,
  odp: /^content\.xml$/,
};

/** Kann aus dieser Endung Text kommen? */
export const hasTextFormat = (ext: string): boolean => ext === 'pdf' || ext in OFFICE_PARTS;

const ENTITIES: Record<string, string> = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'" };

/**
 * Text aus Office-XML: Absätze, Zeilen und Zellen werden zu Zeilenumbrüchen bzw. Leerzeichen, alle anderen Tags fallen
 * weg (Teile eines Wortes stehen in Word oft in mehreren Tags hintereinander und gehören zusammen).
 */
export function xmlText(xml: string): string {
  return xml
    .replace(/<\/(w:p|a:p|text:p|text:h|si|row|table:table-row)>/g, '\n')
    .replace(/<(w:tab|w:br|text:s|text:tab|text:line-break|a:br)\b[^>]*\/?>|<\/(w:tc|c|table:table-cell)>/g, ' ')
    .replace(/<[^>]*>/g, '')
    .replace(/&(#x[0-9a-f]+|#\d+|\w+);/gi, (m, e: string) => {
      if (e[0] !== '#') return ENTITIES[e] ?? m;
      const code = e[1] === 'x' || e[1] === 'X' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10);
      return code > 0 && code <= 0x10ffff ? String.fromCodePoint(code) : m;
    });
}

/** Text aus einem Office-Archiv (docx, xlsx, pptx, odt, ods, odp), Teile in ihrer Reihenfolge („slide2“ vor „slide10“). */
export function officeText(zip: Uint8Array, ext: string): string {
  const wanted = OFFICE_PARTS[ext];
  if (!wanted) return '';
  const files = unzipSync(zip, { filter: (f) => wanted.test(f.name) && f.originalSize <= MAX_PART });
  return Object.keys(files)
    .sort((a, b) => a.localeCompare(b, 'en', { numeric: true }))
    .map((name) => xmlText(strFromU8(files[name])))
    .join('\n');
}

/**
 * Aufräumen: am Zeilenende getrennte Wörter wieder zusammen („Kassen-⏎prüfer“ → „Kassenprüfer“), Leerraum zusammengefasst,
 * höchstens {@link TEXT_MAX} Zeichen.
 */
export function tidyText(text: string): string {
  return text
    .replace(/(\p{L})-\s*\n\s*(\p{Ll})/gu, '$1$2')
    .replace(/\s+/g, ' ')
    .trim()
    .slice(0, TEXT_MAX);
}

/** Text einer Datei für die Suche; '' wenn sie keinen hat oder er sich nicht lesen lässt. */
export async function extractText(file: Blob, ext: string): Promise<string> {
  try {
    if (ext === 'pdf') {
      const { pdfText } = await import('./pdfText');
      return tidyText(await pdfText(new Uint8Array(await file.arrayBuffer())));
    }
    if (ext in OFFICE_PARTS) return tidyText(officeText(new Uint8Array(await file.arrayBuffer()), ext));
  } catch {
    /* beschädigte oder verschlüsselte Datei: dann ohne Text */
  }
  return '';
}

/** Endung eines Dateinamens, klein („Satzung.PDF“ → „pdf“). */
export const fileExt = (name: string): string => (/\.([a-z0-9]+)$/i.exec(name)?.[1] ?? '').toLowerCase();
