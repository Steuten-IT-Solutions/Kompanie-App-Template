import { Suspense, useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { api, can, type DocCategory, type DocumentInfo, type DocumentText, type DocVisibility } from '../api';
import brand from '../generated/brand';
import { previewRole } from '../preview';
import {
  DOC_SORT_LABELS,
  docGroupKey,
  groupDocuments,
  groupKey,
  loadDocSort,
  saveDocSort,
  type DocGroup,
  type DocSort,
} from '../documents';
import { buildDocumentIndex, searchDocuments, type DocHit } from '../docSearch';
import { formatBytes, formatDate } from '../format';
import { pruneDocumentCache, whenControlled } from '../offline';
import { goBack, navigate, useEntryState } from '../router';
import { safeFileName } from '../downloadFiles';
import { saveFile } from '../saveFile';
import { Caps, Empty, ErrorBox, FoldSection, lazyView, Loading, useAsync } from '../ui';
import { sources } from '../viewData';
import { t, tn } from '../i18n';
import type { PdfFind } from './PdfViewer';

const PdfViewer = lazyView(() => import('./PdfViewer'));

/** Zuletzt angezeigtes Dokument: Seine Kategorie ist beim Zurückkehren zur Liste aufgeklappt. */
let lastOpened: number | null = null;

/**
 * Fundstelle, an der die Anzeige eines Dokuments beginnt (Tipp auf einen Ausschnitt oder „Öffnen“ während einer Suche).
 * Im Modul statt in der Adresse: Ein Link auf das Dokument soll ohne Suche aufgehen.
 */
let openAt: { docId: number; find: PdfFind } | null = null;

/** Dokument öffnen, bei einer Suche mit den Fundstellen im Text (n: die Fundstelle, die zuerst zu sehen ist). */
function openDocument(doc: DocumentInfo, hit: DocHit | undefined, n = 0) {
  openAt = hit && hit.snippets.length > 0 ? { docId: doc.id, find: { terms: hit.terms, n } } : null;
  navigate(`dokumente/${doc.id}`);
}

/** Dateitypen für die Auswahl beim Hochladen (prüft auch der Server). */
export const ACCEPT = '.pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.odt,.ods,.odp';

const TYPE_LABELS: Record<string, string> = {
  pdf: 'PDF',
  jpg: t('Bild'),
  jpeg: t('Bild'),
  png: t('Bild'),
  doc: 'Word',
  docx: 'Word',
  odt: t('Text'),
  xls: 'Excel',
  xlsx: 'Excel',
  ods: t('Tabelle'),
  ppt: 'PowerPoint',
  pptx: 'PowerPoint',
  odp: t('Präsentation'),
};

export const typeLabel = (doc: DocumentInfo) => TYPE_LABELS[doc.ext] ?? doc.ext.toUpperCase();

export const VISIBILITY_LABELS: Record<DocVisibility, string> = {
  members: t('Alle Mitglieder'),
  managers: t('Nur wer eingeschränkte {documents} sehen darf', { documents: brand.labels.sections.documents }),
};

/** Gewählte Sortierung, auf dem Gerät gemerkt (für Mitgliederansicht und „Dokumente verwalten“ gemeinsam). */
export function useDocSort() {
  const [sort, setSort] = useState<DocSort>(loadDocSort);
  const change = useCallback((next: DocSort) => {
    setSort(next);
    saveDocSort(next);
  }, []);
  return [sort, change] as const;
}

/** Aufgeklappte Kategorien. Beim Öffnen des Bereichs sind alle zu, beim Zurückkommen wie verlassen (nicht auf dem Gerät gespeichert). */
export function useOpenGroups() {
  const [open, setOpen] = useEntryState<ReadonlySet<string>>('document-groups', () => new Set());
  const toggle = useCallback(
    (key: string) =>
      setOpen((o) => {
        const next = new Set(o);
        if (!next.delete(key)) next.add(key);
        return next;
      }),
    [setOpen],
  );
  const show = useCallback((key: string) => setOpen((o) => (o.has(key) ? o : new Set(o).add(key))), [setOpen]);
  return { isOpen: (key: string) => open.has(key), toggle, show };
}

const NO_DOCS: DocumentInfo[] = [];
const NO_CATEGORIES: DocCategory[] = [];

/**
 * Suche in der Liste (docSearch.ts): Eingabe und Treffer. Die Eingabe bleibt beim Zurückkehren zur Liste erhalten.
 * hits ist null, solange nichts eingegeben ist (dann wird nicht gefiltert).
 */
export function useDocSearch(
  docs: DocumentInfo[] | undefined,
  categories: DocCategory[] | undefined,
  name: string,
  /** Texte gleich laden, nicht erst beim Suchen (Dokumente verwalten: Hinweis und Nachholen) */
  preload = false,
) {
  const [query, setQuery] = useEntryState(name, '');
  const list = docs ?? NO_DOCS;
  const cats = categories ?? NO_CATEGORIES;
  const allTexts = useDocTexts(list, preload || query.trim() !== '');
  const texts = useMemo(() => (allTexts ? new Map([...allTexts].filter((e): e is [number, string] => !!e[1])) : null), [allTexts]);
  // Der Index entsteht neu, wenn sich die Liste oder die Texte ändern; bei einigen hundert Dokumenten dauert das kaum.
  const index = useMemo(() => buildDocumentIndex(list, cats, texts), [list, cats, texts]);
  const hits = useMemo(() => searchDocuments(index, query, texts), [index, query, texts]);
  return { query, setQuery, hits, texts: allTexts };
}

/**
 * Text der Dateien für die Suche, erst geladen, wenn jemand sucht (wanted). Wie jede Abfrage hält der Service Worker die
 * Antwort, so klappt die Suche im Text auch offline. Ohne Netz und ohne gespeicherte Antwort: nur Titel und Kategorie.
 * Nur Texte zur aktuellen Fassung zählen; gibt es eine neue Fassung, holt die App die Texte neu.
 */
function useDocTexts(docs: DocumentInfo[], wanted: boolean): ReadonlyMap<number, string | null> | null {
  const [loaded, setLoaded] = useState<DocumentText[] | null>(null);
  // Für welche Liste die Texte zuletzt angefragt wurden: eine neue Liste (z. B. nach dem Hochladen) fragt neu an.
  const [askedFor, setAskedFor] = useState<DocumentInfo[] | null>(null);
  const needed = wanted && docs.length > 0 && askedFor !== docs;
  const mounted = useRef(true);
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);
  useEffect(() => {
    if (!needed) return;
    setAskedFor(docs);
    api
      .documentTexts()
      .then((texts) => mounted.current && setLoaded(texts))
      .catch(() => undefined);
  }, [needed, docs]);
  return useMemo(() => {
    if (!loaded) return null;
    // Text einer älteren Fassung nicht verwenden (bis der neue da ist)
    const versions = new Map(docs.map((d) => [d.id, d.version]));
    return new Map(loaded.filter((x) => versions.get(x.id) === x.version).map((x) => [x.id, x.text]));
  }, [loaded, docs]);
}

