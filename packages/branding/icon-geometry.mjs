// Maße der App-Symbole und wo das Logo darin sitzt. Ohne Node und ohne Bildbibliothek, damit der Build (brand.mjs, sharp)
// und der Browser (Einstellungen → Aussehen, packages/frontend/src/brandIcons.ts, Canvas) dieselben Symbole erzeugen.

const BAND = { top: 0.64, height: 0.26, width: 0.68 };

/** Größe je Symbol, Platz für das Logo darin (inner) und Lage des Streifens „TEST“ (Anteile der Kantenlänge). */
export const ICONS = [
  { name: 'icon-512', size: 512, inner: 448, band: BAND },
  { name: 'icon-192', size: 192, inner: 168, band: BAND },
  // Android schneidet Icons rund oder eckig zu: Inhalt nur im inneren Kreis (80 %).
  { name: 'icon-maskable-512', size: 512, inner: 320, band: { top: 0.58, height: 0.2, width: 0.5 } },
  { name: 'apple-touch-icon', size: 180, inner: 156, band: BAND },
  { name: 'favicon-32', size: 32, inner: 30, band: { top: 0.5, height: 0.5, width: 0.94 } },
];

/**
 * Kleinster Kreis um alle Punkte (Welzl, schrittweise): Mittelpunkt und Radius. Für Logos, die nicht rechteckig sind,
 * z. B. ein Schild oben eckig und unten rund: Mittig auf diesen Kreis gesetzt, haben die Ecken überall denselben
 * Abstand zum runden Zuschnitt (Android-Icon, Startbildschirm), statt nur oben und unten gleich viel Rand.
 */
export function enclosingCircle(points) {
  const circle2 = (a, b) => ({ x: (a.x + b.x) / 2, y: (a.y + b.y) / 2, r: Math.hypot(a.x - b.x, a.y - b.y) / 2 });
  const circle3 = (a, b, c) => {
    const d = 2 * (a.x * (b.y - c.y) + b.x * (c.y - a.y) + c.x * (a.y - b.y));
    if (Math.abs(d) < 1e-9) {
      // auf einer Linie: Kreis um die beiden äußersten
      const pairs = [circle2(a, b), circle2(a, c), circle2(b, c)];
      return pairs.reduce((m, k) => (k.r > m.r ? k : m));
    }
    const sa = a.x * a.x + a.y * a.y;
    const sb = b.x * b.x + b.y * b.y;
    const sc = c.x * c.x + c.y * c.y;
    const x = (sa * (b.y - c.y) + sb * (c.y - a.y) + sc * (a.y - b.y)) / d;
    const y = (sa * (c.x - b.x) + sb * (a.x - c.x) + sc * (b.x - a.x)) / d;
    return { x, y, r: Math.hypot(a.x - x, a.y - y) };
  };
  const inside = (k, p) => Math.hypot(p.x - k.x, p.y - k.y) <= k.r + 1e-7;
  // Gemischt, damit es schnell bleibt (Umrisspunkte kommen geordnet); mit festem Startwert, damit jeder Build dieselben
  // Icons ergibt.
  const pts = [...points];
  let seed = 12345;
  for (let i = pts.length - 1; i > 0; i--) {
    seed = (Math.imul(seed, 1103515245) + 12345) >>> 0;
    const j = seed % (i + 1);
    [pts[i], pts[j]] = [pts[j], pts[i]];
  }
  const n = pts.length;
  let k = { x: 0, y: 0, r: -1 };
  for (let i = 0; i < n; i++) {
    if (inside(k, pts[i])) continue;
    k = { x: pts[i].x, y: pts[i].y, r: 0 };
    for (let j = 0; j < i; j++) {
      if (inside(k, pts[j])) continue;
      k = circle2(pts[i], pts[j]);
      for (let m = 0; m < j; m++) {
        if (!inside(k, pts[m])) k = circle3(pts[i], pts[j], pts[m]);
      }
    }
  }
  return k;
}

