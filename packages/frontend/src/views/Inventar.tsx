import { useEffect, useMemo, useState, type FormEvent } from 'react';
import {
  api,
  can,
  type InventoryInput,
  type InventoryIssue,
  type InventoryItem,
  type InventoryLogEntry,
  type InventoryMaterial,
  type InventoryReservation,
} from '../api';
import brand from '../generated/brand';
import { formatDate, formatShortTime } from '../format';
import { goBack, navigate, useEntryState } from '../router';
import { Empty, ErrorBox, Loading, useAsync } from '../ui';
import { sources } from '../viewData';
import { promptAsk } from '../ask';
import { IconButton } from '../icons';
import { t } from '../i18n';
import { asText, formatQuantity, todayIso } from './inventoryFormat';
import { GroupReservations, openByMaterial, ReservationForm, ReservationsPage } from './Vormerkungen';

// Inventar (Issue #6): Liste nach Material gruppiert (Summe über alle Orte, je Einheit), aufklappbar zu den Einträgen je
// Ort; anlegen, ändern, −/+, umlagern, löschen; Verlauf je Eintrag und gesamt. Sehen mit view_inventory, alles zum
// Ändern nur mit manage_inventory. Ausrüstung (Issue #575): je Eintrag an ein Mitglied ausgeben, in der Gruppe sieht man,
// wer was hat, und nimmt es zurück. Materialliste: Jede Gruppe ist ein Material (feste ID); Bezeichnung, Einheit und
// Kategorie ändert man am Material für alle Orte („Material bearbeiten“), ein weiterer Ort kommt mit „Ort hinzufügen“ dazu.

const sec = brand.labels.sections;

export { formatQuantity };

const key = (s: string | null) => (s ?? '').trim().toLocaleLowerCase('de-DE');

export interface InventoryGroup {
  key: string;
  /** Material der Materialliste; null nur bei Daten ohne Zuordnung */
  materialId: number | null;
  title: string;
  unit: string | null;
  category: string | null;
  items: InventoryItem[];
  /** Summen je Einheit (Einheiten ohne Unterschied in Groß- und Kleinschreibung), in der Reihenfolge des ersten Auftretens */
  sums: { unit: string | null; quantity: number }[];
  /** Ausgegebene Ausrüstung dieses Materials (Issue #575) und ihre Summen je Einheit */
  issues: InventoryIssue[];
  issued: { unit: string | null; quantity: number }[];
}

/** Menge zu den Summen je Einheit addieren (in Tausendsteln: keine Rundungsfehler wie 0,1 + 0,2). */
function addSum(sums: { unit: string | null; quantity: number }[], unit: string | null, quantity: number) {
  const sum = sums.find((s) => key(s.unit) === key(unit));
  if (sum) sum.quantity = (Math.round(sum.quantity * 1000) + Math.round(quantity * 1000)) / 1000;
  else sums.push({ unit, quantity });
}

/** Schlüssel der Gruppe: das Material, ohne Zuordnung die Bezeichnung (ohne Unterschied in Groß- und Kleinschreibung). */
export const groupKey = (materialId: number | null | undefined, title: string) =>
  materialId != null ? `m${materialId}` : `t${key(title)}`;

/**
 * Gruppiert nach Material (Materialliste); auch Materialien ohne Eintrag an einem Ort erscheinen (zum Löschen oder für
 * einen neuen Ort). Ausgegebene Ausrüstung kommt zur Gruppe ihres Materials (auch, wenn es im Lager nichts mehr gibt).
 * Verschiedene Einheiten werden nicht addiert.
 */
export function groupInventory(
  items: InventoryItem[],
  issues: InventoryIssue[] = [],
  materials: InventoryMaterial[] = [],
): InventoryGroup[] {
  const groups = new Map<string, InventoryGroup>();
  const group = (materialId: number | null, title: string, unit: string | null, category: string | null) => {
    const k = groupKey(materialId, title);
    let g = groups.get(k);
    if (!g) {
      g = { key: k, materialId, title: title.trim(), unit, category, items: [], sums: [], issues: [], issued: [] };
      groups.set(k, g);
    }
    return g;
  };
  for (const m of materials) group(m.id, m.title, m.unit, m.category);
  for (const item of items) {
    const g = group(item.material_id, item.title, item.unit, item.category);
    g.items.push(item);
    addSum(g.sums, item.unit, item.quantity);
  }
  for (const issue of issues) {
    const g = group(issue.material_id, issue.title, issue.unit, issue.category);
    g.issues.push(issue);
    addSum(g.issued, issue.unit, issue.quantity);
  }
  const list = [...groups.values()];
  list.sort((a, b) => a.title.localeCompare(b.title, 'de'));
  for (const g of list) g.items.sort((a, b) => a.location.localeCompare(b.location, 'de'));
  return list;
}

export const sumText = (g: InventoryGroup) =>
  g.sums.length === 0 ? formatQuantity(0, g.unit) : g.sums.map((s) => formatQuantity(s.quantity, s.unit)).join(' · ');

/** Summe in der Kopfzeile: mit Ausgegebenem „3 im Lager · 12 ausgegeben“, sonst nur die Summe. */
export function groupSumText(g: InventoryGroup): string {
  if (g.issues.length === 0) return sumText(g);
  const issued = g.issued.map((s) => formatQuantity(s.quantity, s.unit)).join(' · ');
  if (g.items.length === 0) return t('{issued} ausgegeben', { issued });
  return t('{stock} im Lager · {issued} ausgegeben', { stock: sumText(g), issued });
}

