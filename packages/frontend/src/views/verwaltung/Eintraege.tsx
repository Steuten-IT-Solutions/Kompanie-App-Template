import { api, type Penalty, type PointEntry } from '../../api';
import { formatDate, formatEuro, formatPoints } from '../../format';
import { Empty } from '../../ui';
import { PenaltyRow } from '../Strafen';
import { confirmAsk } from '../../ask';
import { t } from '../../i18n';
import { type Run } from './gemeinsam';

/** Punkte einer Person mit „Stornieren“. */
/** Punkte einer Person; „Stornieren“ nur mit dem Schreibrecht (editable). */
export function PointEntries({ entries, busy, run, editable }: { entries: PointEntry[]; busy: boolean; run: Run; editable: boolean }) {
  if (entries.length === 0) return <Empty>{t('Keine Einträge.')}</Empty>;
  return (
    <ul className="card-list">
      {entries.map((p) => (
        <li key={p.id} className="card row">
          <div className="row-main">
            <div className="row-title">{p.reason}</div>
            <div className="row-sub">
              {formatDate(p.date)}
              {p.created_by_name && ` · ${t('von {name}', { name: p.created_by_name })}`}
            </div>
            {editable && (
              <div className="row-actions">
                <button
                  className="btn btn-small btn-danger"
                  disabled={busy}
                  onClick={async () =>
                    (await confirmAsk(
                      t('Eintrag „{reason}“ ({value}) wirklich stornieren?', { reason: p.reason, value: formatPoints(p.points) }),
                    )) && run(() => api.deletePoints(p.id), t('Storniert'))
                  }
                >
                  {t('Stornieren')}
                </button>
              </div>
            )}
          </div>
          <div className={`row-value ${p.points < 0 ? 'neg' : 'pos'}`}>{formatPoints(p.points)}</div>
        </li>
      ))}
    </ul>
  );
}

/** Strafen einer Person mit „Bezahlt“ bzw. „Doch offen“ und „Stornieren“. */
export function PenaltyEntries({ entries, busy, run, editable }: { entries: Penalty[]; busy: boolean; run: Run; editable: boolean }) {
  if (entries.length === 0) return <Empty>{t('Keine Einträge.')}</Empty>;
  return (
    <ul className="card-list">
      {entries.map((p) => (
        <PenaltyRow
          key={p.id}
          p={p}
          actions={
            editable && (
              <>
                {p.status === 'open' ? (
                  <button
                    className="btn btn-small"
                    disabled={busy}
                    onClick={() => run(() => api.setPenaltyStatus(p.id, 'paid'), t('Als bezahlt markiert'))}
                  >
                    {t('Bezahlt')}
                  </button>
                ) : (
                  <button
                    className="btn btn-small btn-secondary"
                    disabled={busy}
                    onClick={() => run(() => api.setPenaltyStatus(p.id, 'open'), t('Wieder auf offen gesetzt'))}
                  >
                    {t('Doch offen')}
                  </button>
                )}
                <button
                  className="btn btn-small btn-danger"
                  disabled={busy}
                  onClick={async () =>
                    (await confirmAsk(
                      t('Eintrag „{reason}“ ({value}) wirklich stornieren?', { reason: p.reason, value: formatEuro(p.amount_cents) }),
                    )) && run(() => api.deletePenalty(p.id), t('Storniert'))
                  }
                >
                  {t('Stornieren')}
                </button>
              </>
            )
          }
        />
      ))}
    </ul>
  );
}