/** So viele Fundstellen zeigt die Liste sofort, die übrigen nach einem Tipp auf „Alle … zeigen“. */
const SNIPPETS_SHOWN = 3;

/**
 * Fundstellen im Text einer Datei, je eine Zeile mit Ausschnitt und hervorgehobenem Wort. Mit onOpen ist jede Zeile ein
 * Knopf, der das Dokument an dieser Fundstelle öffnet (nur PDFs; andere Dateien zeigt die App nicht an).
 */
export function DocSnippets({ hit, onOpen }: { hit: DocHit | undefined; onOpen?: (n: number) => void }) {
  const [all, setAll] = useState(false);
  const snippets = hit?.snippets ?? [];
  if (snippets.length === 0) return null;
  const shown = all ? snippets : snippets.slice(0, SNIPPETS_SHOWN);
  return (
    <ol className="doc-snippets">
      {shown.map((snippet, n) => {
        const text = (
          <>
            {snippet.before}
            <mark>{snippet.match}</mark>
            {snippet.after}
          </>
        );
        return (
          <li key={n} className="row-sub doc-snippet">
            {onOpen ? (
              <button
                type="button"
                className="doc-snippet-open"
                title={t('Fundstelle {n} im Dokument zeigen', { n: n + 1 })}
                onClick={() => onOpen(n)}
              >
                {text}
              </button>
            ) : (
              text
            )}
          </li>
        );
      })}
      {snippets.length > SNIPPETS_SHOWN && (
        <li>
          <button type="button" className="btn btn-link doc-snippets-more" aria-expanded={all} onClick={() => setAll(!all)}>
            {all
              ? t('Weniger Fundstellen zeigen')
              : tn('Alle {count} Fundstellen zeigen', 'Alle {count} Fundstellen zeigen', snippets.length)}
          </button>
        </li>
      )}
    </ol>
  );
}

