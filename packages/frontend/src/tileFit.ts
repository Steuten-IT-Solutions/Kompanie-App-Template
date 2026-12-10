/**
 * Lange Wörter in Kacheln (z. B. „Fehlermeldungen“ bei 5 Spalten am Computer) passend machen.
 *
 * Normalerweise trennt der Browser lange Wörter nach deutschen Regeln (hyphens: auto). Hat er dafür kein Wörterbuch
 * (z. B. noch nicht geladen, oder die Sprache hat keins), passt ein Wort nicht in die Kachel. Dann wird die Schrift
 * dieser einen Kachel schrittweise kleiner; erst wenn auch die kleinste Stufe nicht reicht, darf das Wort an
 * beliebiger Stelle umbrechen. Die Kachel selbst wird nie breiter als ihr Feld im Raster (styles.css: min-width: 0).
 */

/** Schriftgrößen relativ zur normalen Kachelschrift, von groß nach klein */
export const FIT_SCALES = [1, 0.94, 0.88, 0.82, 0.76] as const;

/**
 * Kleinste Stufe aus FIT_SCALES, bei der das Wort passt. overflows(scale) sagt, ob die Beschriftung bei dieser Größe
 * breiter ist als die Kachel. Passt auch die kleinste nicht, ist break true (dann beliebig umbrechen).
 */
export function fitScale(overflows: (scale: number) => boolean): { scale: number; break: boolean } {
  for (const scale of FIT_SCALES) {
    if (!overflows(scale)) return { scale, break: false };
  }
  return { scale: FIT_SCALES[FIT_SCALES.length - 1], break: true };
}

/** Klasse für Beschriftungen, die auch in der kleinsten Stufe nicht passen (styles.css) */
const BREAK_CLASS = 'tile-label-break';

/** Alle Kachel-Beschriftungen unter root einpassen. Die Größe setzt die App per CSSOM (erlaubt von der CSP). */
export function fitTileLabels(root: HTMLElement): void {
  root.querySelectorAll<HTMLElement>('.admin-tile > .tile-label').forEach((label) => {
    const result = fitScale((scale) => {
      label.style.fontSize = scale === 1 ? '' : `${scale}em`;
      label.classList.remove(BREAK_CLASS);
      // +1: Rundung der Breiten in Bruchteilen eines Pixels
      return label.scrollWidth > label.clientWidth + 1;
    });
    label.style.fontSize = result.scale === 1 ? '' : `${result.scale}em`;
    label.classList.toggle(BREAK_CLASS, result.break);
  });
}
