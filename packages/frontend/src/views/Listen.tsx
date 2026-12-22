import { useEffect, useState } from 'react';
import { api, applyListsToFill, type FillList, type FillListSummary, type ListColumn, type ListField } from '../api';
import { formatEuro, formatUntil } from '../format';
import brand from '../generated/brand';
import { t, tc } from '../i18n';
import { longBirthday } from '../lists';
import { goBack, navigate } from '../router';
import { Empty, ErrorBox, Loading, useAsync, RowOpen } from '../ui';
import { sources } from '../viewData';

const sec = brand.labels.sections;

type Toast = (msg: string) => void;
type FillRow = FillList['rows'][number];

/**
 * Intern → Listen (Issue #572): Listen zum Ausfüllen, die für die Person freigegeben sind. #/listen zeigt die Übersicht,
 * #/listen/<id> eine Liste. Was jemand sieht und ändern darf, entscheidet der Server (eigene Zeile, übernommene freie
 * Zeile, mit edit_list_rows alle); die App zeigt nur Eingabefelder, wo der Server „editable“ meldet.
 */
export default function Listen({ path, onToast }: { path: string[]; onToast: Toast }) {
  if (/^\d+$/.test(path[0] ?? '')) return <FillListView key={path[0]} id={Number(path[0])} onToast={onToast} />;
  return <FillOverview />;
}

/** Zahl für die Kachel „Listen“ neu bestimmen (wie /config listsToFill): sichtbare Listen und offene darunter. */
function applyCounts(lists: FillListSummary[]) {
  applyListsToFill(lists.length, lists.filter((l) => l.open).length);
}

function FillOverview() {
  const { data, error, loading, reload } = useAsync(sources.fillLists.load, sources.fillLists.deps, sources.fillLists.key);
  useEffect(() => {
    if (data) applyCounts(data);
  }, [data]);
  if (loading && !data) return <Loading />;
  if (error && !data) return <ErrorBox message={error} onRetry={reload} />;
  const lists = data ?? [];
  if (lists.length === 0) return <Empty>{t('Gerade gibt es keine Listen zum Ausfüllen.')}</Empty>;
  return (
    <ul className="card-list">
      {lists.map((l) => (
        <li key={l.id} className="card row clickable" onClick={() => navigate(`listen/${l.id}`)}>
          <div className="row-main">
            <div className="row-title">
              <RowOpen>{l.title}</RowOpen> <StateBadge list={l} />
            </div>
            {(l.subtitle || l.fill_until) && (
              <div className="row-sub">
                {[l.subtitle, l.fill_until ? t('bis {when}', { when: formatUntil(l.fill_until) }) : null].filter(Boolean).join(' · ')}
              </div>
            )}
          </div>
        </li>
      ))}
    </ul>
  );
}

/** Stand für die Person: noch offen, ausgefüllt oder geschlossen (Ausfüllschluss vorbei). */
function StateBadge({ list }: { list: FillListSummary }) {
  if (list.open) return <span className="badge badge-open">{t('offen')}</span>;
  if (list.filled) return <span className="badge badge-paid">{t('eingetragen')}</span>;
  if (list.closed) return <span className="badge badge-no-access">{t('geschlossen')}</span>;
  return null;
}

/** Datenspalten, die neben dem Namen stehen (Nr. und Namen zeigt die Zeile ohnehin). */
const NAME_FIELDS = new Set<ListField | null>(['nr', 'name', 'first_name', 'last_name']);

const FIELD_LABELS: Partial<Record<ListField, string>> = {
  role: t('Rolle'),
  rank: brand.labels.rank,
  titles: sec.titles,
  birthday: t('Geburtstag'),
  address: t('Adresse'),
  street: t('Straße und Nr.'),
  postal_code: t('PLZ'),
  city: tc('Adresse', 'Ort'),
  country: t('Land'),
  phone: t('Handynummer'),
  email: t('E-Mail'),
  points: sec.points,
  penalties: t('{penalties} (offen)', { penalties: sec.penalties }),
};

const colLabel = (c: ListColumn): string => (c.label.trim() !== '' ? c.label : c.field ? (FIELD_LABELS[c.field] ?? '') : '');

