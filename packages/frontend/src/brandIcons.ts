/**
 * Macht aus einem hochgeladenen Logo die Bilder, die die App braucht (Einstellungen → Aussehen): Logo in zwei Größen und
 * die App-Symbole, jedes auch mit dem Streifen „TEST“. Dieselben Maße wie beim Bauen (packages/branding/icon-geometry.mjs);
 * gerechnet wird im Browser, weil der Server keine SVG-Dateien in Pixel umwandeln kann.
 */
import { iconPlacement, ICONS, testBandRects, visibleCenter } from '../../branding/icon-geometry.mjs';
import { t } from './i18n';

/** Name des Bildes (wie Domain\BrandingService::IMAGES) → PNG als data:-Adresse */
export type BrandImages = Record<string, string>;

/** Wie im Kern (LogoImage::MAX_BYTES gilt je fertigem Bild); die Datei selbst bleibt auf dem Gerät. */
const MAX_FILE = 20 * 1024 * 1024;
/** Kürzer als das ist ein Logo auf dem App-Symbol unscharf (wie beim Bauen). */
const MIN_EDGE = 192;
const WORK_EDGE = 1024;

function canvas(width: number, height: number): [HTMLCanvasElement, CanvasRenderingContext2D] {
  const el = document.createElement('canvas');
  el.width = width;
  el.height = height;
  const ctx = el.getContext('2d', { willReadFrequently: true });
  if (!ctx) throw new Error(t('Der Browser konnte das Bild nicht verarbeiten.'));
  ctx.imageSmoothingQuality = 'high';
  return [el, ctx];
}

/** In Schritten halbieren: Ein einziger großer Schritt macht kleine Symbole in manchen Browsern pixelig. */
function scaled(source: HTMLCanvasElement, width: number, height: number): HTMLCanvasElement {
  let from = source;
  while (from.width / 2 > width && from.height / 2 > height) {
    const [half, ctx] = canvas(Math.ceil(from.width / 2), Math.ceil(from.height / 2));
    ctx.drawImage(from, 0, 0, half.width, half.height);
    from = half;
  }
  const [out, ctx] = canvas(width, height);
  ctx.drawImage(from, 0, 0, width, height);
  return out;
}

/** Größe, die ganz in width × height passt; nie größer als das Original. */
export function fitInside(w: number, h: number, width: number, height: number): [number, number] {
  const scale = Math.min(1, width / w, height / h);
  return [Math.max(1, Math.round(w * scale)), Math.max(1, Math.round(h * scale))];
}

/**
 * Seitenverhältnis einer SVG aus viewBox, sonst width/height, sonst quadratisch. Ohne feste Größe zeichnen Browser eine SVG
 * sonst gar nicht oder winzig.
 */
export function svgSize(viewBox: string | null, width: string | null, height: string | null): [number, number] {
  const box = (viewBox ?? '')
    .trim()
    .split(/[\s,]+/)
    .map(Number);
  const plain = (v: string | null) => (v !== null && /^\s*[\d.]+(px)?\s*$/.test(v) ? parseFloat(v) : 0);
  let [w, h] = box.length === 4 && box[2] > 0 && box[3] > 0 ? [box[2], box[3]] : [plain(width), plain(height)];
  if (!(w > 0 && h > 0)) [w, h] = [1, 1];
  const scale = WORK_EDGE / Math.max(w, h);
  return [Math.max(1, Math.round(w * scale)), Math.max(1, Math.round(h * scale))];
}