/** Vorschläge ohne Dubletten in anderer Schreibweise. */
function distinct(values: (string | null)[]): string[] {
  const seen = new Map<string, string>();
  for (const v of values) if (v && !seen.has(key(v))) seen.set(key(v), v);
  return [...seen.values()].sort((a, b) => a.localeCompare(b, 'de'));
}

const LOCATIONS = 'inventory-locations';
const MATERIALS = 'inventory-materials';
const UNITS = 'inventory-units';
const CATEGORIES = 'inventory-categories';

export default function Inventar({ path, onToast }: { path: string[]; onToast: (msg: string) => void }) {
  if (path[0] === 'verlauf') {
    const id = /^\d+$/.test(path[1] ?? '') ? Number(path[1]) : undefined;
    return <History key={id ?? 'alle'} itemId={id} />;
  }
  if (path[0] === 'vormerkungen') return <ReservationsPage onToast={onToast} />;
  return <InventoryList onToast={onToast} />;
}

function InventoryList({ onToast }: { onToast: (msg: string) => void }) {
  const list = useAsync(sources.inventory.load, sources.inventory.deps, sources.inventory.key);
  const locations = useAsync(sources.inventoryLocations.load, sources.inventoryLocations.deps, sources.inventoryLocations.key);
  const issues = useAsync(sources.inventoryIssues.load, sources.inventoryIssues.deps, sources.inventoryIssues.key);
  const materials = useAsync(sources.inventoryMaterials.load, sources.inventoryMaterials.deps, sources.inventoryMaterials.key);
  const reservations = useAsync(sources.inventoryReservations.load, sources.inventoryReservations.deps, sources.inventoryReservations.key);
  // Suche und aufgeklappte Gruppen: beim Zurückkommen (z. B. aus dem Verlauf) wie verlassen
  const [query, setQuery] = useEntryState('inventory-query', '');
  const [creating, setCreating] = useState(false);
  const [open, setOpen] = useEntryState<Set<string>>('inventory-open', () => new Set());
  const editable = can('manage_inventory');

  const items = useMemo(() => list.data ?? [], [list.data]);
  const groups = useMemo(() => groupInventory(items, issues.data ?? [], materials.data ?? []), [items, issues.data, materials.data]);
  const reserved = useMemo(() => openByMaterial(reservations.data), [reservations.data]);
  const shown = useMemo(() => {
    const q = key(query);
    if (!q) return groups;
    return groups.filter(
      (g) =>
        key(g.title).includes(q) ||
        g.items.some((i) => [i.title, i.location, i.category, i.note].some((v) => key(v).includes(q))) ||
        g.issues.some((i) => [i.name, i.note].some((v) => key(v).includes(q))) ||
        (g.materialId !== null && (reserved.get(g.materialId) ?? []).some((r) => [r.name, r.note].some((v) => key(v).includes(q)))),
    );
  }, [groups, query, reserved]);

  const reload = () => {
    list.reload();
    locations.reload();
    issues.reload();
    materials.reload();
    reservations.reload();
  };
  const toggle = (k: string) =>
    setOpen((prev) => {
      const next = new Set(prev);
      if (next.has(k)) next.delete(k);
      else next.add(k);
      return next;
    });

  return (
    <div className="inventory-page">
      <datalist id={LOCATIONS}>
        {(locations.data ?? distinct(items.map((i) => i.location))).map((l) => (
          <option key={l} value={l} />
        ))}
      </datalist>
      <datalist id={UNITS}>
        {distinct([t('Stück'), ...items.map((i) => i.unit)]).map((u) => (
          <option key={u} value={u} />
        ))}
      </datalist>
      <datalist id={MATERIALS}>
        {distinct((materials.data ?? []).map((m) => m.title)).map((m) => (
          <option key={m} value={m} />
        ))}
      </datalist>
      <datalist id={CATEGORIES}>
        {distinct(items.map((i) => i.category)).map((c) => (
          <option key={c} value={c} />
        ))}
      </datalist>

      <div className="button-row">
        {editable && (
          <button className="btn inventory-add" onClick={() => setCreating((c) => !c)} aria-expanded={creating}>
            {t('+ Eintrag anlegen')}
          </button>
        )}
        <button className="btn btn-secondary inventory-reservations-all" onClick={() => navigate('inventar/vormerkungen')}>
          {t('Vormerkungen')}
        </button>
        <button className="btn btn-secondary inventory-history-all" onClick={() => navigate('inventar/verlauf')}>
          {t('Gesamter Verlauf')}
        </button>
      </div>

      {creating && (
        <ItemForm
          heading={t('Neuer Eintrag')}
          submitLabel={t('Anlegen')}
          materials={materials.data ?? []}
          onCancel={() => setCreating(false)}
          onSubmit={async (data) => {
            const item = await api.createInventory(data);
            setCreating(false);
            setOpen((prev) => new Set(prev).add(groupKey(item.material_id, item.title)));
            onToast(t('Eintrag angelegt'));
            reload();
          }}
        />
      )}

      <input
        className="search"
        type="search"
        placeholder={t('{inventory} durchsuchen …', { inventory: sec.inventory })}
        value={query}
        onChange={(e) => setQuery(e.target.value)}
        aria-label={t('{inventory} durchsuchen', { inventory: sec.inventory })}
      />

      {list.loading && !list.data ? (
        <Loading />
      ) : list.error && !list.data ? (
        <ErrorBox message={list.error} onRetry={list.reload} />
      ) : groups.length === 0 ? (
        <Empty>{t('Noch keine Einträge. Lege den ersten mit „+ Eintrag anlegen“ an.')}</Empty>
      ) : shown.length === 0 ? (
        <Empty>{t('Nichts gefunden.')}</Empty>
      ) : (
        <ul className="card-list inventory-groups">
          {shown.map((g) => {
            const expanded = open.has(g.key) || key(query) !== '';
            const groupReserved = g.materialId === null ? [] : (reserved.get(g.materialId) ?? []);
            return (
              <li key={g.key} className="card inventory-group">
                <button className="inventory-group-head" aria-expanded={expanded} onClick={() => toggle(g.key)}>
                  <span className="inventory-group-arrow" aria-hidden="true">
                    ›
                  </span>
                  <span className="inventory-group-main">
                    <span className="inventory-group-title">{g.title}</span>
                    <span className="inventory-group-places">
                      {g.items.length === 0
                        ? g.issues.length > 0
                          ? t('nur ausgegeben')
                          : t('kein Bestand')
                        : g.items.length === 1
                          ? g.items[0].location
                          : t('an {count} Orten', { count: g.items.length })}
                      {groupReserved.length > 0 && ` · ${t('{count} vorgemerkt', { count: groupReserved.length })}`}
                    </span>
                  </span>
                  <span className="inventory-sum">{groupSumText(g)}</span>
                </button>
                {expanded && editable && g.materialId !== null && <GroupActions group={g} onToast={onToast} onChanged={reload} />}
                {expanded && (
                  <ul className="inventory-entries">
                    {g.items.map((item) => (
                      <Entry
                        key={`${item.id}-${item.updated_at}`}
                        item={item}
                        reserved={groupReserved}
                        onToast={onToast}
                        onChanged={reload}
                      />
                    ))}
                  </ul>
                )}
                {expanded && groupReserved.length > 0 && (
                  <GroupReservations reservations={groupReserved} items={g.items} onToast={onToast} onChanged={reload} />
                )}
                {expanded && g.issues.length > 0 && <Issued issues={g.issues} onToast={onToast} onChanged={reload} />}
              </li>
            );
          })}
        </ul>
      )}
    </div>
  );
}