/** Wert einer Datenspalte in einer Mitgliedszeile als Text (wie in der Liste der Verwaltung). */
function fieldText(c: ListColumn, r: FillRow): string {
  if (r.kind !== 'member' || r.deleted || !c.field || c.available === false) return '';
  const v: unknown = (r.values as Record<string, unknown>)[c.field];
  if (c.field === 'birthday')
    return typeof v === 'object' && v !== null && 'day' in v ? longBirthday(v as { day: number; month: number; year: number | null }) : '';
  if (c.field === 'penalties' && typeof v === 'number') return formatEuro(v);
  if (Array.isArray(v)) return v.join(', ');
  return typeof v === 'number' ? String(v) : typeof v === 'string' ? v : '';
}

/** Name einer Zeile: das Mitglied, sonst der Name der freien Zeile und wer sie übernommen hat. */
function rowName(r: FillRow): string {
  if (r.kind === 'member') return r.deleted ? t('(Konto gelöscht)') : r.name;
  const name = r.name.trim();
  if (r.owner_name && name && name !== r.owner_name) return `${name} – ${r.owner_name}`;
  return r.owner_name || name || t('Freie Zeile');
}

function FillListView({ id, onToast }: { id: number; onToast: Toast }) {
  const s = sources.fillList(id);
  const { data, error, loading, reload, setData } = useAsync(s.load, s.deps, s.key);
  const [busy, setBusy] = useState<string | null>(null);
  const [formError, setFormError] = useState<string | null>(null);

  if (loading && !data) return <Loading shape="form" />;
  if (error && !data) return <ErrorBox message={error} onRetry={reload} />;
  const list = data!;
  const inputs = list.columns.filter((c) => c.kind === 'blank' && c.input && c.key);
  const fields = list.columns.filter((c) => c.kind === 'field' && !NAME_FIELDS.has(c.field) && c.available !== false);
  const own = list.rows.filter((r) => r.own);
  // Freie Zeilen zum Übernehmen (keine eigene Zeile): leer, frei und änderbar
  const takeable = list.can_claim ? list.rows.filter((r) => r.kind === 'free' && !r.own && !r.owner_id && r.editable) : [];
  const others = list.rows.filter((r) => !r.own && !takeable.includes(r));

  /** Eine Zelle speichern; die Antwort ist die ganze Liste (z. B. ist eine freie Zeile danach übernommen). */
  async function save(row: string, column: string, value: string) {
    setBusy(`${row}|${column}`);
    setFormError(null);
    try {
      const next = await api.setListCell(list.id, row, column, value, list.can_claim);
      setData(next);
      onToast(t('Gespeichert'));
      // Zahl an der Kachel „Listen“: die Übersicht neu laden
      api.fillLists().then(applyCounts, () => {});
    } catch (e) {
      setFormError((e as Error).message);
    } finally {
      setBusy(null);
    }
  }

  const rowCard = (r: FillRow, highlight: boolean) => (
    <li key={r.key} className={`card fill-row${highlight ? ' fill-row-own' : ''}`}>
      <div className="row-title">{rowName(r)}</div>
      {fields.length > 0 && (
        <div className="row-sub">
          {fields
            .map((c) => [colLabel(c), fieldText(c, r)])
            .filter(([, v]) => v !== '')
            .map(([l, v]) => `${l}: ${v}`)
            .join(' · ')}
        </div>
      )}
      <div className="fill-cells">
        {inputs.map((c) => (
          <FillCell
            key={c.key}
            column={c}
            value={r.cells?.[c.key as string] ?? ''}
            editable={r.editable}
            busy={busy === `${r.key}|${c.key}`}
            onSave={(v) => save(r.key as string, c.key as string, v)}
          />
        ))}
      </div>
    </li>
  );

  return (
    <div className="stack">
      <button className="btn btn-link back" onClick={() => goBack('listen')}>
        ‹ {t('Alle {lists}', { lists: sec.lists })}
      </button>
      <header>
        <h2>{list.title}</h2>
        {list.subtitle && <p className="muted">{list.subtitle}</p>}
        {list.fill_until && (
          <p className={list.closed ? 'form-error' : 'muted small'}>
            {list.closed
              ? t('Ausfüllschluss war {when}. Eintragen geht nicht mehr.', { when: formatUntil(list.fill_until) })
              : t('Bitte bis {when} eintragen.', { when: formatUntil(list.fill_until) })}
          </p>
        )}
        {!list.shared && (
          <p className="muted small">
            {t('Diese Liste ist nicht zum Ausfüllen freigegeben; du siehst sie, weil du alle Zeilen ändern darfst.')}
          </p>
        )}
      </header>
      {formError && (
        <p className="form-error" role="alert">
          {formError}
        </p>
      )}
      {inputs.length === 0 && <Empty>{t('Diese Liste hat keine Spalten zum Eintragen.')}</Empty>}

      {own.length > 0 && (
        <section>
          <h3>{t('Deine Zeile')}</h3>
          <ul className="card-list">{own.map((r) => rowCard(r, true))}</ul>
        </section>
      )}
      {takeable.length > 0 && (
        <section>
          <h3>{t('Freie Zeilen')}</h3>
          <p className="muted small">
            {t(
              'Du hast keine eigene Zeile in dieser Liste. Trag dich in eine freie Zeile ein; sie gehört dann dir, bis du sie wieder leerst.',
            )}
          </p>
          <ul className="card-list">{takeable.map((r) => rowCard(r, false))}</ul>
        </section>
      )}
      {others.length > 0 && (
        <section>
          <h3>{own.length > 0 || takeable.length > 0 ? t('Alle anderen') : t('Zeilen')}</h3>
          <ul className="card-list">{others.map((r) => rowCard(r, false))}</ul>
        </section>
      )}
    </div>
  );
}

