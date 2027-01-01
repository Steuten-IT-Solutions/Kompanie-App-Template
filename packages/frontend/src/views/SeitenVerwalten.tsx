import { Suspense, useEffect, useRef, useState, type FormEvent } from 'react';
import { api, ApiError, config, type PageAudience, type PageDetail, type PageInput, type PageSummary } from '../api';
import { useDragSort, useSaveQueue } from '../dragSort';
import { formatShortTime } from '../format';
import brand from '../generated/brand';
import { Empty, ErrorBox, lazyView, Loading, useAsync } from '../ui';
import { sources } from '../viewData';
import { PageBadges } from './Seiten';
import { blocksInput, draftsFrom, newBlock, type BlockDraft } from '../blocks/blockDrafts';
import { confirmAsk } from '../ask';
import { IconButton } from '../icons';
import { t } from '../i18n';
import { TranslationsHint } from '../language';

const BlocksEditor = lazyView(() => import('../blocks/BlocksEditor'));

const sec = brand.labels.sections;

/** Grenze wie auf dem Server (PageService::TITLE_MAX). */
const TITLE_MAX = 100;

type Draft = { title: string; audience: PageAudience; in_app: boolean; blocks: BlockDraft[] };
/** Neue Seiten beginnen mit einem leeren Textblock. */
const empty = (): Draft => ({ title: '', audience: 'members', in_app: true, blocks: [newBlock('text')] });

/** Zum Speichern; nur für die Webseite geht nur eine Seite, die für alle sichtbar ist. */
const inputOf = (d: Draft): PageInput => ({
  title: d.title.trim(),
  audience: d.audience,
  in_app: d.in_app || d.audience !== 'public',
  blocks: blocksInput(d.blocks),
});

function PageFields({
  draft,
  onChange,
  idPrefix,
  autoFocus,
}: {
  draft: Draft;
  onChange: (d: Draft) => void;
  idPrefix: string;
  autoFocus?: boolean;
}) {
  const set = (patch: Partial<Draft>) => onChange({ ...draft, ...patch });
  return (
    <>
      <label className="field">
        <span>{t('Titel')}</span>
        <input
          type="text"
          maxLength={TITLE_MAX}
          value={draft.title}
          onChange={(e) => set({ title: e.target.value })}
          required
          autoFocus={autoFocus}
        />
      </label>
      <label className="field">
        <span>{t('Für wen?')}</span>
        <select value={draft.audience} onChange={(e) => set({ audience: e.target.value as PageAudience })}>
          <option value="members">{t('Nur Mitglieder')}</option>
          <option value="public">{t('Alle, auch ohne Anmeldung')}</option>
        </select>
      </label>
      {draft.audience === 'public' && !!config?.features.website && (
        <label className="field">
          <span>{t('Wo steht die Seite?')}</span>
          <select value={draft.in_app ? 'app' : 'website'} onChange={(e) => set({ in_app: e.target.value === 'app' })}>
            <option value="app">{t('In der App (und auf der Webseite, wenn dort gewählt)')}</option>
            <option value="website">{t('Nur auf der Webseite')}</option>
          </select>
          <small className="muted">{t('Auf die Webseite kommt sie unter Verwaltung → Webseite → Seiten und Menü.')}</small>
        </label>
      )}
      <div className="field">
        <span>{t('Inhalt')}</span>
        <Suspense fallback={<Loading shape="text" chunk />}>
          <BlocksEditor value={draft.blocks} onChange={(blocks) => set({ blocks })} idPrefix={idPrefix} />
        </Suspense>
      </div>
    </>
  );
}

/**
 * Eine Seite bearbeiten: lädt den Entwurf, sonst die veröffentlichte Fassung (deutsch, auch wenn die App auf Englisch
 * läuft), und den Stand; hat jemand dazwischen gespeichert, sagt der Server 409 conflict. Veröffentlichen, als Entwurf
 * merken, Entwurf verwerfen oder zurückziehen.
 */
