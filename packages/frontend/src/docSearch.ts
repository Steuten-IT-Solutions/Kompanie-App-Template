import MiniSearch from 'minisearch';
import type { DocCategory, DocumentInfo } from './api';

/**
 * Suche in der Liste der Dokumente (Plan „Textsuche in der Dokumentenliste“): Titel und Kategorie, unscharf.
 *
 * Gesucht wird im Browser mit einem kleinen Suchindex (MiniSearch). So kommen Treffer sofort beim Tippen, ohne Anfrage an
 * den Server, und die Suche klappt auch offline, denn die Liste liegt im Datenspeicher des Service Workers. Rechte spielen
 * hier keine Rolle mehr: Die Liste enthält nur, was die Person sehen darf (DocumentService::list() auf dem Server).
 *
 * Was die Suche verzeiht:
 * - Groß-/Kleinschreibung, Umlaute und ß: „Schuetzenfest“ findet „Schützenfest“, „Strasse“ findet „Straße“.
 * - Wortanfänge: „Kasse“ findet „Kassenprüfer“.
 * - Wortteile am Ende langer Wörter (deutsche Zusammensetzungen): „Prüfer“ findet „Kassenprüfer“.
 * - Tippfehler: „Kasenprüfer“ findet „Kassenprüfer“. Nur, wenn es ohne Tippfehler-Toleranz keinen Treffer gibt; sonst
 *   kämen zu jedem Wort viele ähnliche, aber unpassende Treffer dazu („Kasse“ → „Klasse“, „Masse“).
 * Mehrere Wörter müssen alle vorkommen (in Titel oder Kategorie).
 */

/** Was durchsucht wird; der Text der Dateien kommt später dazu. */
export interface SearchableDocument {
  id: number;
  title: string;
  category: string;
}

/** Wörter ab dieser Länge werden auch über ihre hinteren Teile gefunden. */
const PART_MIN_WORD = 7;
/** Kürzester hinterer Wortteil, der gefunden wird (kürzere fänden zu viel). */
const PART_MIN = 5;

/** Für den Vergleich: klein, Umlaute und ß ausgeschrieben, andere Akzente entfernt („Straße“ → „strasse“). */
export function normalizeTerm(word: string): string {
  return word
    .toLowerCase()
    .replace(/ä/g, 'ae')
    .replace(/ö/g, 'oe')
    .replace(/ü/g, 'ue')
    .replace(/ß/g, 'ss')
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '');
}

/** Wörter eines Textes: Buchstaben und Ziffern, alles andere trennt („15.05.2026“ → 15, 05, 2026). */
export function tokenize(text: string): string[] {
  return text.split(/[^\p{L}\p{N}]+/u).filter(Boolean);
}

/**
 * Begriffe, unter denen ein Wort im Index steht: das Wort selbst und bei langen Wörtern seine hinteren Teile
 * („kassenpruefer“ → „kassenpruefer“, „assenpruefer“, …, „uefer“). Mit der Suche nach Wortanfängen findet so auch ein
 * Wortteil aus der Mitte oder vom Ende.
 */
export function indexTerms(word: string): string[] {
  const term = normalizeTerm(word);
  if (term.length < PART_MIN_WORD) return [term];
  const terms = [term];
  for (let i = 1; term.length - i >= PART_MIN; i++) terms.push(term.slice(i));
  return terms;
}

/** Erlaubte Tippfehler je Suchwort: keiner bis 3 Zeichen, einer bis 7, sonst zwei. */
export function typoDistance(term: string): number {
  return term.length <= 3 ? 0 : term.length <= 7 ? 1 : 2;
}

export type DocSearchIndex = MiniSearch<SearchableDocument>;

export function buildIndex(docs: SearchableDocument[]): DocSearchIndex {
  const index = new MiniSearch<SearchableDocument>({
    fields: ['title', 'category'],
    tokenize,
    // Beim Aufbau mit Wortteilen, bei der Suche nur das eingegebene Wort
    processTerm: (term) => indexTerms(term),
    searchOptions: { processTerm: normalizeTerm, tokenize, boost: { title: 2 } },
  });
  index.addAll(docs);
  return index;
}

/** Index für die Liste: Titel in der Sprache der App, Name der Kategorie. */
export function buildDocumentIndex(docs: DocumentInfo[], categories: DocCategory[]): DocSearchIndex {
  const names = new Map(categories.map((c) => [c.id, c.title]));
  return buildIndex(
    docs.map((d) => ({ id: d.id, title: d.title, category: d.category_id === null ? '' : (names.get(d.category_id) ?? '') })),
  );
}

/**
 * Treffer zu einer Eingabe: Kennung des Dokuments → Bewertung (höher = besser). null bei leerer Eingabe, also: nicht
 * filtern. Erst exakt und mit Wortanfängen; nur wenn das nichts findet, mit Tippfehlern.
 */
export function searchDocuments(index: DocSearchIndex, query: string): Map<number, number> | null {
  if (tokenize(query).length === 0) return null;
  const exact = index.search(query, { prefix: true, combineWith: 'AND' });
  const results = exact.length > 0 ? exact : index.search(query, { prefix: true, fuzzy: typoDistance, combineWith: 'AND' });
  return new Map(results.map((r) => [r.id as number, r.score]));
}