/**
 * Mittelpunkt des Kreises um die sichtbaren Pixel eines Bilds (RGBA, 4 Bytes je Pixel); ist alles durchsichtig: Bildmitte.
 */
export function visibleCenter(data, width, height) {
  // Je Zeile das erste und letzte sichtbare Pixel (mit seinen äußeren Ecken) genügt: Der Kreis hängt nur vom Umriss ab.
  const points = [];
  for (let y = 0; y < height; y++) {
    let first = -1;
    let last = -1;
    for (let x = 0; x < width; x++) {
      if (data[(y * width + x) * 4 + 3] > 16) {
        if (first < 0) first = x;
        last = x;
      }
    }
    if (first >= 0) points.push({ x: first, y }, { x: first, y: y + 1 }, { x: last + 1, y }, { x: last + 1, y: y + 1 });
  }
  if (points.length === 0) return { x: width / 2, y: height / 2, width, height };
  const k = enclosingCircle(points);
  return { x: k.x, y: k.y, width, height };
}

/** Lage des Logos in einem Symbol: mittig auf den Kreis aus visibleCenter, höchstens inner Pixel groß, ganz im Bild. */
export function iconPlacement(center, size, inner) {
  const scale = Math.min(inner / center.width, inner / center.height);
  const width = Math.max(1, Math.round(center.width * scale));
  const height = Math.max(1, Math.round(center.height * scale));
  const clamp = (v, max) => Math.min(Math.max(v, 0), max);
  return {
    width,
    height,
    left: clamp(Math.round(size / 2 - center.x * scale), size - width),
    top: clamp(Math.round(size / 2 - center.y * scale), size - height),
  };
}

/**
 * Streifen „TEST“ für das App-Symbol eines Testsystems (Schalter in den Einstellungen), quer über die ganze Breite.
 * Die Buchstaben sind Rechtecke statt Text: So hängt das Bild nicht davon ab, welche Schriften der Rechner hat.
 *
 * Ergibt gefüllte Rechtecke {x, y, width, height, fill}, der Streifen zuerst.
 *
 * @param size Kantenlänge des Icons in Pixeln
 * @param top, height Lage des Streifens, als Anteil der Kantenlänge
 * @param width Breite des Worts, als Anteil der Kantenlänge
 */
export function testBandRects(size, { top, height, width }) {
  // Raster je Buchstabe: 5 breit, 7 hoch; [x, y, Breite, Höhe]
  const letters = {
    T: [
      [0, 0, 5, 1.6],
      [1.7, 0, 1.6, 7],
    ],
    E: [
      [0, 0, 1.6, 7],
      [0, 0, 5, 1.5],
      [0, 2.75, 4.5, 1.5],
      [0, 5.5, 5, 1.5],
    ],
    S: [
      [0, 0, 5, 1.5],
      [0, 0, 1.6, 4.25],
      [0, 2.75, 5, 1.5],
      [3.4, 2.75, 1.6, 4.25],
      [0, 5.5, 5, 1.5],
    ],
  };
  const word = ['T', 'E', 'S', 'T'];
  const step = 6.2;
  const cols = step * (word.length - 1) + 5;
  const unit = (width * size) / cols;
  const x0 = (size - width * size) / 2;
  const y0 = (top + height / 2) * size - 3.5 * unit;
  return [
    { x: 0, y: top * size, width: size, height: height * size, fill: '#c62828' },
    ...word.flatMap((l, i) =>
      letters[l].map(([x, y, w, h]) => ({
        x: x0 + (i * step + x) * unit,
        y: y0 + y * unit,
        width: w * unit,
        height: h * unit,
        fill: '#ffffff',
      })),
    ),
  ];
}

/** Derselbe Streifen als SVG. */
export function testBandSvg(size, band) {
  const rects = testBandRects(size, band).map(
    (r) => `<rect x="${r.x}" y="${r.y}" width="${r.width}" height="${r.height}" fill="${r.fill}"/>`,
  );
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}">${rects.join('')}</svg>`;
}
