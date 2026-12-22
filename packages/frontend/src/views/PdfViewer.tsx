// Zeigt eine PDF seitenweise als Bild an (pdf.js).
//
// Warum nicht einfach <iframe> oder ein neuer Tab: In der installierten App zeigt
// das iPhone PDFs im iframe nur mit der ersten Seite, und ein neuer Tab läuft am
// Service Worker vorbei – dann wäre das Dokument offline nicht verfügbar. pdf.js
// lädt die Datei per fetch (über den Service Worker) und funktioniert überall gleich.
// Das Modul wird erst beim Öffnen eines Dokuments nachgeladen.
//
// Issue #18: Jede Seite wird erst gezeichnet, wenn sie in die Nähe des sichtbaren Bereichs kommt
// (IntersectionObserver), immer nur eine gleichzeitig, und als JPEG statt PNG abgelegt.
// Bis dahin hält ein leerer Platzhalter im Seitenverhältnis der Seite den Platz frei.
//
// Links: Über jeden Link der Seite legt die Anzeige ein unsichtbares <a> (pdfLinks.ts), echte Links der Datei und
// Adressen, die nur als Text dastehen. Externe Adressen öffnen außerhalb der App, Sprünge innerhalb der PDF rollen
// zur Zielseite.
//
// Legacy-Build von pdf.js mit Absicht: Der moderne Build nutzt ohne Ersatz Promise.withResolvers (iOS 17.4)
// und URL.parse (iOS 18). Die App läuft aber auch auf älteren iPhones (Build-Ziel ES2020, Safari 14;
// Benachrichtigungen ab iOS 16.4). Gemessen: modern wären es 19,8 kB (Anzeige) bzw. 16,4 kB (Worker) gzip weniger.

import { useEffect, useRef, useState } from 'react';
import { GlobalWorkerOptions, Util, getDocument, type PDFDocumentProxy } from 'pdfjs-dist/legacy/build/pdf.mjs';
import workerUrl from 'pdfjs-dist/legacy/build/pdf.worker.min.mjs?url';
import { whenControlled } from '../offline';
import { Loading } from '../ui';
import { t } from '../i18n';
import { findHits, type PdfHit, type TextPiece } from '../findInPdf';
import { findTextLinks, mergeLinks, percentBox, safeHref, type PdfLink } from '../pdfLinks';

GlobalWorkerOptions.workerSrc = workerUrl;

/** Lädt den pdf.js-Worker vorab, damit er offline im Cache liegt. */
export async function prefetchWorker(): Promise<void> {
  try {
    await fetch(workerUrl);
  } catch {
    /* offline – liegt dann hoffentlich schon im Cache */
  }
}

interface Page {
  /** Seitengröße in PDF-Punkten (Seitenverhältnis des Platzhalters) */
  width: number;
  height: number;
  /** gezeichnete Seite (Blob-Adresse), solange noch nicht gezeichnet: null */
  src: string | null;
}

/** Ausschnitt um den sichtbaren Bereich, in dem Seiten schon gezeichnet werden (etwa eine Bildschirmhöhe voraus). */
const AHEAD = '100% 0px';
/**
 * JPEG statt PNG: kodiert schneller und ist kleiner; Transparenz braucht es nicht (pdf.js zeichnet auf Weiß). Gemessen
 * je Seite in 780 px: Text 327 → 306 kB, gescannte Seite 399 → 285 kB. WebP wäre noch ein Drittel kleiner, kodiert
 * aber deutlich langsamer (20 Textseiten 3,1 statt 1,0 s), und Safari kann es nicht erzeugen.
 */
const IMAGE_TYPE = 'image/jpeg';
const QUALITY = 0.85;