/** Suchfeld über der Liste, darunter die Zahl der Treffer. */
export function DocSearchField({
  query,
  onChange,
  hits,
}: {
  query: string;
  onChange: (query: string) => void;
  hits: ReadonlyMap<number, DocHit> | null;
}) {
  return (
    <>
      <input
        className="search doc-search"
        type="search"
        placeholder={t('In {documents} suchen …', { documents: brand.labels.sections.documents })}
        aria-label={t('In {documents} suchen', { documents: brand.labels.sections.documents })}
        value={query}
        onChange={(e) => onChange(e.target.value)}
      />
      {hits && (
        <p className="small muted doc-search-count" role="status">
          {hits.size === 0 ? t('Nichts gefunden.') : tn('{count} Treffer', '{count} Treffer', hits.size)}
        </p>
      )}
    </>
  );
}

export function DocSortSelect({ value, onChange }: { value: DocSort; onChange: (sort: DocSort) => void }) {
  return (
    // Kein umschließendes <label>: dessen Text enthielte sonst alle Optionen („Stand neu → alt“ …).
    <div className="field doc-sort">
      <span id="doc-sort-label">{t('Sortierung')}</span>
      <select aria-labelledby="doc-sort-label" value={value} onChange={(e) => onChange(e.target.value as DocSort)}>
        {(Object.keys(DOC_SORT_LABELS) as DocSort[]).map((s) => (
          <option key={s} value={s}>
            {DOC_SORT_LABELS[s]}
          </option>
        ))}
      </select>
    </div>
  );
}

/**
 * Eine Kategorie als einklappbarer Abschnitt: Kopf mit Name und Anzahl, z. B. „Protokolle (12)“.
 * Gibt es gar keine Kategorien (Gruppe ohne Titel), steht die Liste direkt da.
 */
export function DocGroupSection({
  group,
  open,
  onToggle,
  children,
}: {
  group: DocGroup;
  open: boolean;
  onToggle: () => void;
  children: ReactNode;
}) {
  if (!group.title) return <section className="doc-group">{children}</section>;
  return (
    <FoldSection
      id={`doc-group-${groupKey(group)}`}
      className="doc-group"
      title={`${group.title} (${group.docs.length})`}
      open={open}
      onToggle={onToggle}
    >
      {children}
    </FoldSection>
  );
}

export function DocIcon({ kind }: { kind: DocumentInfo['kind'] }) {
  const paths = {
    pdf: 'M6 2h8l6 6v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2zm7 1.5V9h5.5L13 3.5zM8 13v1.5h8V13H8zm0 3v1.5h8V16H8zm0-6v1.5h4V10H8z',
    image:
      'M4 5h16a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zm1 11.5V17h14v-2.5l-4-4-3.5 3.5-2-2L5 16.5zM8.5 7a1.75 1.75 0 1 0 0 3.5 1.75 1.75 0 0 0 0-3.5z',
    file: 'M6 2h8l6 6v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2zm7 1.5V9h5.5L13 3.5zM11 11v4.2l-1.6-1.6-1.1 1.1L12 18.4l3.7-3.7-1.1-1.1-1.6 1.6V11h-2z',
  };
  return (
    <svg viewBox="0 0 24 24" width="28" height="28" aria-hidden="true">
      <path fill="currentColor" d={paths[kind]} />
    </svg>
  );
}

