/** Die Teile des Titels, vom Genauen zum Allgemeinen, ohne leere und doppelte. */
export function joinTitle(parts: string[]): string {
  return parts.filter((p, i) => p !== '' && parts.indexOf(p) === i).join(' – ');
}
