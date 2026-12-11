import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { api, can, type InventoryItem, type InventoryReservation } from '../api';
import { formatDate } from '../format';
import { navigate } from '../router';
import { Empty, ErrorBox, Loading, useAsync } from '../ui';
import { sources } from '../viewData';
import { confirmAsk } from '../ask';
import { IconButton } from '../icons';
import { t } from '../i18n';
import { asText, formatQuantity, todayIso } from './inventoryFormat';

// Inventar vormerken: Material der Materialliste für ein Mitglied an ganzen Tagen vormerken (über alle Orte), nur wenn
// genug frei ist; ab dem ersten Tag mit „Jetzt ausgeben“ von einem oder mehreren Orten ausgeben (zurück bis zum letzten
// Tag). Vormerken, ändern, stornieren und ausgeben mit manage_inventory, sehen mit view_inventory. Keine
// Benachrichtigungen (Entscheidungen 11.12.2026).

/** Zeitraum als Text: ein Tag oder „von – bis“. */
export const periodText = (r: { starts_on: string; ends_on: string }) =>
  r.starts_on === r.ends_on ? formatDate(r.starts_on) : `${formatDate(r.starts_on)} – ${formatDate(r.ends_on)}`;

/** Zustand als kurzer Text. */
export function stateText(r: InventoryReservation): string {
  switch (r.state) {
    case 'due':
      return t('heute abzuholen');
    case 'expired':
      return t('nicht abgeholt');
    case 'issued':
      return r.overdue ? t('überfällig') : t('ausgegeben');
    case 'returned':
      return t('zurück');
    case 'cancelled':
      return t('storniert');
    default:
      return t('vorgemerkt');
  }
}

const open = (r: InventoryReservation) => r.state === 'reserved' || r.state === 'due';

/** Vormerkungen nach Material (für die Gruppen im Inventar): nur, was noch abzuholen ist. */
export function openByMaterial(list: InventoryReservation[] | null | undefined): Map<number, InventoryReservation[]> {
  const map = new Map<number, InventoryReservation[]>();
  for (const r of list ?? []) {
    if (!open(r)) continue;
    const rows = map.get(r.material_id) ?? [];
    rows.push(r);
    map.set(r.material_id, rows);
  }
  return map;
}

/**
 * Vormerken oder ändern: Person, Menge, von–bis, Notiz. Zeigt, was im Zeitraum frei ist (über alle Orte); reicht es
 * nicht, lehnt der Server ab („nur X frei“).
 */
