import { useLayoutEffect, useRef } from 'react';

/**
 * Hält ein angetipptes Element an seiner Stelle auf dem Bildschirm, wenn sich darüber etwas ändert.
 *
 * Beispiel Terminliste: Ist ein Termin aufgeklappt und man tippt einen Termin darunter an, klappt der obere zu. Alles
 * darunter rückt nach oben, der gerade geöffnete Termin rutscht aus dem Blick. `remember(el)` merkt sich vor der
 * Änderung, wo das Element steht; nach dem nächsten Zeichnen (vor der Anzeige) wird die Seite um die Verschiebung
 * zurückgescrollt. `deps` sind die Werte, deren Änderung das Zeichnen auslöst.
 */
export function useKeepInPlace(deps: unknown[]): (el: Element | null) => void {
  const anchor = useRef<{ el: Element; top: number } | null>(null);
  useLayoutEffect(() => {
    const a = anchor.current;
    anchor.current = null;
    if (!a || !a.el.isConnected) return;
    const shift = a.el.getBoundingClientRect().top - a.top;
    if (Math.abs(shift) >= 1) window.scrollBy({ top: shift, behavior: 'instant' });
    // eslint-disable-next-line react-hooks/exhaustive-deps -- die Werte bestimmt, wer den Hook benutzt
  }, deps);
  return (el) => {
    anchor.current = el ? { el, top: el.getBoundingClientRect().top } : null;
  };
}
