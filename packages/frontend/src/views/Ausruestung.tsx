import { api, can, type InventoryIssue } from '../api';
import { formatDate } from '../format';
import { t } from '../i18n';
import { ErrorBox, Loading, useAsync } from '../ui';
import { formatQuantity } from './inventoryFormat';
import { ReservationReadList } from './Vormerkungen';

/**
 * Ausrüstung je Mitglied (Issue #575), nur zum Lesen: „Meins → Meine Ausrüstung“ (eigene, auch ohne Recht für das
 * Inventar) und der Abschnitt „Ausrüstung“ auf der Seite eines Mitglieds in der Verwaltung (mit view_inventory).
 * Ausgeben und zurücknehmen geht im Inventar. Dazu offene Vormerkungen (was noch abzuholen ist) und bei Ausgaben aus
 * einer Vormerkung das Rückgabedatum.
 */

/** Liste der Ausrüstung einer Person: Bezeichnung, Menge, seit wann, Notiz. */
export function EquipmentList({ items, empty }: { items: InventoryIssue[]; empty: string }) {
  if (items.length === 0) return <p className="muted">{empty}</p>;
  return (
    <ul className="card-list equipment-list">
      {items.map((i) => (
        <li key={i.id} className="card row equipment-item">
          <div className="row-main">
            <div className="row-title">{i.title}</div>
            <div className="row-sub">
              {formatQuantity(i.quantity, i.unit)} · {t('seit {date}', { date: formatDate(i.issued_on) })}
              {i.due_on ? ` · ${t('zurück bis {date}', { date: formatDate(i.due_on) })}` : ''}{' '}
              {i.overdue && <span className="badge badge-open">{t('überfällig')}</span>}
            </div>
            {i.note && <div className="row-sub muted">{i.note}</div>}
          </div>
        </li>
      ))}
    </ul>
  );
}

/** „Meins → Meine Ausrüstung“ */
export function MyEquipment() {
  const { data, error, loading, reload } = useAsync(() => api.myEquipment(), [], 'my-equipment');
  const reserved = useAsync(() => api.myInventoryReservations(), [], 'my-inventory-reservations');
  if (loading && !data) return <Loading shape="list" />;
  if (error || !data) return <ErrorBox message={error ?? t('Fehler beim Laden')} onRetry={reload} />;
  return (
    <div className="stack">
      <p className="muted small">{t('Was du aus dem Bestand der Kompanie bekommen hast, nur zum Ansehen.')}</p>
      <EquipmentList items={data} empty={t('Du hast keine Ausrüstung bekommen.')} />
      {(reserved.data?.length ?? 0) > 0 && (
        <section className="my-reservations">
          <h3 className="section-title">{t('Für dich vorgemerkt')}</h3>
          <ReservationReadList items={reserved.data ?? []} />
        </section>
      )}
    </div>
  );
}

/** Abschnitt „Ausrüstung“ auf der Seite eines Mitglieds (Verwaltung, view_inventory). */
export function MemberEquipment({ userId }: { userId: number }) {
  const { data, error, loading, reload } = useAsync(() => api.memberEquipment(userId), [userId], `member-equipment-${userId}`);
  const reserved = useAsync(
    () => (can('view_inventory') ? api.memberInventoryReservations(userId) : Promise.resolve([])),
    [userId],
    `member-reservations-${userId}`,
  );
  const open = (reserved.data ?? []).filter((r) => r.state === 'reserved' || r.state === 'due');
  return (
    <section className="member-equipment">
      <h3 className="section-title">{t('Ausrüstung')}</h3>
      {loading && !data ? (
        <Loading shape="text" />
      ) : error || !data ? (
        <ErrorBox message={error ?? t('Fehler beim Laden')} onRetry={reload} />
      ) : (
        <EquipmentList items={data} empty={t('Keine Ausrüstung ausgegeben.')} />
      )}
      {open.length > 0 && (
        <>
          <h4 className="section-title">{t('Vorgemerkt')}</h4>
          <ReservationReadList items={open} />
        </>
      )}
    </section>
  );
}
