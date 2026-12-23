import { useState, type FormEvent } from 'react';
import { api, type CatalogItem } from '../../api';
import { formatPoints } from '../../format';
import { Caps, Empty, ErrorBox, Loading, useAsync } from '../../ui';
import { sources } from '../../viewData';
import { useDragSort, useSaveQueue } from '../../dragSort';
import { promptAsk } from '../../ask';
import { t } from '../../i18n';
import { sec } from './gemeinsam';

/* ------------------------------------------------------------------ */

export function Catalog({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(sources.catalogAll.load, sources.catalogAll.deps, sources.catalogAll.key);
  const [title, setTitle] = useState('');
  const [points, setPoints] = useState('');
  const [busy, setBusy] = useState(false);

  // Reihenfolge per Ziehen am Griff (Issue #176), wie bei den Titeln; gilt auch für die Vorlagen beim Punkte vergeben.
  const saveOrder = useSaveQueue();
  function reorder(next: CatalogItem[]) {
    // Gleich in der neuen Reihenfolge zeigen, damit der Eintrag nach dem Loslassen nicht zurückspringt
    setData(next);
    saveOrder(
      () => api.reorderCatalog(next.map((c) => c.id)),
      setData,
      (e) => {
        onToast(e.message);
        reload();
      },
    );
  }
  const sort = useDragSort(data ?? [], reorder);

  async function run(action: () => Promise<unknown>, msg: string) {
    setBusy(true);
    try {
      await action();
      onToast(msg);
      reload();
      return true;
    } catch (e) {
      onToast((e as Error).message);
      return false;
    } finally {
      setBusy(false);
    }
  }

  async function add(e: FormEvent) {
    e.preventDefault();
    const n = Number(points);
    if (!title.trim() || !Number.isInteger(n)) {
      onToast(t('Bitte Titel und ganze Punktzahl angeben.'));
      return;
    }
    if (await run(() => api.createCatalogItem(title.trim(), n), t('Vorlage angelegt'))) {
      setTitle('');
      setPoints('');
    }
  }

  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;

  return (
    <div>
      <form className="form card" onSubmit={add}>
        <div className="field-row">
          <label className="field grow">
            <span>{t('Neue Vorlage')}</span>
            <input type="text" placeholder={t('z. B. Teilnahme am Sommerfest')} value={title} onChange={(e) => setTitle(e.target.value)} />
          </label>
          <label className="field narrow">
            <span>
              <Caps text={sec.points} />
            </span>
            <input type="number" inputMode="numeric" step="1" value={points} onChange={(e) => setPoints(e.target.value)} />
          </label>
        </div>
        <button className="btn btn-block" type="submit" disabled={busy}>
          {t('Hinzufügen')}
        </button>
      </form>
      {(data ?? []).length > 1 && (
        <p className="muted small">{t('Die Reihenfolge gilt auch für die Vorlagen beim Vergeben; zum Ändern am Griff links ziehen.')}</p>
      )}
      <ul className="card-list">
        {(data ?? []).map((c, i, list) => (
          <li key={c.id} {...sort.itemProps(i, `card row ${c.active ? '' : 'inactive'}`)}>
            {list.length > 1 && sort.handle(i, c.title)}
            <div className="row-main">
              <div className="catalog-row-top">
                <div>
                  <div className="row-title">{c.title}</div>
                  <div className="row-sub">{c.active ? t('aktiv') : t('deaktiviert')}</div>
                </div>
                <div className="row-value pos">{formatPoints(c.points)}</div>
              </div>
              <div className="row-actions catalog-row-actions">
                <button
                  className="btn btn-small btn-secondary"
                  disabled={busy}
                  onClick={async () => {
                    const next = await promptAsk(t('{points} für „{title}“', { points: sec.points, title: c.title }), String(c.points));
                    if (next === null) return;
                    const n = Number(next);
                    if (!Number.isInteger(n)) return onToast(t('Bitte eine ganze Zahl angeben.'));
                    void run(() => api.updateCatalogItem(c.id, { points: n }), t('Gespeichert'));
                  }}
                >
                  {t('Wert ändern')}
                </button>
                <button
                  className="btn btn-small btn-secondary"
                  disabled={busy}
                  onClick={() =>
                    run(() => api.updateCatalogItem(c.id, { active: !c.active }), c.active ? t('Deaktiviert') : t('Aktiviert'))
                  }
                >
                  {c.active ? t('Deaktivieren') : t('Aktivieren')}
                </button>
              </div>
            </div>
          </li>
        ))}
        {(data ?? []).length === 0 && <Empty>{t('Noch keine Vorlagen. Lege oben die erste an.')}</Empty>}
      </ul>
    </div>
  );
}