type Mode = 'view' | 'edit' | 'move' | 'issue';

function Entry({
  item,
  reserved = [],
  onToast,
  onChanged,
}: {
  item: InventoryItem;
  /** Offene Vormerkungen dieses Materials (für die Warnung beim Ausgeben) */
  reserved?: InventoryReservation[];
  onToast: (msg: string) => void;
  onChanged: () => void;
}) {
  const editable = can('manage_inventory');
  const [mode, setMode] = useState<Mode>('view');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function run(action: () => Promise<unknown>, message: string) {
    setBusy(true);
    setError(null);
    try {
      await action();
      onToast(message);
      setMode('view');
      onChanged();
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  async function remove() {
    const reason = await promptAsk(
      t('„{title}“ in {location} löschen? Grund (optional):', { title: item.title, location: item.location }),
      '',
    );
    if (reason === null) return;
    void run(() => api.deleteInventory(item.id, reason), t('Eintrag gelöscht'));
  }

  return (
    <li className="inventory-entry" data-location={item.location}>
      <div className="inventory-entry-head">
        <div className="inventory-entry-main">
          <div className="inventory-location">{item.location}</div>
          {(item.category || item.note) && (
            <div className="muted small inventory-entry-meta">{[item.category, item.note].filter(Boolean).join(' · ')}</div>
          )}
        </div>
        <div className="inventory-qty">
          {editable && (
            <button
              className="btn btn-secondary btn-small inventory-minus"
              aria-label={t('{title} in {location}: eins weniger', { title: item.title, location: item.location })}
              disabled={busy || item.quantity < 1}
              onClick={() => run(() => api.updateInventory(item.id, { adjust: -1 }), t('Menge geändert'))}
            >
              −
            </button>
          )}
          <span className="inventory-qty-value">{formatQuantity(item.quantity, item.unit)}</span>
          {editable && (
            <button
              className="btn btn-secondary btn-small inventory-plus"
              aria-label={t('{title} in {location}: eins mehr', { title: item.title, location: item.location })}
              disabled={busy}
              onClick={() => run(() => api.updateInventory(item.id, { adjust: 1 }), t('Menge geändert'))}
            >
              +
            </button>
          )}
        </div>
      </div>
      {error && <p className="form-error small">{error}</p>}
      {mode === 'view' && (
        <div className="row-actions inventory-actions">
          {editable && (
            <button className="btn btn-secondary btn-small" disabled={busy} onClick={() => setMode('move')}>
              {t('Umlagern')}
            </button>
          )}
          {editable && (
            <button
              className="btn btn-secondary btn-small inventory-issue"
              disabled={busy || item.quantity <= 0}
              onClick={() => setMode('issue')}
            >
              {t('Ausgeben')}
            </button>
          )}
          {editable && <IconButton icon="edit" label={t('Bearbeiten')} disabled={busy} onClick={() => setMode('edit')} />}
          <IconButton icon="history" label={t('Verlauf')} onClick={() => navigate(`inventar/verlauf/${item.id}`)} />
          {editable && <IconButton icon="delete" label={t('Löschen')} variant="danger" disabled={busy} onClick={remove} />}
        </div>
      )}
      {mode === 'edit' && (
        <ItemForm
          heading={t('Eintrag bearbeiten')}
          submitLabel={t('Speichern')}
          item={item}
          onCancel={() => setMode('view')}
          onSubmit={(data) => run(() => api.updateInventory(item.id, data), t('Eintrag gespeichert'))}
        />
      )}
      {mode === 'move' && (
        <MoveForm
          item={item}
          onCancel={() => setMode('view')}
          onSubmit={(data) => run(() => api.moveInventory(item.id, data), t('Umgelagert'))}
        />
      )}
      {mode === 'issue' && (
        <IssueForm
          item={item}
          reserved={reserved}
          onCancel={() => setMode('view')}
          onSubmit={(data) => run(() => api.issueInventory(item.id, data), t('Ausgegeben'))}
        />
      )}
    </li>
  );
}

/**
 * Eintrag anlegen oder ändern. Bezeichnung, Einheit und Kategorie gehören zum Material: nur beim Anlegen ohne festes
 * Material einzugeben (passt Bezeichnung und Einheit zu einem vorhandenen Material, kommt der Eintrag dazu); beim Ändern
 * und bei „Ort hinzufügen“ (material) bleiben sie, wie sie sind.
 */
function ItemForm({
  heading,
  submitLabel,
  item,
  material,
  materials = [],
  onSubmit,
  onCancel,
}: {
  heading: string;
  submitLabel: string;
  item?: InventoryItem;
  material?: { id: number; title: string; unit: string | null };
  materials?: InventoryMaterial[];
  onSubmit: (data: InventoryInput) => Promise<unknown>;
  onCancel: () => void;
}) {
  const fixed = item !== undefined || material !== undefined;
  const [title, setTitle] = useState(item?.title ?? '');
  const [quantity, setQuantity] = useState(item ? asText(item.quantity) : '');
  const [unit, setUnit] = useState(item?.unit ?? '');
  const [location, setLocation] = useState(item?.location ?? '');
  const [category, setCategory] = useState(item?.category ?? '');
  const [note, setNote] = useState(item?.note ?? '');
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // Vorhandenes Material mit dieser Bezeichnung und Einheit (dann kommt der Eintrag dazu)
  const known = fixed ? undefined : materials.find((m) => key(m.title) === key(title) && key(m.unit) === key(unit));

  async function submit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    if (!fixed && title.trim() === '') return setError(t('Bitte eine Bezeichnung eingeben.'));
    if (location.trim() === '') return setError(t('Bitte einen Ort eingeben.'));
    setBusy(true);
    try {
      const amount = quantity.trim() === '' ? 0 : quantity;
      if (item) await onSubmit({ quantity: amount, location, note, reason });
      else if (material) await onSubmit({ material_id: material.id, quantity: amount, location, note, reason });
      else await onSubmit({ title, quantity: amount, unit, location, category, note, reason });
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="form card inventory-form" onSubmit={submit}>
      <h3>{heading}</h3>
      {!fixed && (
        <label className="field">
          <span>{t('Bezeichnung')}</span>
          <input type="text" maxLength={100} list={MATERIALS} value={title} onChange={(e) => setTitle(e.target.value)} required />
        </label>
      )}
      {!fixed && known && (
        <p className="muted small inventory-known">
          {t('„{title}“ gibt es schon: Der Eintrag kommt als weiterer Ort dazu, mit der Kategorie des Materials.', { title: known.title })}
        </p>
      )}
      <div className="field-row">
        <label className="field">
          <span>{material ? t('Menge ({unit})', { unit: material.unit ?? t('Stück') }) : t('Menge')}</span>
          <input type="text" inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} placeholder="0" />
        </label>
        {!fixed && (
          <label className="field">
            <span>{t('Einheit')}</span>
            <input
              type="text"
              maxLength={20}
              list={UNITS}
              value={unit}
              onChange={(e) => setUnit(e.target.value)}
              placeholder={t('z. B. Stück')}
            />
          </label>
        )}
      </div>
      <label className="field">
        <span>{t('Ort')}</span>
        <input type="text" maxLength={100} list={LOCATIONS} value={location} onChange={(e) => setLocation(e.target.value)} required />
      </label>
      {!fixed && !known && (
        <label className="field">
          <span>{t('Kategorie (optional)')}</span>
          <input type="text" maxLength={100} list={CATEGORIES} value={category} onChange={(e) => setCategory(e.target.value)} />
        </label>
      )}
      <label className="field">
        <span>{t('Notiz (optional)')}</span>
        <textarea rows={2} maxLength={1000} value={note} onChange={(e) => setNote(e.target.value)} />
      </label>
      <label className="field">
        <span>{t('Grund (optional, steht im Verlauf)')}</span>
        <input type="text" maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} />
      </label>
      {error && <p className="form-error small">{error}</p>}
      <div className="button-row">
        <button className="btn" type="submit" disabled={busy}>
          {busy ? t('Speichert …') : submitLabel}
        </button>
        <button className="btn btn-secondary" type="button" disabled={busy} onClick={onCancel}>
          {t('Abbrechen')}
        </button>
      </div>
    </form>
  );
}