/** Zeichnet eine Seite und gibt sie als Blob zurück (null, wenn der Browser kein Bild liefert). */
async function renderPage(pdf: PDFDocumentProxy, n: number, targetWidth: number): Promise<Blob | null> {
  const page = await pdf.getPage(n);
  const viewport = page.getViewport({ scale: targetWidth / page.getViewport({ scale: 1 }).width });
  const canvas = document.createElement('canvas');
  canvas.width = Math.floor(viewport.width);
  canvas.height = Math.floor(viewport.height);
  try {
    await page.render({ canvas, viewport }).promise;
    return await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, IMAGE_TYPE, QUALITY));
  } finally {
    // Speicher der Zeichenfläche sofort freigeben (wichtig auf dem iPhone).
    canvas.width = 0;
    canvas.height = 0;
    page.cleanup();
  }
}

/** Höchstens so viele Seiten nach Fundstellen durchsuchen (wie beim Auslesen des Textes, pdfText.ts). */
const MAX_FIND_PAGES = 500;

/**
 * Wo jedes Zeichen eines Stücks beginnt, als Anteil seiner Breite, gemessen in einer ähnlichen Schrift (pdf.js nennt
 * nur die Schriftfamilie, z. B. sans-serif). So sitzt die Markierung auch bei schmalen und breiten Buchstaben.
 */
function charEdges(ctx: CanvasRenderingContext2D | null, cache: Map<string, number>, str: string, family: string): number[] | undefined {
  if (!ctx || str.length === 0) return undefined;
  // Je Zeichen einmal messen (ohne Unterschneidung, genau genug) statt jedes Anfangsstück: lange PDFs bleiben schnell.
  const edges = [0];
  for (const ch of str) {
    const key = `${family}\u0000${ch}`;
    let w = cache.get(key);
    if (w === undefined) {
      ctx.font = `100px ${family}`;
      w = ctx.measureText(ch).width;
      cache.set(key, w);
    }
    // Zeichen außerhalb der Grundebene (zwei UTF-16-Einheiten) tragen ihre Breite auf beide Stellen
    for (let k = 0; k < ch.length; k++) edges.push(edges[edges.length - 1] + (k === ch.length - 1 ? w : 0));
  }
  const total = edges[edges.length - 1];
  return total > 0 ? edges.map((e) => e / total) : undefined;
}

/** Textstücke aller Seiten mit ihrer Lage in Prozent der Seite (für die Markierung der Fundstellen). */
async function textPieces(pdf: PDFDocumentProxy): Promise<TextPiece[]> {
  const pieces: TextPiece[] = [];
  const ctx = document.createElement('canvas').getContext('2d');
  const widths = new Map<string, number>();
  for (let n = 1; n <= Math.min(pdf.numPages, MAX_FIND_PAGES); n++) {
    const page = await pdf.getPage(n);
    const viewport = page.getViewport({ scale: 1 });
    const content = await page.getTextContent();
    for (const item of content.items) {
      if (!('str' in item)) continue;
      // Lage wie in der Textebene von pdf.js: Grundlinie und Schrifthöhe aus der Matrix des Stücks
      const tx = Util.transform(viewport.transform, item.transform);
      const height = Math.hypot(tx[2], tx[3]);
      pieces.push({
        page: n,
        str: item.str,
        eol: item.hasEOL,
        edges: charEdges(ctx, widths, item.str, content.styles[item.fontName]?.fontFamily ?? 'sans-serif'),
        box: {
          x: (tx[4] / viewport.width) * 100,
          y: ((tx[5] - height) / viewport.height) * 100,
          w: ((item.width * viewport.scale) / viewport.width) * 100,
          // etwas höher als die Schrift, damit Unterlängen mit markiert sind
          h: ((height * 1.25) / viewport.height) * 100,
        },
      });
    }
    page.cleanup();
  }
  return pieces;
}

/** Seite (ab 1), auf die ein Sprungziel in der PDF zeigt, oder null. */
async function destPage(pdf: PDFDocumentProxy, dest: unknown): Promise<number | null> {
  try {
    const explicit = typeof dest === 'string' ? await pdf.getDestination(dest) : dest;
    if (!Array.isArray(explicit) || explicit.length === 0) return null;
    const ref: unknown = explicit[0];
    // Meist ein Verweis auf das Seitenobjekt, in manchen Dateien die Seitennummer ab 0
    if (typeof ref === 'number') return ref + 1;
    if (ref && typeof ref === 'object') return (await pdf.getPageIndex(ref as Parameters<PDFDocumentProxy['getPageIndex']>[0])) + 1;
  } catch {
    /* kaputtes Ziel: Link bleibt dann einfach ohne Wirkung weg */
  }
  return null;
}