export function ReservationForm({
  material,
  reservation,
  onSubmit,
  onCancel,
}: {
  material: { id: number; title: string; unit: string | null };
  reservation?: InventoryReservation;
  onSubmit: (data: { user_id: number; quantity: string; starts_on: string; ends_on: string; note: string }) => Promise<unknown>;
  onCancel: () => void;
}) {
  const people = useAsync(() => api.inventoryRecipients(), [], 'inventory-recipients');
  const [userId, setUserId] = useState(reservation?.user_id ? String(reservation.user_id) : '');
  const [quantity, setQuantity] = useState(reservation ? asText(reservation.quantity) : '1');
  const [from, setFrom] = useState(reservation?.starts_on ?? '');
  const [to, setTo] = useState(reservation?.ends_on ?? '');
  const [note, setNote] = useState(reservation?.note ?? '');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [free, setFree] = useState<number | null>(null);
  const today = todayIso();
  // Ein laufender Beginn darf bleiben (Ändern), ein neuer nicht in der Vergangenheit liegen
  const minFrom = reservation && reservation.starts_on < today ? reservation.starts_on : today;

  useEffect(() => {
    setFree(null);
    if (!from || !to || to < from) return;
    let current = true;
    const timer = window.setTimeout(() => {
      api
        .inventoryAvailability(material.id, from, to, reservation?.id)
        .then((a) => current && setFree(a.free))
        .catch(() => current && setFree(null));
    }, 250);
    return () => {
      current = false;
      window.clearTimeout(timer);
    };
  }, [material.id, from, to, reservation?.id]);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setBusy(true);
    try {
      await onSubmit({ user_id: Number(userId), quantity, starts_on: from, ends_on: to, note });
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  const names = people.data ?? [];
  // Gelöschtes oder nicht mehr wählbares Konto: Name trotzdem zeigen
  const missing = reservation && reservation.user_id !== null && !names.some((p) => p.id === reservation.user_id);

  return (
    <form className="form card inventory-form inventory-reserve-form" onSubmit={submit}>
      <h3>{reservation ? t('Vormerkung bearbeiten') : t('Vormerken')}</h3>
      <p className="muted small">{t('„{title}“ über alle Orte. Den Ort wählst du erst beim Ausgeben.', { title: material.title })}</p>
      <label className="field">
        <span>{t('Für')}</span>
        <select value={userId} onChange={(e) => setUserId(e.target.value)} required>
          <option value="">{people.loading ? t('Lädt …') : t('Mitglied wählen')}</option>
          {missing && <option value={reservation.user_id ?? ''}>{reservation.name}</option>}
          {names.map((p) => (
            <option key={p.id} value={p.id}>
              {p.name}
            </option>
          ))}
        </select>
      </label>
      {people.error && <p className="form-error small">{people.error}</p>}
      <div className="field-row">
        <label className="field">
          <span>{t('Von')}</span>
          <input type="date" value={from} min={minFrom} onChange={(e) => setFrom(e.target.value)} required />
        </label>
        <label className="field">
          <span>{t('Bis')}</span>
          <input type="date" value={to} min={from || today} onChange={(e) => setTo(e.target.value)} required />
        </label>
      </div>
      <label className="field">
        <span>{t('Menge ({unit})', { unit: material.unit ?? t('Stück') })}</span>
        <input type="text" inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} required />
      </label>
      {free !== null && (
        <p className="muted small inventory-free" role="status">
          {t('Im Zeitraum frei: {quantity}', { quantity: formatQuantity(free, material.unit) })}
        </p>
      )}
      <label className="field">
        <span>{t('Notiz (optional, z. B. Größe oder Anlass)')}</span>
        <input type="text" maxLength={1000} value={note} onChange={(e) => setNote(e.target.value)} />
      </label>
      {error && <p className="form-error small">{error}</p>}
      <div className="button-row">
        <button className="btn" type="submit" disabled={busy || userId === ''}>
          {busy ? t('Speichert …') : reservation ? t('Speichern') : t('Vormerken')}
        </button>
        <button className="btn btn-secondary" type="button" disabled={busy} onClick={onCancel}>
          {t('Abbrechen')}
        </button>
      </div>
    </form>
  );
}

/**
 * Jetzt ausgeben: je Ort eine Menge (vorgeschlagen: der Reihe nach, bis die vorgemerkte Menge erreicht ist). Zusammen
 * höchstens die vorgemerkte Menge.
 */
function IssueForm({
  reservation,
  items,
  onSubmit,
  onCancel,
}: {
  reservation: InventoryReservation;
  items: InventoryItem[];
  onSubmit: (data: { parts: { item_id: number; quantity: string }[]; note: string }) => Promise<unknown>;
  onCancel: () => void;
}) {
  const places = useMemo(() => items.filter((i) => i.quantity > 0), [items]);
  const [amounts, setAmounts] = useState<Record<number, string>>(() => {
    let rest = Math.round(reservation.quantity * 1000);
    const out: Record<number, string> = {};
    for (const i of places) {
      const take = Math.min(rest, Math.round(i.quantity * 1000));
      out[i.id] = take > 0 ? asText(take / 1000) : '';
      rest -= take;
    }
    return out;
  });
  const [note, setNote] = useState(reservation.note ?? '');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    const parts = places
      .map((i) => ({ item_id: i.id, quantity: (amounts[i.id] ?? '').trim() }))
      .filter((p) => p.quantity !== '' && p.quantity !== '0');
    if (parts.length === 0) return setError(t('Bitte angeben, von welchem Ort wie viel ausgegeben wird.'));
    setBusy(true);
    try {
      await onSubmit({ parts, note });
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="form card inventory-form inventory-reservation-issue" onSubmit={submit}>
      <h3>{t('Jetzt ausgeben')}</h3>
      <p className="muted small">
        {t('Vorgemerkt: {quantity} für {name}, zurück bis {date}.', {
          quantity: formatQuantity(reservation.quantity, reservation.unit),
          name: reservation.name,
          date: formatDate(reservation.ends_on),
        })}
      </p>
      {places.length === 0 ? (
        <p className="form-error small">{t('An keinem Ort ist gerade etwas davon vorhanden.')}</p>
      ) : (
        places.map((i) => (
          <label key={i.id} className="field inventory-issue-place" data-location={i.location}>
            <span>{t('{location} (vorhanden: {quantity})', { location: i.location, quantity: formatQuantity(i.quantity, i.unit) })}</span>
            <input
              type="text"
              inputMode="decimal"
              value={amounts[i.id] ?? ''}
              onChange={(e) => setAmounts((prev) => ({ ...prev, [i.id]: e.target.value }))}
              placeholder="0"
            />
          </label>
        ))
      )}
      <label className="field">
        <span>{t('Notiz (optional, z. B. Größe oder Nummer)')}</span>
        <input type="text" maxLength={1000} value={note} onChange={(e) => setNote(e.target.value)} />
      </label>
      {error && <p className="form-error small">{error}</p>}
      <div className="button-row">
        <button className="btn" type="submit" disabled={busy || places.length === 0}>
          {busy ? t('Speichert …') : t('Ausgeben')}
        </button>
        <button className="btn btn-secondary" type="button" disabled={busy} onClick={onCancel}>
          {t('Abbrechen')}
        </button>
      </div>
    </form>
  );
}