function PageEditor({ id, onDone, onToast }: { id: number; onDone: (saved: boolean) => void; onToast: (msg: string) => void }) {
  const [loaded, setLoaded] = useState<PageDetail | null>(null);
  const [draft, setDraft] = useState<Draft>(empty);
  const [editorKey, setEditorKey] = useState(0);
  const { error, reload } = useAsync(
    () =>
      api.pageDraft(id).then((p) => {
        setLoaded(p);
        setDraft({ title: p.title, audience: p.audience, in_app: p.in_app !== false, blocks: draftsFrom(p.blocks, p.body) });
        setEditorKey((k) => k + 1);
        return p;
      }),
    [id],
  );
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [conflict, setConflict] = useState(false);

  async function save(data: PageInput, msg: string) {
    if (!loaded) return;
    setBusy(true);
    setFormError(null);
    try {
      await api.updatePage(id, { ...data, updated_at: loaded.updated_at });
      onToast(msg);
      onDone(true);
    } catch (err) {
      setConflict(err instanceof ApiError && err.code === 'conflict');
      setFormError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  if (error) return <ErrorBox message={error} onRetry={reload} />;
  if (!loaded) return <Loading shape="form" />;
  const published = loaded.published !== false;
  const hasDraft = loaded.draft === true;
  return (
    <form
      className="form"
      onSubmit={(e) => {
        e.preventDefault();
        void save({ ...inputOf(draft), published: true }, published && !hasDraft ? t('Gespeichert') : t('Veröffentlicht'));
      }}
    >
      {(hasDraft || !published) && (
        <p className="muted small">
          {published
            ? t('Du bearbeitest den Entwurf. Andere sehen weiter die veröffentlichte Fassung.')
            : t('Diese Seite ist noch nicht veröffentlicht. Nur wer Seiten verwaltet, sieht sie.')}
        </p>
      )}
      <PageFields key={editorKey} draft={draft} onChange={setDraft} idPrefix={`page-${id}`} autoFocus />
      {formError && (
        <p className="form-error" role="alert">
          {formError}
        </p>
      )}
      <div className="button-row">
        <button className="btn" type="submit" disabled={busy || conflict}>
          {published && !hasDraft ? t('Speichern') : t('Veröffentlichen')}
        </button>
        <button
          className="btn btn-secondary"
          type="button"
          disabled={busy || conflict || draft.title.trim() === ''}
          onClick={() => void save({ ...inputOf(draft), draft: true }, t('Entwurf gespeichert'))}
        >
          {t('Als Entwurf speichern')}
        </button>
        {conflict && (
          <button
            className="btn btn-secondary"
            type="button"
            onClick={async () => {
              if (!(await confirmAsk(t('Neu laden? Deine Änderungen gehen dabei verloren.')))) return;
              setConflict(false);
              setFormError(null);
              setLoaded(null);
              reload();
            }}
          >
            {t('Neu laden')}
          </button>
        )}
        <button className="btn btn-secondary" type="button" onClick={() => onDone(false)}>
          {t('Abbrechen')}
        </button>
      </div>
      {published && (
        <div className="button-row">
          {hasDraft ? (
            <button
              className="btn btn-small btn-secondary"
              type="button"
              disabled={busy || conflict}
              onClick={async () =>
                (await confirmAsk(t('Entwurf verwerfen? Die veröffentlichte Fassung bleibt.'))) &&
                void save({ draft: false }, t('Entwurf verworfen'))
              }
            >
              {t('Entwurf verwerfen')}
            </button>
          ) : (
            <button
              className="btn btn-small btn-secondary"
              type="button"
              disabled={busy || conflict}
              onClick={async () =>
                (await confirmAsk(
                  t('Seite „{title}“ zurückziehen? Sie wird wieder ein Entwurf, und nur wer Seiten verwaltet, sieht sie.', {
                    title: loaded.title,
                  }),
                )) && void save({ published: false }, t('Zurückgezogen'))
              }
            >
              {t('Zurückziehen')}
            </button>
          )}
        </div>
      )}
    </form>
  );
}

/**
 * Verwaltung → Einrichtungen → Seiten (Issue #287): eigene Seiten anlegen, bearbeiten (Titel, für wen, Inhalt aus Blöcken),
 * als Entwurf oder gleich veröffentlicht, Reihenfolge per Griff, löschen. Das Formular für eine neue Seite öffnet erst die
 * Karte mit dem Plus am Ende der Liste; beim Bearbeiten ist beides ausgeblendet (ein angefangener Text bleibt erhalten).
 */
export function PageAdmin({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(sources.pages.load, sources.pages.deps, sources.pages.key);
  const [draft, setDraft] = useState<Draft>(empty);
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<number | null>(null);
  const newForm = useRef<HTMLLIElement>(null);
  // Die Karte mit dem Plus steht unten: Das Formular gleich ganz ins Bild holen, nicht nur sein erstes Feld.
  useEffect(() => {
    if (creating) newForm.current?.scrollIntoView({ block: 'start' });
  }, [creating]);
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  async function run(action: () => Promise<unknown>, msg: string) {
    setBusy(true);
    setFormError(null);
    try {
      await action();
      onToast(msg);
      reload();
      return true;
    } catch (e) {
      setFormError((e as Error).message);
      return false;
    } finally {
      setBusy(false);
    }
  }

  async function add(asDraft: boolean) {
    if (await run(() => api.createPage({ ...inputOf(draft), draft: asDraft }), asDraft ? t('Entwurf angelegt') : t('Seite angelegt'))) {
      closeNew();
    }
  }

  function closeNew() {
    setDraft(empty());
    setFormError(null);
    setCreating(false);
  }

  const saveOrder = useSaveQueue();
  function reorder(next: PageSummary[]) {
    setData(next);
    setFormError(null);
    saveOrder(
      () => api.reorderPages(next.map((p) => p.id)),
      setData,
      (e) => {
        setFormError(e.message);
        reload();
      },
    );
  }

  const sort = useDragSort(data ?? [], reorder, editing !== null);

  if (loading && !data) return <Loading />;
  if (error || !data)
    return <ErrorBox message={error ?? t('Die {section} konnten nicht geladen werden.', { section: sec.pages })} onRetry={reload} />;
  const list = data;
  const showNew = creating && editing === null;
  const errorNote = formError && (
    <p className="form-error" role="alert">
      {formError}
    </p>
  );

  return (
    <div>
      <TranslationsHint />
      {!showNew && errorNote}
      {list.length === 0 && !showNew && <Empty>{t('Noch keine {section}.', { section: sec.pages })}</Empty>}
      <ul className="card-list page-admin-list">
        {list.map((p, i) =>
          editing === p.id ? (
            <li key={p.id} {...sort.itemProps(i, 'card')}>
              <PageEditor
                id={p.id}
                onToast={onToast}
                onDone={(saved) => {
                  setEditing(null);
                  if (saved) reload();
                }}
              />
            </li>
          ) : (
            <li key={p.id} {...sort.itemProps(i, 'card row')}>
              {list.length > 1 && sort.handle(i, p.title)}
              <div className="row-main">
                <div className="row-title">
                  {p.title} <PageBadges page={p} />
                </div>
                {p.updated_at && (
                  <div className="row-sub">
                    {p.updated_by_name
                      ? t('Zuletzt geändert {time} von {name}', { time: formatShortTime(p.updated_at), name: p.updated_by_name })
                      : t('Zuletzt geändert {time}', { time: formatShortTime(p.updated_at) })}
                  </div>
                )}
                <div className="row-actions">
                  <IconButton icon="edit" label={t('Bearbeiten')} disabled={busy} onClick={() => setEditing(p.id)} />
                  <IconButton
                    icon="delete"
                    label={t('Löschen')}
                    variant="danger"
                    disabled={busy}
                    onClick={async () =>
                      (await confirmAsk(t('Seite „{title}“ samt ihren Bildern löschen?', { title: p.title }))) &&
                      run(() => api.deletePage(p.id), t('Gelöscht'))
                    }
                  />
                </div>
              </div>
            </li>
          ),
        )}
        {showNew && (
          <li className="card page-new" ref={newForm}>
            <form
              className="form"
              onSubmit={(e: FormEvent) => {
                e.preventDefault();
                void add(false);
              }}
            >
              <h3>{t('Neue Seite')}</h3>
              <PageFields draft={draft} onChange={setDraft} idPrefix="page-new" autoFocus />
              {errorNote}
              <div className="button-row">
                <button className="btn" type="submit" disabled={busy}>
                  {t('Anlegen')}
                </button>
                <button
                  className="btn btn-secondary"
                  type="button"
                  disabled={busy || draft.title.trim() === ''}
                  onClick={() => void add(true)}
                >
                  {t('Als Entwurf anlegen')}
                </button>
                <button className="btn btn-secondary" type="button" disabled={busy} onClick={closeNew}>
                  {t('Abbrechen')}
                </button>
              </div>
            </form>
          </li>
        )}
        {!creating && editing === null && (
          <li className="page-add">
            <button
              type="button"
              onClick={() => {
                setFormError(null);
                setCreating(true);
              }}
            >
              <span aria-hidden="true">+</span>
              {t('Neue Seite')}
            </button>
          </li>
        )}
      </ul>
    </div>
  );
}