/** Echte Links einer Seite (Link-Anmerkungen): Adresse oder Seite in derselben PDF, mit Lage in Prozent. */
async function fileLinks(pdf: PDFDocumentProxy, n: number): Promise<PdfLink[]> {
  const page = await pdf.getPage(n);
  const viewport = page.getViewport({ scale: 1 });
  const links: PdfLink[] = [];
  for (const a of await page.getAnnotations({ intent: 'display' })) {
    if (a?.subtype !== 'Link' || !Array.isArray(a.rect)) continue;
    // Zwei gegenüberliegende Ecken in die Lage auf der gezeichneten Seite umrechnen (berücksichtigt auch gedrehte Seiten)
    const [x1, y1] = viewport.convertToViewportPoint(a.rect[0], a.rect[1]) as number[];
    const [x2, y2] = viewport.convertToViewportPoint(a.rect[2], a.rect[3]) as number[];
    const box = percentBox([x1, y1, x2, y2], viewport.width, viewport.height);
    if (!box) continue;
    const href = safeHref(a.url ?? a.unsafeUrl);
    if (href) {
      links.push({ page: n, boxes: [box], href });
      continue;
    }
    const target = a.dest ? await destPage(pdf, a.dest) : null;
    if (target && target >= 1 && target <= pdf.numPages) links.push({ page: n, boxes: [box], target });
  }
  return links;
}

/** Fundstellen der Suche, die die Anzeige markiert: Begriffe aus dem Suchindex und die Fundstelle, die zuerst zu sehen ist. */
export interface PdfFind {
  terms: string[];
  /** Nummer der Fundstelle, ab 0 */
  n: number;
}