function MoveForm({
  item,
  onSubmit,
  onCancel,
}: {
  item: InventoryItem;
  onSubmit: (data: { quantity: string; location: string; reason: string }) => Promise<unknown>;
  onCancel: () => void;
}) {
  const [quantity, setQuantity] = useState(asText(item.quantity));
  const [location, setLocation] = useState('');
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    try {
      await onSubmit({ quantity, location, reason });
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="form card inventory-form inventory-move" onSubmit={submit}>
      <h3>{t('Umlagern')}</h3>
      <p className="muted small">
        {t('Vorhanden in {location}: {quantity}. Gibt es am Zielort schon „{title}“ mit derselben Einheit, kommt die Menge dazu.', {
          location: item.location,
          quantity: formatQuantity(item.quantity, item.unit),
          title: item.title,
        })}
      </p>
      <div className="field-row">
        <label className="field">
          <span>{t('Menge')}</span>
          <input type="text" inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} required />
        </label>
        <label className="field">
          <span>{t('Zielort')}</span>
          <input type="text" maxLength={100} list={LOCATIONS} value={location} onChange={(e) => setLocation(e.target.value)} required />
        </label>
      </div>
      <label className="field">
        <span>{t('Grund (optional)')}</span>
        <input type="text" maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} />
      </label>
      <div className="button-row">
        <button className="btn" type="submit" disabled={busy || location.trim() === ''}>
          {busy ? t('Lagert um …') : t('Umlagern')}
        </button>
        <button className="btn btn-secondary" type="button" disabled={busy} onClick={onCancel}>
          {t('Abbrechen')}
        </button>
      </div>
    </form>
  );
}

