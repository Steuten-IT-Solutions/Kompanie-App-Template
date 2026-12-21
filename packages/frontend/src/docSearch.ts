import MiniSearch from 'minisearch';
import type { DocCategory, DocumentInfo } from './api';

/**
 * Suche in der Liste der Dokumente (Plan „Textsuche in der Dokumentenliste“): Titel, Kategorie und Text der Datei, unscharf.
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
 * Mehrere Wörter müssen alle vorkommen (in Titel, Kategorie oder Text, auch verteilt).
 *
 * Den Text der Dateien liest der Browser beim Hochladen aus (docText.ts); die App lädt ihn erst beim ersten Suchen
 * (GET /documents/texts). Steht ein Suchwort nur im Text, zeigt die Liste jede Fundstelle mit einem Ausschnitt; ein Tipp
 * darauf öffnet eine PDF an dieser Stelle.
 */

/** Was durchsucht wird. */
export interface SearchableDocument {
  id: number;
  title: string;
  category: string;
  /** Text aus der Datei; '' solange nicht geladen oder die Datei keinen hat */
  text: string;
}

/** Ausschnitt aus dem Text um ein gefundenes Wort: davor, das Wort, danach (mit „…“, wo gekürzt). */
export interface Snippet {
  before: string;
  match: string;
  after: string;
}

/**
 * Ein Treffer: Bewertung (höher = besser) und, wenn Suchwörter im Text der Datei stehen, je Fundstelle ein Ausschnitt in
 * der Reihenfolge im Text. terms: die Begriffe im Index, die im Text gefunden wurden; damit findet die Anzeige einer PDF
 * dieselben Stellen (findInPdf.ts).
 */
export interface DocHit {
  score: number;
  snippets: Snippet[];
  terms: string[];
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
    fields: ['title', 'category', 'text'],
    tokenize,
    // Beim Aufbau mit Wortteilen, bei der Suche nur das eingegebene Wort
    processTerm: (term) => indexTerms(term),
    searchOptions: { processTerm: normalizeTerm, tokenize, boost: { title: 3, category: 2 } },
  });
  index.addAll(docs);
  return index;
}

/** Index für die Liste: Titel in der Sprache der App, Name der Kategorie, Text der Datei (sofern geladen). */
export function buildDocumentIndex(
  docs: DocumentInfo[],
  categories: DocCategory[],
  texts: ReadonlyMap<number, string> | null = null,
): DocSearchIndex {
  const names = new Map(categories.map((c) => [c.id, c.title]));
  return buildIndex(
    docs.map((d) => ({
      id: d.id,
      title: d.title,
      category: d.category_id === null ? '' : (names.get(d.category_id) ?? ''),
      text: texts?.get(d.id) ?? '',
    })),
  );
}

/** Zeichen vor und nach dem gefundenen Wort im Ausschnitt. */
const CONTEXT = 60;
/** Höchstens so viele Fundstellen je Dokument (ein Wort, das hundertfach vorkommt, hilft auch so nicht weiter). */
export const MAX_SNIPPETS = 200;

/** Steht das Wort unter einem der gefundenen Begriffe im Index (auch als Wortteil oder Wortanfang)? */
export function wordMatches(word: string, terms: readonly string[]): boolean {
  return indexTerms(word).some((it) => terms.some((term) => it.startsWith(term)));
}

/**
 * Wörter eines Textes in Reihenfolge, mit Stelle. Dieselbe Zählung nutzt die Anzeige der PDF (findInPdf.ts), damit
 * „Fundstelle 3“ in der Liste auch in der Datei die dritte ist.
 */
export const WORD = /[\p{L}\p{N}]+/gu;

/**
 * Ausschnitte um jedes Wort im Text, das unter einem der gefundenen Begriffe im Index steht, in der Reihenfolge im Text.
 * Ein Ausschnitt beginnt und endet an Wortgrenzen.
 */
export function makeSnippets(text: string, terms: readonly string[], max = MAX_SNIPPETS): Snippet[] {
  const found: Snippet[] = [];
  if (terms.length === 0) return found;
  const words = new RegExp(WORD.source, WORD.flags);
  for (let m = words.exec(text); m && found.length < max; m = words.exec(text)) {
    const word = m[0];
    if (!wordMatches(word, terms)) continue;
    const start = m.index;
    const end = start + word.length;
    let from = Math.max(0, start - CONTEXT);
    let to = Math.min(text.length, end + CONTEXT);
    if (from > 0) from = text.indexOf(' ', from) + 1 || from;
    if (from > start) from = start;
    if (to < text.length) to = Math.max(end, text.lastIndexOf(' ', to));
    found.push({
      before: (from > 0 ? '…' : '') + text.slice(from, start),
      match: word,
      after: text.slice(end, to) + (to < text.length ? '…' : ''),
    });
  }
  return found;
}

/**
 * Treffer zu einer Eingabe je Kennung des Dokuments. null bei leerer Eingabe, also: nicht filtern. Erst exakt und mit
 * Wortanfängen; nur wenn das nichts findet, mit Tippfehlern.
 *
 * texts: der Text je Dokument für die Ausschnitte. Ausschnitte gibt es für Wörter, die nur im Text stehen; was im
 * Titel steht, sieht man ja schon.
 */
export function searchDocuments(
  index: DocSearchIndex,
  query: string,
  texts: ReadonlyMap<number, string> | null = null,
): Map<number, DocHit> | null {
  if (tokenize(query).length === 0) return null;
  const exact = index.search(query, { prefix: true, combineWith: 'AND' });
  const results = exact.length > 0 ? exact : index.search(query, { prefix: true, fuzzy: typoDistance, combineWith: 'AND' });
  return new Map(
    results.map((r) => {
      // Begriffe im Index, die nur im Text gefunden wurden (bei Tippfehlern die richtig geschriebenen)
      const textTerms = Object.entries(r.match)
        .filter(([, f]) => f.includes('text') && !f.includes('title'))
        .map(([term]) => term);
      const text = texts?.get(r.id as number) ?? '';
      const snippets = text ? makeSnippets(text, textTerms) : [];
      return [r.id as number, { score: r.score, snippets, terms: textTerms }];
    }),
  );
}