/** Lädt die Datei über den Service Worker – danach liegt sie offline im Cache. */
export async function fetchFile(doc: DocumentInfo): Promise<Blob> {
  await whenControlled();
  let res: Response;
  try {
    res = await fetch(doc.url, { credentials: 'same-origin' });
  } catch {
    throw new Error(t('Keine Verbindung und noch nicht offline gespeichert.'));
  }
  if (!res.ok) throw new Error(res.status === 404 ? t('Das Dokument wurde nicht gefunden.') : t('Fehler {status}', { status: res.status }));
  return res.blob();
}

/** Liegt die Datei schon im Cache des Service Workers (also offline verfügbar)? */
async function isCached(doc: DocumentInfo): Promise<boolean> {
  try {
    // ignoreVary: Hoster mit „Vary: accept“ – die gespeicherte Anfrage (fetch) hatte andere Kopfzeilen als diese.
    return 'caches' in window && !!(await caches.match(doc.url, { ignoreVary: true }));
  } catch {
    return false;
  }
}

/** iPhone: über „Teilen“ in Dateien sichern; sonst normaler Download. */
async function download(doc: DocumentInfo): Promise<void> {
  const blob = await fetchFile(doc);
  await saveFile(blob, `${safeFileName(doc.title, 'Dokument')}.${doc.ext}`, { title: doc.title, mime: doc.mime });
}

/** Bild in der App anzeigen (über fetch, damit es offline verfügbar wird). */
function ImageView({ doc }: { doc: DocumentInfo }) {
  const [src, setSrc] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    let url: string | null = null;
    let alive = true;
    fetchFile(doc)
      .then((blob) => {
        url = URL.createObjectURL(blob);
        if (alive) setSrc(url);
      })
      .catch((e: Error) => alive && setError(e.message));
    return () => {
      alive = false;
      if (url) URL.revokeObjectURL(url);
    };
  }, [doc]);
  if (error) return <p className="error">{error}</p>;
  if (!src) return <Loading shape="text" />;
  return <img className="pdf-page" src={src} alt={doc.title} />;
}