/** Material bearbeiten, weiteren Ort hinzufügen, leeres Material löschen (für alle, die das Inventar pflegen). */
function GroupActions({ group, onToast, onChanged }: { group: InventoryGroup; onToast: (msg: string) => void; onChanged: () => void }) {
  const [mode, setMode] = useState<'view' | 'edit' | 'add' | 'reserve'>('view');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const materialId = group.materialId as number;
  const empty = group.issues.length === 0 && group.items.every((i) => i.quantity === 0);

  async function remove() {
    const reason = await promptAsk(t('Material „{title}“ löschen? Grund (optional):', { title: group.title }), '');
    if (reason === null) return;
    setBusy(true);
    setError(null);
    try {
      await api.deleteInventoryMaterial(materialId, reason);
      onToast(t('Material gelöscht'));
      onChanged();
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="inventory-material">
      {mode === 'view' && (
        <div className="row-actions inventory-actions">
          <button className="btn btn-secondary btn-small inventory-reserve" disabled={busy} onClick={() => setMode('reserve')}>
            {t('Vormerken')}
          </button>
          <button className="btn btn-secondary btn-small inventory-add-place" disabled={busy} onClick={() => setMode('add')}>
            {t('Ort hinzufügen')}
          </button>
          <button className="btn btn-secondary btn-small inventory-edit-material" disabled={busy} onClick={() => setMode('edit')}>
            {t('Material bearbeiten')}
          </button>
          {empty && <IconButton icon="delete" label={t('Material löschen')} variant="danger" disabled={busy} onClick={remove} />}
        </div>
      )}
      {error && <p className="form-error small">{error}</p>}
      {mode === 'add' && (
        <ItemForm
          heading={t('Ort hinzufügen')}
          submitLabel={t('Anlegen')}
          material={{ id: materialId, title: group.title, unit: group.unit }}
          onCancel={() => setMode('view')}
          onSubmit={async (data) => {
            await api.createInventory(data);
            setMode('view');
            onToast(t('Eintrag angelegt'));
            onChanged();
          }}
        />
      )}
      {mode === 'reserve' && (
        <ReservationForm
          material={{ id: materialId, title: group.title, unit: group.unit }}
          onCancel={() => setMode('view')}
          onSubmit={async (data) => {
            await api.createInventoryReservation({ material_id: materialId, ...data });
            setMode('view');
            onToast(t('Vorgemerkt'));
            onChanged();
          }}
        />
      )}
      {mode === 'edit' && (
        <MaterialForm
          group={group}
          onCancel={() => setMode('view')}
          onSubmit={async (data) => {
            await api.updateInventoryMaterial(materialId, data);
            setMode('view');
            onToast(t('Material gespeichert'));
            onChanged();
          }}
        />
      )}
    </div>
  );
}

/** Bezeichnung, Einheit und Kategorie eines Materials: gelten für alle Orte. */
function MaterialForm({
  group,
  onSubmit,
  onCancel,
}: {
  group: InventoryGroup;
  onSubmit: (data: { title: string; unit: string; category: string; reason: string }) => Promise<unknown>;
  onCancel: () => void;
}) {
  const [title, setTitle] = useState(group.title);
  const [unit, setUnit] = useState(group.unit ?? '');
  const [category, setCategory] = useState(group.category ?? '');
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    if (title.trim() === '') return setError(t('Bitte eine Bezeichnung eingeben.'));
    setBusy(true);
    try {
      await onSubmit({ title, unit, category, reason });
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="form card inventory-form inventory-material-form" onSubmit={submit}>
      <h3>{t('Material bearbeiten')}</h3>
      <p className="muted small">{t('Gilt für alle Orte, an denen es liegt, und für Ausgegebenes.')}</p>
      <label className="field">
        <span>{t('Bezeichnung')}</span>
        <input type="text" maxLength={100} value={title} onChange={(e) => setTitle(e.target.value)} required />
      </label>
      <div className="field-row">
        <label className="field">
          <span>{t('Einheit')}</span>
          <input
            type="text"
            maxLength={20}
            list={UNITS}
            value={unit}
            onChange={(e) => setUnit(e.target.value)}
            placeholder={t('z. B. Stück')}
          />
        </label>
        <label className="field">
          <span>{t('Kategorie (optional)')}</span>
          <input type="text" maxLength={100} list={CATEGORIES} value={category} onChange={(e) => setCategory(e.target.value)} />
        </label>
      </div>
      <label className="field">
        <span>{t('Grund (optional, steht im Verlauf)')}</span>
        <input type="text" maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} />
      </label>
      {error && <p className="form-error small">{error}</p>}
      <div className="button-row">
        <button className="btn" type="submit" disabled={busy}>
          {busy ? t('Speichert …') : t('Speichern')}
        </button>
        <button className="btn btn-secondary" type="button" disabled={busy} onClick={onCancel}>
          {t('Abbrechen')}
        </button>
      </div>
    </form>
  );
}