export default function PdfViewer({ url, title, find }: { url: string; title: string; find?: PdfFind }) {
  const box = useRef<HTMLDivElement>(null);
  const [pages, setPages] = useState<Page[]>([]);
  const [error, setError] = useState<string | null>(null);
  /** Seite zum Zeichnen vormerken (gesetzt, solange das Dokument geladen ist) */
  const request = useRef<((n: number) => void) | null>(null);
  /** Fundstellen der Suche (null: keine Suche oder noch nicht gesucht) und die gerade gezeigte */
  const [hits, setHits] = useState<PdfHit[] | null>(null);
  const [current, setCurrent] = useState(0);
  /** Links aller Seiten (leer, bis sie gelesen sind) */
  const [links, setLinks] = useState<PdfLink[]>([]);
  const terms = find?.terms.join(' ') ?? '';
  const startAt = find?.n ?? 0;

  useEffect(() => {
    let cancelled = false;
    let task: ReturnType<typeof getDocument> | null = null;
    let pdf: PDFDocumentProxy | null = null;
    let targetWidth = 0;
    const created: string[] = [];
    const queue: number[] = [];
    const requested = new Set<number>();
    let busy = false;
    // Worker in den Cache holen, damit geöffnete PDFs auch offline angezeigt werden.
    void prefetchWorker();

    const fail = (e: Error) => {
      if (!cancelled) {
        setError(e.name === 'InvalidPDFException' ? t('Die PDF konnte nicht angezeigt werden.') : e.message);
      }
    };

    // Vorgemerkte Seiten nacheinander zeichnen: nie mehrere Zeichenflächen gleichzeitig im Speicher.
    const pump = async () => {
      if (busy || !pdf) return;
      busy = true;
      try {
        while (queue.length > 0 && !cancelled) {
          const n = queue.shift()!;
          const blob = await renderPage(pdf, n, targetWidth);
          if (!blob || cancelled) continue;
          const src = URL.createObjectURL(blob);
          created.push(src);
          setPages((list) => list.map((p, i) => (i === n - 1 ? { ...p, src } : p)));
        }
      } catch (e) {
        fail(e as Error);
      } finally {
        busy = false;
      }
    };
    request.current = (n) => {
      if (requested.has(n)) return;
      requested.add(n);
      queue.push(n);
      void pump();
    };

    (async () => {
      await whenControlled();
      if (cancelled) return;
      let res: Response;
      try {
        res = await fetch(url, { credentials: 'same-origin' });
      } catch {
        throw new Error(t('Keine Verbindung und noch nicht offline gespeichert.'));
      }
      if (!res.ok) {
        throw new Error(res.status === 404 ? t('Das Dokument wurde nicht gefunden.') : t('Fehler {status}', { status: res.status }));
      }
      const data = new Uint8Array(await res.arrayBuffer());
      if (cancelled) return;
      // Bilder in gescannten PDFs (JBIG2, JPEG 2000) mit den JavaScript-Dekodierern neben dieser Datei (vite.config.ts).
      // Variable statt new URL('…', import.meta.url): Vite soll den Ordner nicht beim Bauen auflösen.
      const here = import.meta.url;
      task = getDocument({ data, useWasm: false, wasmUrl: new URL(__PDFJS_DIR__, here).href });
      const doc = await task.promise;
      if (cancelled) return;

      // Etwa doppelte Bildschirmauflösung: bleibt beim Heranzoomen mit zwei Fingern lesbar.
      const cssWidth = box.current?.clientWidth || 360;
      targetWidth = Math.min(1600, cssWidth * Math.max(2, window.devicePixelRatio || 1));
      // Nur die Größen aller Seiten (ohne zu zeichnen), damit die Platzhalter stimmen und nichts springt.
      const sizes = await Promise.all(
        Array.from({ length: doc.numPages }, async (_, i) => {
          const viewport = (await doc.getPage(i + 1)).getViewport({ scale: 1 });
          return { width: viewport.width, height: viewport.height, src: null };
        }),
      );
      if (cancelled) return;
      pdf = doc;
      setPages(sizes);
      void pump();
      // Text und Links erst nach den Platzhaltern lesen: Die Seiten erscheinen sofort, Markierungen und Links kurz danach.
      const pieces = await textPieces(doc);
      if (cancelled) return;
      if (terms) {
        const found = findHits(pieces, terms.split(' '));
        setCurrent(Math.min(startAt, Math.max(0, found.length - 1)));
        setHits(found);
      }
      const inFile: PdfLink[] = [];
      for (let n = 1; n <= Math.min(doc.numPages, MAX_FIND_PAGES); n++) {
        // Eine Seite mit kaputten Anmerkungen soll die Links der anderen nicht verhindern
        inFile.push(...(await fileLinks(doc, n).catch(() => [])));
        if (cancelled) return;
      }
      setLinks(mergeLinks(inFile, findTextLinks(pieces)));
    })().catch(fail);

    return () => {
      cancelled = true;
      request.current = null;
      void task?.destroy();
      created.forEach((src) => URL.revokeObjectURL(src));
      setPages([]);
      setError(null);
      setHits(null);
      setLinks([]);
    };
  }, [url, terms, startAt]);

  // Zur gezeigten Fundstelle rollen; die Seite wird dann gezeichnet, sobald sie in die Nähe kommt.
  useEffect(() => {
    if (!hits || hits.length === 0) return;
    const mark = box.current?.querySelector<HTMLElement>(`[data-hit="${current}"]`);
    mark?.scrollIntoView({ block: 'center', behavior: 'smooth' });
  }, [hits, current]);

  // Platzhalter beobachten: Kommt eine Seite in die Nähe des sichtbaren Bereichs, wird sie gezeichnet.
  const count = pages.length;
  useEffect(() => {
    const root = box.current;
    if (!root || count === 0) return;
    const placeholders = Array.from(root.querySelectorAll<HTMLElement>('[data-pdf-page]'));
    if (typeof IntersectionObserver === 'undefined') {
      placeholders.forEach((el) => request.current?.(Number(el.dataset.pdfPage)));
      return;
    }
    const observer = new IntersectionObserver(
      (entries) => {
        for (const entry of entries) {
          if (!entry.isIntersecting) continue;
          observer.unobserve(entry.target);
          request.current?.(Number((entry.target as HTMLElement).dataset.pdfPage));
        }
      },
      { rootMargin: AHEAD },
    );
    placeholders.forEach((el) => observer.observe(el));
    return () => observer.disconnect();
  }, [count]);

  /** Zu einer Seite derselben PDF rollen (Link mit Sprungziel). */
  const goToPage = (n: number) => {
    box.current?.querySelector(`[data-page-box="${n}"]`)?.scrollIntoView({ block: 'start', behavior: 'smooth' });
  };

  const step = (by: number) => hits && setCurrent((c) => (c + by + hits.length) % hits.length);

  return (
    <div className="pdf-viewer" ref={box}>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {!error && count === 0 && <Loading shape="text" />}
      {pages.map((p, i) => (
        <div key={i} className="pdf-page-box" data-page-box={i + 1}>
          {p.src ? (
            <img
              className="pdf-page"
              src={p.src}
              width={p.width}
              height={p.height}
              alt={t('{title}, Seite {page} von {count}', { title, page: i + 1, count })}
            />
          ) : (
            // Leere Zeichenfläche im Seitenverhältnis der Seite (skaliert per CSS wie das Bild), bis sie gezeichnet ist.
            <canvas
              className="pdf-page pdf-pending"
              data-pdf-page={i + 1}
              width={Math.max(1, Math.round(p.width / 10))}
              height={Math.max(1, Math.round(p.height / 10))}
              role="img"
              aria-label={t('{title}, Seite {page} von {count} wird aufbereitet', { title, page: i + 1, count })}
            />
          )}
          {hits?.map((hit, h) =>
            hit.page === i + 1
              ? hit.boxes.map((b, k) => (
                  <span
                    key={`${h}-${k}`}
                    className={h === current ? 'pdf-hit pdf-hit-current' : 'pdf-hit'}
                    data-hit={h}
                    style={{ left: `${b.x}%`, top: `${b.y}%`, width: `${b.w}%`, height: `${b.h}%` }}
                  />
                ))
              : null,
          )}
          {links.map((link, l) =>
            link.page === i + 1
              ? link.boxes.map((b, k) => {
                  const style = { left: `${b.x}%`, top: `${b.y}%`, width: `${b.w}%`, height: `${b.h}%` };
                  return link.href ? (
                    <a
                      key={`${l}-${k}`}
                      className="pdf-link"
                      href={link.href}
                      target="_blank"
                      rel="noopener noreferrer"
                      title={link.href.replace(/^mailto:/, '')}
                      aria-label={t('Link öffnen: {address}', { address: link.href.replace(/^mailto:/, '') })}
                      style={style}
                    />
                  ) : (
                    <button
                      type="button"
                      key={`${l}-${k}`}
                      className="pdf-link"
                      aria-label={t('Zu Seite {page}', { page: link.target ?? 1 })}
                      style={style}
                      onClick={() => link.target && goToPage(link.target)}
                    />
                  );
                })
              : null,
          )}
        </div>
      ))}
      {hits && hits.length > 0 && (
        <div className="pdf-find" role="group" aria-label={t('Fundstellen')}>
          <button className="btn btn-secondary" aria-label={t('Vorherige Fundstelle')} onClick={() => step(-1)}>
            ‹
          </button>
          <span className="pdf-find-count" aria-live="polite">
            {t('Fundstelle {n} von {count}', { n: current + 1, count: hits.length })}
          </span>
          <button className="btn btn-secondary" aria-label={t('Nächste Fundstelle')} onClick={() => step(1)}>
            ›
          </button>
        </div>
      )}
    </div>
  );
}
