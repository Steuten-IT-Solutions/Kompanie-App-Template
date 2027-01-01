// Ersatz-Logo, solange es kein eigenes gibt: beim Bauen (brand.mjs) und in der Ersteinrichtung im Browser.

/** Initialen als Ersatz-Logo, z. B. „Musterkompanie Beispielstadt“ → „MB“. */
export function initialsSvg(name, background, foreground) {
  const words = name.split(/\s+/).filter((w) => /\p{L}/u.test(w));
  const initials = (words.length > 1 ? words[0][0] + words[1][0] : (words[0] ?? 'K').slice(0, 2)).toUpperCase();
  return `<svg xmlns="http://www.w3.org/2000/svg" width="512" height="512" viewBox="0 0 512 512">
<circle cx="256" cy="256" r="240" fill="${background}"/>
<text x="256" y="256" dy="0.35em" text-anchor="middle" font-family="Arial, Helvetica, sans-serif" font-size="210" font-weight="700" fill="${foreground}">${initials.replace(/[<&>]/g, '')}</text>
</svg>`;
}