/** Ausgeben an ein Mitglied (Issue #575): Person, Menge, Datum (heute vorgeschlagen), Notiz wie „Größe 52“. */
function IssueForm({
  item,
  reserved = [],
  onSubmit,
  onCancel,
}: {
  item: InventoryItem;
  reserved?: InventoryReservation[];
  onSubmit: (data: { user_id: number; quantity: string; date: string; note: string; reason: string }) => Promise<unknown>;
  onCancel: () => void;
}) {
  const people = useAsync(() => api.inventoryRecipients(), [], 'inventory-recipients');
  // Vorgemerktes Material: was bis zur letzten Vormerkung frei ist. Ausgeben ohne Vormerkung wird nicht gesperrt, die
  // App warnt nur, wenn es danach für Vormerkungen nicht mehr reicht (Entscheidung 12.12.2026).
  const lastEnd = reserved.reduce((max, r) => (r.ends_on > max ? r.ends_on : max), '');
  const [free, setFree] = useState<number | null>(null);
  useEffect(() => {
    if (lastEnd === '' || item.material_id === null) return;
    const from = todayIso();
    const limit = new Date();
    limit.setDate(limit.getDate() + 365);
    const max = `${limit.getFullYear()}-${String(limit.getMonth() + 1).padStart(2, '0')}-${String(limit.getDate()).padStart(2, '0')}`;
    let current = true;
    api
      .inventoryAvailability(item.material_id, from, lastEnd < max ? lastEnd : max)
      .then((a) => current && setFree(a.free))
      .catch(() => current && setFree(null));
    return () => {
      current = false;
    };
  }, [item.material_id, lastEnd]);
  const [userId, setUserId] = useState('');
  const [quantity, setQuantity] = useState(item.quantity >= 1 ? '1' : asText(item.quantity));
  const [date, setDate] = useState(todayIso());
  const [note, setNote] = useState('');
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const amount = Number(quantity.trim().replace(/\./g, '').replace(',', '.'));
  const tooMuch = free !== null && Number.isFinite(amount) && amount > free;

  async function submit(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    try {
      await onSubmit({ user_id: Number(userId), quantity, date, note, reason });
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="form card inventory-form inventory-issue-form" onSubmit={submit}>
      <h3>{t('Ausgeben')}</h3>
      <p className="muted small">
        {t('Vorhanden in {location}: {quantity}. Was du ausgibst, geht von hier ab und steht bei der Person.', {
          location: item.location,
          quantity: formatQuantity(item.quantity, item.unit),
        })}
      </p>
      <label className="field">
        <span>{t('An')}</span>
        <select value={userId} onChange={(e) => setUserId(e.target.value)} required>
          <option value="">{people.loading ? t('Lädt …') : t('Mitglied wählen')}</option>
          {(people.data ?? []).map((p) => (
            <option key={p.id} value={p.id}>
              {p.name}
            </option>
          ))}
        </select>
      </label>
      {people.error && <p className="form-error small">{people.error}</p>}
      <div className="field-row">
        <label className="field">
          <span>{t('Menge')}</span>
          <input type="text" inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} required />
        </label>
        <label className="field">
          <span>{t('Ausgegeben am')}</span>
          <input type="date" value={date} max={todayIso()} onChange={(e) => setDate(e.target.value)} required />
        </label>
      </div>
      {tooMuch && (
        <p className="small rights-warning inventory-issue-warning" role="status">
          {t(
            'Achtung: „{title}“ ist vorgemerkt. Bis zur letzten Vormerkung sind nur {free} frei; gibst du mehr aus, reicht es für Vormerkungen nicht mehr. Ausgeben geht trotzdem.',
            { title: item.title, free: formatQuantity(free ?? 0, item.unit) },
          )}
        </p>
      )}
      <label className="field">
        <span>{t('Notiz (optional, z. B. Größe oder Nummer)')}</span>
        <input type="text" maxLength={1000} value={note} onChange={(e) => setNote(e.target.value)} />
      </label>
      <label className="field">
        <span>{t('Grund (optional)')}</span>
        <input type="text" maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} />
      </label>
      <div className="button-row">
        <button className="btn" type="submit" disabled={busy || userId === ''}>
          {busy ? t('Speichert …') : t('Ausgeben')}
        </button>
        <button className="btn btn-secondary" type="button" disabled={busy} onClick={onCancel}>
          {t('Abbrechen')}
        </button>
      </div>
    </form>
  );
}