export default function Dokumente({ docId, onToast }: { docId?: number; onToast: (msg: string) => void }) {
  // Mit Schlüssel: Beim Öffnen eines Dokuments und beim Zurückkehren steht die Liste sofort da (statt „Lädt …“).
  const { data, error, loading, reload } = useAsync(sources.documents.load, sources.documents.deps, sources.documents.key);
  const [offline, setOffline] = useState<Record<number, boolean>>({});
  const [busy, setBusy] = useState<number | null>(null);
  const [sort, setSort] = useDocSort();
  const { isOpen, toggle, show } = useOpenGroups();
  const { query, setQuery, hits } = useDocSearch(data?.documents, data?.categories, 'document-query');

  // Die Kategorie des geöffneten Dokuments ist beim Zurückkehren zur Liste aufgeklappt. Die Ansicht wird beim
  // Wechsel der Adresse neu aufgebaut; deshalb merkt sich das Modul, welches Dokument zuletzt offen war.
  useEffect(() => {
    if (docId) {
      lastOpened = docId;
      return;
    }
    const doc = lastOpened ? data?.documents.find((d) => d.id === lastOpened) : undefined;
    if (doc) {
      show(docGroupKey(doc.category_id, data?.categories ?? []));
      lastOpened = null;
    }
  }, [data, docId, show]);

  // Ohne Suche in der Liste: Ein Dokument geht danach ohne Fundstellen auf (auch über einen Link).
  useEffect(() => {
    if (!docId && !hits) openAt = null;
  }, [docId, hits]);

  // Nur Dokumente aus der aktuellen Liste offline behalten (gelöscht, nicht mehr sichtbar, ältere Fassung).
  // Nicht in der Vorschau (Issue #63): Dort sähe die Liste weniger, die gespeicherten Dokumente des Admins blieben aber.
  useEffect(() => {
    if (data && !previewRole()) void pruneDocumentCache(data.documents.map((d) => d.url));
  }, [data]);

  useEffect(() => {
    let alive = true;
    for (const doc of data?.documents ?? []) {
      void isCached(doc).then((ok) => alive && ok && setOffline((o) => ({ ...o, [doc.id]: true })));
    }
    return () => {
      alive = false;
    };
    // Auch nach dem Zurückkehren aus der Anzeige: Geöffnetes liegt jetzt im Cache.
  }, [data, docId]);

  if (loading && !data) return <Loading />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const docs = data?.documents ?? [];

  if (docId) {
    const open = docs.find((d) => d.id === docId);
    if (!open) return <Empty>{t('Dieses Dokument gibt es nicht (mehr).')}</Empty>;
    return (
      <div>
        <button className="btn btn-link back" onClick={() => goBack('dokumente')}>
          {t('‹ Alle {section}', { section: brand.labels.sections.documents })}
        </button>
        <h2 className="member-name">{open.title}</h2>
        <p className="muted small doc-stand">{t('Stand: {date}', { date: formatDate(open.date) })}</p>
        {open.kind === 'pdf' ? (
          <Suspense fallback={<Loading shape="text" chunk />}>
            <PdfViewer url={open.url} title={open.title} find={openAt?.docId === open.id ? openAt.find : undefined} />
          </Suspense>
        ) : open.kind === 'image' ? (
          <ImageView doc={open} />
        ) : (
          <Empty>{t('Dieses Dokument lässt sich nur herunterladen.')}</Empty>
        )}
      </div>
    );
  }

  async function save(doc: DocumentInfo) {
    setBusy(doc.id);
    try {
      await download(doc);
      if (await isCached(doc)) setOffline((o) => ({ ...o, [doc.id]: true }));
    } catch (e) {
      onToast((e as Error).message);
    } finally {
      setBusy(null);
    }
  }

  const groups = groupDocuments(docs, data?.categories ?? [], sort, hits);

  return (
    <div>
      {can('manage_documents') && (
        <button className="btn btn-secondary btn-block manage-events" onClick={() => navigate('dokumente/verwalten')}>
          <Caps text={t('{section} verwalten', { section: brand.labels.sections.documents })} />
        </button>
      )}
      {docs.length === 0 ? (
        <Empty>{t('Es sind noch keine Dateien hinterlegt.')}</Empty>
      ) : (
        <>
          <DocSearchField query={query} onChange={setQuery} hits={hits} />
          <DocSortSelect value={sort} onChange={setSort} />
        </>
      )}
      {groups.map((g) => (
        // Bei einer Suche sind alle Kategorien mit Treffern offen.
        <DocGroupSection key={groupKey(g)} group={g} open={!!hits || isOpen(groupKey(g))} onToggle={() => !hits && toggle(groupKey(g))}>
          <ul className="card-list">
            {g.docs.map((doc) => (
              <li key={doc.id} className="card doc-card">
                <div className="doc-head">
                  <span className={`doc-icon doc-icon-${doc.kind}`}>
                    <DocIcon kind={doc.kind} />
                  </span>
                  <div className="row-main">
                    <div className="row-title">
                      {doc.title}
                      {doc.visibility === 'managers' && <span className="badge badge-level-guest">{t('Eingeschränkt')}</span>}
                    </div>
                    <div className="row-sub">
                      {t('Stand: {date} · {type}, {size}', {
                        date: formatDate(doc.date),
                        type: typeLabel(doc),
                        size: formatBytes(doc.size),
                      })}
                    </div>
                    <DocSnippets
                      hit={hits?.get(doc.id)}
                      onOpen={doc.kind === 'pdf' ? (n) => openDocument(doc, hits?.get(doc.id), n) : undefined}
                    />
                    {offline[doc.id] && <div className="doc-offline">{t('✓ Auch offline verfügbar')}</div>}
                  </div>
                </div>
                <div className={doc.kind === 'file' ? 'button-row single' : 'button-row'}>
                  {doc.kind !== 'file' && (
                    <button className="btn" onClick={() => openDocument(doc, hits?.get(doc.id))}>
                      {t('Öffnen')}
                    </button>
                  )}
                  <button className="btn btn-secondary" disabled={busy === doc.id} onClick={() => save(doc)}>
                    {t('Herunterladen')}
                  </button>
                </div>
              </li>
            ))}
          </ul>
        </DocGroupSection>
      ))}
    </div>
  );
}