/** Eine Vormerkung: Person (oder Material), Zeitraum, Menge, Zustand; Knöpfe für alle, die das Inventar pflegen. */
export function ReservationRow({
  reservation: r,
  items,
  showTitle = false,
  onToast,
  onChanged,
}: {
  reservation: InventoryReservation;
  /** Einträge des Materials an den Orten (zum Ausgeben) */
  items: InventoryItem[];
  showTitle?: boolean;
  onToast: (msg: string) => void;
  onChanged: () => void;
}) {
  const editable = can('manage_inventory') && open(r);
  const [mode, setMode] = useState<'view' | 'edit' | 'issue'>('view');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const name = r.deleted ? t('{name} (Konto gelöscht)', { name: r.name }) : r.name;

  async function cancel() {
    if (!(await confirmAsk(t('Vormerkung für {name} stornieren?', { name: r.name })))) return;
    setBusy(true);
    setError(null);
    try {
      await api.cancelInventoryReservation(r.id);
      onToast(t('Vormerkung storniert'));
      onChanged();
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  const done = async (message: string) => {
    setMode('view');
    onToast(message);
    onChanged();
  };

  return (
    <li className="inventory-entry inventory-reservation" data-name={r.name} data-state={r.state}>
      <div className="inventory-entry-head">
        <div className="inventory-entry-main">
          <div className="inventory-location">
            {showTitle ? r.title : name} {(r.state === 'due' || r.overdue) && <span className="badge badge-open">{stateText(r)}</span>}
          </div>
          <div className="muted small inventory-entry-meta">
            {[
              showTitle ? name : null,
              periodText(r),
              r.state === 'due' || r.overdue ? null : stateText(r),
              r.issues.length > 0 ? r.issues.map((i) => i.location).join(', ') : null,
              r.note,
            ]
              .filter(Boolean)
              .join(' · ')}
          </div>
        </div>
        <div className="inventory-qty">
          <span className="inventory-qty-value">{formatQuantity(r.quantity, r.unit)}</span>
        </div>
      </div>
      {error && <p className="form-error small">{error}</p>}
      {editable && mode === 'view' && (
        <div className="row-actions inventory-actions">
          {r.state === 'due' && r.user_id !== null && (
            <button className="btn btn-small inventory-issue-now" disabled={busy} onClick={() => setMode('issue')}>
              {t('Jetzt ausgeben')}
            </button>
          )}
          <IconButton icon="edit" label={t('Vormerkung bearbeiten')} disabled={busy} onClick={() => setMode('edit')} />
          <IconButton icon="delete" label={t('Stornieren')} variant="danger" disabled={busy} onClick={cancel} />
        </div>
      )}
      {mode === 'edit' && (
        <ReservationForm
          material={{ id: r.material_id, title: r.title, unit: r.unit }}
          reservation={r}
          onCancel={() => setMode('view')}
          onSubmit={async (data) => {
            await api.updateInventoryReservation(r.id, data);
            await done(t('Vormerkung gespeichert'));
          }}
        />
      )}
      {mode === 'issue' && (
        <IssueForm
          reservation={r}
          items={items}
          onCancel={() => setMode('view')}
          onSubmit={async (data) => {
            await api.issueInventoryReservation(r.id, data);
            await done(t('Ausgegeben'));
          }}
        />
      )}
    </li>
  );
}

/** Vormerkungen eines Materials in seiner Gruppe im Inventar. */
export function GroupReservations({
  reservations,
  items,
  onToast,
  onChanged,
}: {
  reservations: InventoryReservation[];
  items: InventoryItem[];
  onToast: (msg: string) => void;
  onChanged: () => void;
}) {
  return (
    <div className="inventory-issued inventory-reservations">
      <h4 className="inventory-issued-title">{t('Vorgemerkt für')}</h4>
      <ul className="inventory-entries">
        {reservations.map((r) => (
          <ReservationRow key={`${r.id}-${r.state}`} reservation={r} items={items} onToast={onToast} onChanged={onChanged} />
        ))}
      </ul>
    </div>
  );
}

const SECTIONS: { id: string; title: () => string; test: (r: InventoryReservation) => boolean }[] = [
  { id: 'due', title: () => t('Heute abzuholen'), test: (r) => r.state === 'due' },
  { id: 'overdue', title: () => t('Überfällig'), test: (r) => r.state === 'issued' && r.overdue },
  { id: 'reserved', title: () => t('Kommend'), test: (r) => r.state === 'reserved' },
  { id: 'issued', title: () => t('Ausgegeben'), test: (r) => r.state === 'issued' && !r.overdue },
  { id: 'expired', title: () => t('Nicht abgeholt'), test: (r) => r.state === 'expired' },
  { id: 'done', title: () => t('Erledigt'), test: (r) => r.state === 'returned' || r.state === 'cancelled' },
];

/** „Inventar → Vormerkungen“: alle Vormerkungen nach Zustand. */
export function ReservationsPage({ onToast }: { onToast: (msg: string) => void }) {
  const list = useAsync(sources.inventoryReservations.load, sources.inventoryReservations.deps, sources.inventoryReservations.key);
  const items = useAsync(sources.inventory.load, sources.inventory.deps, sources.inventory.key);
  const [showDone, setShowDone] = useState(false);
  const reload = () => {
    list.reload();
    items.reload();
  };
  if (list.loading && !list.data) return <Loading shape="list" />;
  if (list.error || !list.data) return <ErrorBox message={list.error ?? t('Fehler beim Laden')} onRetry={list.reload} />;
  const all = list.data;
  const itemsOf = (materialId: number) => (items.data ?? []).filter((i) => i.material_id === materialId);
  const sections = SECTIONS.map((s) => ({ ...s, rows: all.filter(s.test) })).filter((s) => s.rows.length > 0);
  return (
    <div className="stack inventory-reservations-page">
      <div className="button-row">
        <button className="btn btn-secondary" onClick={() => navigate('inventar')}>
          {t('Zum Bestand')}
        </button>
      </div>
      <p className="muted small">
        {t('Vormerken geht im Bestand am Material mit „Vormerken“. Ausgegeben wird ab dem ersten Tag mit „Jetzt ausgeben“.')}
      </p>
      {sections.length === 0 ? (
        <Empty>{t('Keine Vormerkungen.')}</Empty>
      ) : (
        sections.map((s) =>
          s.id === 'done' && !showDone ? (
            <button key={s.id} className="btn btn-secondary inventory-show-done" onClick={() => setShowDone(true)}>
              {t('Erledigte zeigen ({count})', { count: s.rows.length })}
            </button>
          ) : (
            <section key={s.id} className={`inventory-reservation-section inventory-reservation-${s.id}`}>
              <h3 className="section-title">{s.title()}</h3>
              <ul className="card-list inventory-entries">
                {s.rows.map((r) => (
                  <ReservationRow
                    key={`${r.id}-${r.state}`}
                    reservation={r}
                    items={itemsOf(r.material_id)}
                    showTitle
                    onToast={onToast}
                    onChanged={reload}
                  />
                ))}
              </ul>
            </section>
          ),
        )
      )}
    </div>
  );
}

/** Vormerkungen einer Person, nur zum Lesen (Meins → Meine Ausrüstung, Seite eines Mitglieds). */
export function ReservationReadList({ items }: { items: InventoryReservation[] }) {
  return (
    <ul className="card-list equipment-list equipment-reservations">
      {items.map((r) => (
        <li key={r.id} className="card row equipment-item">
          <div className="row-main">
            <div className="row-title">{r.title}</div>
            <div className="row-sub">
              {formatQuantity(r.quantity, r.unit)} · {periodText(r)}
              {r.state === 'due' ? ` · ${stateText(r)}` : ''}
            </div>
            {r.note && <div className="row-sub muted">{r.note}</div>}
          </div>
        </li>
      ))}
    </ul>
  );
}