/** Wer von diesem Material etwas hat (Issue #575), mit „Zurücknehmen“ für alle, die das Inventar pflegen. */
function Issued({ issues, onToast, onChanged }: { issues: InventoryIssue[]; onToast: (msg: string) => void; onChanged: () => void }) {
  return (
    <div className="inventory-issued">
      <h4 className="inventory-issued-title">{t('Ausgegeben an')}</h4>
      <ul className="inventory-entries">
        {issues.map((issue) => (
          <IssuedRow key={`${issue.id}-${issue.quantity}`} issue={issue} onToast={onToast} onChanged={onChanged} />
        ))}
      </ul>
    </div>
  );
}

function IssuedRow({ issue, onToast, onChanged }: { issue: InventoryIssue; onToast: (msg: string) => void; onChanged: () => void }) {
  const editable = can('manage_inventory');
  const [returning, setReturning] = useState(false);
  const [quantity, setQuantity] = useState(asText(issue.quantity));
  const [location, setLocation] = useState(issue.location);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await api.returnInventoryIssue(issue.id, { quantity, location, reason });
      onToast(t('Zurückgenommen'));
      setReturning(false);
      onChanged();
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <li className="inventory-entry inventory-issued-entry" data-name={issue.name}>
      <div className="inventory-entry-head">
        <div className="inventory-entry-main">
          <div className="inventory-location">{issue.deleted ? t('{name} (Konto gelöscht)', { name: issue.name }) : issue.name}</div>
          <div className="muted small inventory-entry-meta">
            {[
              t('seit {date}', { date: formatDate(issue.issued_on) }),
              issue.due_on ? t('zurück bis {date}', { date: formatDate(issue.due_on) }) : null,
              issue.note,
            ]
              .filter(Boolean)
              .join(' · ')}
            {issue.overdue && (
              <>
                {' '}
                <span className="badge badge-open">{t('überfällig')}</span>
              </>
            )}
          </div>
        </div>
        <div className="inventory-qty">
          <span className="inventory-qty-value">{formatQuantity(issue.quantity, issue.unit)}</span>
        </div>
      </div>
      {editable && !returning && (
        <div className="row-actions inventory-actions">
          <button className="btn btn-secondary btn-small inventory-return" onClick={() => setReturning(true)}>
            {t('Zurücknehmen')}
          </button>
        </div>
      )}
      {returning && (
        <form className="form card inventory-form inventory-return-form" onSubmit={submit}>
          <h3>{t('Zurücknehmen')}</h3>
          <div className="field-row">
            <label className="field">
              <span>{t('Menge')}</span>
              <input type="text" inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} required />
            </label>
            <label className="field">
              <span>{t('Zurück nach')}</span>
              <input type="text" maxLength={100} list={LOCATIONS} value={location} onChange={(e) => setLocation(e.target.value)} required />
            </label>
          </div>
          <label className="field">
            <span>{t('Grund (optional)')}</span>
            <input type="text" maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} />
          </label>
          {error && <p className="form-error small">{error}</p>}
          <div className="button-row">
            <button className="btn" type="submit" disabled={busy || location.trim() === ''}>
              {busy ? t('Speichert …') : t('Zurücknehmen')}
            </button>
            <button className="btn btn-secondary" type="button" disabled={busy} onClick={() => setReturning(false)}>
              {t('Abbrechen')}
            </button>
          </div>
        </form>
      )}
    </li>
  );
}

/* ------------------------------------------------------------------ */

const FIELD_LABELS: Record<string, string> = {
  title: t('Bezeichnung'),
  quantity: t('Menge'),
  unit: t('Einheit'),
  location: t('Ort'),
  category: t('Kategorie'),
  note: t('Notiz'),
};

