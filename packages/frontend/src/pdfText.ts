// Text aller Seiten einer PDF über pdf.js (docText.ts), für die Suche in den Dokumenten. Eigenes Modul, das erst beim
// Hochladen einer PDF nachgeladen wird, wie die Anzeige (views/PdfViewer.tsx), und mit demselben Legacy-Build und Worker.
import { GlobalWorkerOptions, getDocument } from 'pdfjs-dist/legacy/build/pdf.mjs';
import workerUrl from 'pdfjs-dist/legacy/build/pdf.worker.min.mjs?url';

GlobalWorkerOptions.workerSrc = workerUrl;

/** Höchstens so viele Seiten (mehr Text speichert der Server ohnehin nicht, siehe TEXT_MAX). */
const MAX_PAGES = 500;

export async function pdfText(data: Uint8Array): Promise<string> {
  // Bilder braucht es für Text nicht; ohne Dekodierer für JBIG2/JPEG 2000 (useWasm: false) lädt pdf.js nichts nach.
  const task = getDocument({ data, useWasm: false });
  const pdf = await task.promise;
  try {
    const pages: string[] = [];
    for (let n = 1; n <= Math.min(pdf.numPages, MAX_PAGES); n++) {
      const content = await (await pdf.getPage(n)).getTextContent();
      // Jedes Stück Text mit Umbruch, wo pdf.js ein Zeilenende erkennt; sonst stehen Stücke einer Zeile direkt hintereinander.
      pages.push(content.items.map((item) => ('str' in item ? item.str + (item.hasEOL ? '\n' : '') : '')).join(''));
    }
    return pages.join('\n');
  } finally {
    await task.destroy();
  }
}
