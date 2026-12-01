import { api, type InventoryIssue } from '../api';
import { formatDate } from '../format';
import { t } from '../i18n';
import { ErrorBox, Loading, useAsync } from '../ui';
import { formatQuantity } from './Inventar';

/**
 * Ausrüstung je Mitglied (Issue #575), nur zum Lesen: „Meins → Meine Ausrüstung“ (eigene, auch ohne Recht für das
 * Inventar) und der Abschnitt „Ausrüstung“ auf der Seite eines Mitglieds in der Verwaltung (mit view_inventory).
 * Ausgeben und zurücknehmen geht im Inventar.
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
  if (loading && !data) return <Loading shape="list" />;
  if (error || !data) return <ErrorBox message={error ?? t('Fehler beim Laden')} onRetry={reload} />;
  return (
    <div className="stack">
      <p className="muted small">{t('Was du aus dem Bestand der Kompanie bekommen hast, nur zum Ansehen.')}</p>
      <EquipmentList items={data} empty={t('Du hast keine Ausrüstung bekommen.')} />
    </div>
  );
}

/** Abschnitt „Ausrüstung“ auf der Seite eines Mitglieds (Verwaltung, view_inventory). */
export function MemberEquipment({ userId }: { userId: number }) {
  const { data, error, loading, reload } = useAsync(() => api.memberEquipment(userId), [userId], `member-equipment-${userId}`);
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
    </section>
  );
}