/** Was ein Verlaufseintrag bedeutet, in Sätzen. */
export function describeLog(e: InventoryLogEntry): string[] {
  const q = (v: string | number | null | undefined) =>
    v === null || v === undefined || v === '' ? '–' : formatQuantity(Number(v), e.unit);
  const text = (v: string | number | null | undefined) => (v === null || v === undefined || v === '' ? '–' : String(v));
  const c = e.changes;
  switch (e.action) {
    case 'create':
      return [t('Angelegt mit {quantity} in {location}', { quantity: q(c.quantity?.new), location: text(c.location?.new ?? e.location) })];
    case 'delete':
      return [t('Gelöscht (zuletzt {quantity})', { quantity: q(c.quantity?.old) })];
    case 'move': {
      const m = c.move;
      const lines = m
        ? [t('Umgelagert: {quantity} von {from} nach {to}', { quantity: q(m.quantity), from: m.from, to: m.to })]
        : [t('Umgelagert')];
      if (c.quantity) {
        lines.push(
          c.quantity.old === null
            ? t('Neu angelegt in {location} mit {quantity}', { location: e.location, quantity: q(c.quantity.new) })
            : t('Menge hier: {old} → {new}', { old: q(c.quantity.old), new: q(c.quantity.new) }),
        );
      }
      if (m?.source_removed && e.item_id === m.source_id) lines.push(t('Eintrag in {location} entfällt', { location: m.from }));
      return lines;
    }
    case 'issue': {
      const i = c.issue;
      const lines = i ? [t('{quantity} ausgegeben an {name}', { quantity: q(i.quantity), name: i.name })] : [t('Ausgegeben')];
      if (i?.note) lines.push(t('Notiz: {note}', { note: i.note }));
      if (c.quantity) lines.push(t('Menge hier: {old} → {new}', { old: q(c.quantity.old), new: q(c.quantity.new) }));
      return lines;
    }
    case 'return': {
      const r = c.return;
      const lines = r ? [t('{quantity} zurückgenommen von {name}', { quantity: q(r.quantity), name: r.name })] : [t('Zurückgenommen')];
      if (c.quantity) {
        lines.push(
          c.quantity.old === null
            ? t('Neu angelegt in {location} mit {quantity}', { location: e.location, quantity: q(c.quantity.new) })
            : t('Menge hier: {old} → {new}', { old: q(c.quantity.old), new: q(c.quantity.new) }),
        );
      }
      return lines;
    }
    default:
      return Object.entries(c)
        .filter(([field]) => field in FIELD_LABELS)
        .map(([field, ch]) => {
          const change = ch as { old: string | number | null; new: string | number | null };
          const fmt = field === 'quantity' ? q : text;
          return t('{field}: {old} → {new}', { field: FIELD_LABELS[field], old: fmt(change.old), new: fmt(change.new) });
        });
  }
}

const ACTION_LABELS: Record<InventoryLogEntry['action'], string> = {
  create: t('Angelegt'),
  update: t('Geändert'),
  move: t('Umgelagert'),
  delete: t('Gelöscht'),
  issue: t('Ausgegeben'),
  return: t('Zurückgenommen'),
};

/** So viele Einträge liefert die API je Seite (InventoryService::LOG_LIMIT). */
const LOG_PAGE = 100;

function History({ itemId }: { itemId?: number }) {
  const log = useAsync(() => api.inventoryLog(itemId), [itemId], 'inventory-log');
  const [older, setOlder] = useState<InventoryLogEntry[]>([]);
  const [more, setMore] = useState<boolean | null>(null);
  const [loadingMore, setLoadingMore] = useState(false);
  const [moreError, setMoreError] = useState<string | null>(null);
  const entries = [...(log.data ?? []), ...older];
  const latest = entries[0];
  const hasMore = more ?? (log.data?.length ?? 0) >= LOG_PAGE;

  async function loadMore() {
    const last = entries[entries.length - 1];
    if (!last) return;
    setLoadingMore(true);
    setMoreError(null);
    try {
      const page = await api.inventoryLog(itemId, last.id);
      setOlder((prev) => [...prev, ...page]);
      setMore(page.length >= LOG_PAGE);
    } catch (err) {
      setMoreError((err as Error).message);
    } finally {
      setLoadingMore(false);
    }
  }
  return (
    <div className="inventory-history">
      <button className="btn btn-link back" onClick={() => goBack('inventar')}>
        ‹ {t('Zurück zum {inventory}', { inventory: sec.inventory })}
      </button>
      <h2 className="inventory-history-title">
        {itemId === undefined
          ? t('Gesamter Verlauf')
          : latest
            ? t('Verlauf: {title} · {location}', { title: latest.title, location: latest.location })
            : t('Verlauf')}
      </h2>
      {log.loading && !log.data ? (
        <Loading shape="text" />
      ) : log.error ? (
        <ErrorBox message={log.error} onRetry={log.reload} />
      ) : entries.length === 0 ? (
        <Empty>{t('Noch keine Änderungen.')}</Empty>
      ) : (
        <ul className="card-list inventory-log">
          {entries.map((e) => (
            <li key={e.id} className={`card inventory-log-entry inventory-log-${e.action}`}>
              <div className="inventory-log-head">
                <span className="badge badge-role">{ACTION_LABELS[e.action]}</span>
                <span className="muted small">
                  {formatShortTime(e.created_at)} · <span className="inventory-log-user">{e.user_name ?? '–'}</span>
                </span>
              </div>
              {itemId === undefined && (
                <div className="inventory-log-item">
                  {e.title} · {e.location}
                </div>
              )}
              {describeLog(e).map((line) => (
                <p key={line} className="inventory-log-line">
                  {line}
                </p>
              ))}
              {e.reason && <p className="muted small inventory-log-reason">{t('Grund: {reason}', { reason: e.reason })}</p>}
            </li>
          ))}
        </ul>
      )}
      {moreError && <p className="form-error small">{moreError}</p>}
      {hasMore && entries.length > 0 && (
        <button className="btn btn-secondary btn-block inventory-log-more" disabled={loadingMore} onClick={loadMore}>
          {loadingMore ? t('Lädt …') : t('Ältere Einträge laden')}
        </button>
      )}
    </div>
  );
}