/** Was vor dem Wurzelelement stehen darf: <?xml …?>, Kommentare und <!DOCTYPE …>, auch mit Angaben in eckigen Klammern */
const SVG_PROLOG = /\s+|<\?[\s\S]*?\?>|<!--[\s\S]*?-->|<!DOCTYPE[^[>]*(?:\[[\s\S]*?\]\s*)?>/iy;
const SVG_ROOT = /<(?:[\w.-]+:)?svg(?=[\s/>])(?:[^>"']|"[^"]*"|'[^']*')*>/y;

/**
 * Trägt Breite und Höhe in das öffnende <svg> ein, damit jeder Browser die Datei groß genug zeichnet; null, wenn es keine SVG
 * ist. Bewusst nur am Text, ohne DOMParser: Aus einer fremden Datei soll nie ein Dokument der App entstehen. Gezeichnet wird
 * das Ergebnis als Bild, darin führt der Browser keine Skripte aus.
 */
export function sizedSvg(text: string): string | null {
  let at = 0;
  for (SVG_PROLOG.lastIndex = 0; SVG_PROLOG.test(text); SVG_PROLOG.lastIndex = at) at = SVG_PROLOG.lastIndex;
  SVG_ROOT.lastIndex = at;
  const root = SVG_ROOT.exec(text)?.[0];
  if (!root) return null;
  const attribute = (name: string) => {
    const found = new RegExp(`\\s${name}\\s*=\\s*(?:"([^"]*)"|'([^']*)')`).exec(root);
    return found ? (found[1] ?? found[2]) : null;
  };
  const [viewBox, width, height] = [attribute('viewBox'), attribute('width'), attribute('height')];
  const [w, h] = svgSize(viewBox, width, height);
  const old = [width, height].map((v) => parseFloat(v ?? ''));
  const box = !viewBox && old[0] > 0 && old[1] > 0 ? ` viewBox="0 0 ${old[0]} ${old[1]}"` : '';
  const sized = root
    .replace(box ? /\s(?:width|height|viewBox)\s*=\s*(?:"[^"]*"|'[^']*')/g : /\s(?:width|height)\s*=\s*(?:"[^"]*"|'[^']*')/g, '')
    .replace(/^<[^\s/>]+/, (tag) => `${tag} width="${w}" height="${h}"${box}`);
  // Die Angabe zur Zeichenkodierung in <?xml …?> fällt weg: Der Text ist schon gelesen und wird als UTF-8 gespeichert.
  const prolog = text.slice(0, at).replace(/^\s*<\?xml\s[\s\S]*?\?>/, '');
  return prolog.trimStart() + sized + text.slice(at + root.length);
}

async function svgBlob(file: File): Promise<Blob> {
  const svg = sizedSvg(await file.text());
  if (svg === null) throw new Error(t('Die Datei ist kein lesbares Bild.'));
  return new Blob([svg], { type: 'image/svg+xml' });
}

async function load(file: File): Promise<HTMLCanvasElement> {
  const svg = file.type === 'image/svg+xml' || /\.svg$/i.test(file.name);
  const url = URL.createObjectURL(svg ? await svgBlob(file) : file);
  try {
    const img = new Image();
    await new Promise<void>((resolve, reject) => {
      img.onload = () => resolve();
      img.onerror = () => reject(new Error(t('Die Datei ist kein lesbares Bild.')));
      img.src = url;
    });
    const longest = Math.max(img.naturalWidth, img.naturalHeight);
    if (longest === 0) throw new Error(t('Die Datei ist kein lesbares Bild.'));
    if (longest < MIN_EDGE) {
      throw new Error(t('Das Logo ist zu klein ({size} Pixel). Bitte eines mit mindestens 512 Pixeln nehmen.', { size: longest }));
    }
    const [w, h] = fitInside(img.naturalWidth, img.naturalHeight, WORK_EDGE, WORK_EDGE);
    const [el, ctx] = canvas(w, h);
    ctx.drawImage(img, 0, 0, w, h);
    return el;
  } finally {
    URL.revokeObjectURL(url);
  }
}

/** Bereich ohne durchsichtigen Rand (RGBA); null, wenn alles durchsichtig ist. */
export function visibleBox(data: Uint8ClampedArray, width: number, height: number): [number, number, number, number] | null {
  let [left, top, right, bottom] = [width, height, -1, -1];
  for (let y = 0; y < height; y++) {
    for (let x = 0; x < width; x++) {
      if (data[(y * width + x) * 4 + 3] <= 1) continue;
      if (x < left) left = x;
      if (x > right) right = x;
      if (y < top) top = y;
      bottom = y;
    }
  }
  return right < 0 ? null : [left, top, right - left + 1, bottom - top + 1];
}

/** Durchsichtigen Rand wegschneiden; eine vollflächige Hintergrundfarbe gehört zum Logo und bleibt. */
function trimmed(source: HTMLCanvasElement): HTMLCanvasElement {
  const pixels = source.getContext('2d')!.getImageData(0, 0, source.width, source.height).data;
  const box = visibleBox(pixels, source.width, source.height);
  if (!box) throw new Error(t('Das Bild ist ganz durchsichtig.'));
  const [x, y, w, h] = box;
  const [out, ctx] = canvas(w, h);
  ctx.drawImage(source, x, y, w, h, 0, 0, w, h);
  return out;
}

export async function brandImages(file: File): Promise<BrandImages> {
  if (file.size > MAX_FILE) throw new Error(t('Die Datei ist zu groß.'));
  const source = trimmed(await load(file));
  const logo = scaled(source, ...fitInside(source.width, source.height, 512, 512));
  const png = (el: HTMLCanvasElement) => el.toDataURL('image/png');
  const out: BrandImages = { logo: png(logo), 'logo-small': png(scaled(logo, ...fitInside(logo.width, logo.height, 432, 144))) };
  const center = visibleCenter(logo.getContext('2d')!.getImageData(0, 0, logo.width, logo.height).data, logo.width, logo.height);
  for (const { name, size, inner, band } of ICONS) {
    const place = iconPlacement(center, size, inner);
    const [el, ctx] = canvas(size, size);
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, size, size);
    ctx.drawImage(scaled(logo, place.width, place.height), place.left, place.top);
    out[name] = png(el);
    for (const r of testBandRects(size, band)) {
      ctx.fillStyle = r.fill;
      ctx.fillRect(r.x, r.y, r.width, r.height);
    }
    out['test-' + name] = png(el);
  }
  return out;
}