/**
 * Ein Feld zum Eintragen: Haken und Auswahl speichern sofort, Text und Zahl beim Verlassen des Felds (oder mit Enter).
 * Ohne Recht zum Ändern nur der Wert.
 */
function FillCell({
  column,
  value,
  editable,
  busy,
  onSave,
}: {
  column: ListColumn;
  value: string;
  editable: boolean;
  busy: boolean;
  onSave: (value: string) => void;
}) {
  const [text, setText] = useState(value);
  useEffect(() => setText(value), [value]);
  // Haken und Auswahl zeigen die Wahl sofort, solange gespeichert wird; danach (auch nach einem Fehler) den Stand vom Server
  const [picked, setPicked] = useState<string | null>(null);
  useEffect(() => {
    if (!busy) setPicked(null);
  }, [busy]);
  const current = picked ?? value;
  const pick = (v: string) => {
    setPicked(v);
    onSave(v);
  };
  const label = colLabel(column);
  if (!editable) {
    const shown = column.input === 'check' ? (value === '1' ? '✓' : '–') : value || '–';
    return (
      <div className="fill-cell">
        <span className="muted small">{label}</span> <span>{shown}</span>
      </div>
    );
  }
  if (column.input === 'check')
    return (
      <label className="toggle fill-cell">
        <input type="checkbox" checked={current === '1'} disabled={busy} onChange={(e) => pick(e.target.checked ? '1' : '')} />
        <span>{label}</span>
      </label>
    );
  if (column.input === 'choice')
    return (
      <label className="field fill-cell">
        <span>{label}</span>
        <select value={current} disabled={busy} onChange={(e) => pick(e.target.value)}>
          <option value="">{t('– nichts gewählt –')}</option>
          {/* Ein Wert, den es als Möglichkeit nicht mehr gibt, bleibt sichtbar, bis jemand etwas anderes wählt */}
          {current !== '' && !(column.choices ?? []).includes(current) && <option value={current}>{current}</option>}
          {(column.choices ?? []).map((o) => (
            <option key={o} value={o}>
              {o}
            </option>
          ))}
        </select>
      </label>
    );
  const commit = () => {
    if (text.trim() !== value) onSave(text.trim());
  };
  return (
    <label className="field fill-cell">
      <span>{label}</span>
      <input
        type="text"
        inputMode={column.input === 'number' ? 'decimal' : undefined}
        maxLength={200}
        value={text}
        disabled={busy}
        onChange={(e) => setText(e.target.value)}
        onBlur={commit}
        onKeyDown={(e) => {
          if (e.key === 'Enter') {
            e.preventDefault();
            commit();
          }
        }}
      />
    </label>
  );
}
