import { useEffect, useState } from 'react';
import { api, applyWorkDuties, can, type WorkDuty } from '../api';
import { promptAsk } from '../ask';
import { formatUntil } from '../format';
import { t } from '../i18n';
import { goBack, navigate } from '../router';
import { Empty, ErrorBox, Loading, useAsync, RowOpen } from '../ui';
import { sources } from '../viewData';
import { dutyPlaces, dutyWhen } from '../workDuties';

type Toast = (msg: string) => void;

/**
 * Intern → Arbeitsdienste: alle kommenden Dienste. #/arbeitsdienste zeigt die Übersicht, #/arbeitsdienste/<id> einen
 * Dienst. Melden, Austragen und Absagen bietet die App nur an, wo der Server es erlaubt (can_signup, can_withdraw,
 * can_cancel): Selbst Gemeldete tragen sich bis 24 Stunden vor Beginn aus, Eingeteilte sagen mit Grund ab.
 */
export default function Arbeitsdienste({ path, onToast }: { path: string[]; onToast: Toast }) {
  if (/^\d+$/.test(path[0] ?? '')) return <DutyView key={path[0]} id={Number(path[0])} onToast={onToast} />;
  return <Overview />;
}

function Overview() {
  const { data, error, loading, reload } = useAsync(sources.workDuties.load, sources.workDuties.deps, sources.workDuties.key);
  useEffect(() => {
    if (data) applyWorkDuties(data);
  }, [data]);
  if (loading && !data) return <Loading />;
  if (error && !data) return <ErrorBox message={error} onRetry={reload} />;
  const duties = data ?? [];
  const manage = can('view_work_duties');
  return (
    <div className="stack">
      {manage && (
        <button className="btn btn-secondary" onClick={() => navigate('verwaltung/arbeitsdienste')}>
          {t('Arbeitsdienste verwalten')}
        </button>
      )}
      {duties.length === 0 ? (
        <Empty>{t('Gerade stehen keine Arbeitsdienste an.')}</Empty>
      ) : (
        <ul className="card-list">
          {duties.map((d) => (
            <li key={d.id} className="card row clickable" onClick={() => navigate(`arbeitsdienste/${d.id}`)}>
              <div className="row-main">
                <div className="row-title">
                  <RowOpen>{d.title}</RowOpen> <MineBadge duty={d} />
                </div>
                <div className="row-sub">{[dutyWhen(d), d.location, dutyPlaces(d)].filter(Boolean).join(' · ')}</div>
              </div>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

/** Eigener Stand: eingeteilt, gemeldet, abgesagt oder (freie Plätze) offen zum Melden */
function MineBadge({ duty }: { duty: WorkDuty }) {
  if (duty.mine?.cancelled) return <span className="badge badge-no-access">{t('abgesagt')}</span>;
  if (duty.mine) return <span className="badge badge-paid">{duty.mine.source === 'signup' ? t('gemeldet') : t('eingeteilt')}</span>;
  if (duty.can_signup) return <span className="badge badge-open">{t('Plätze frei')}</span>;
  return null;
}

function DutyView({ id, onToast }: { id: number; onToast: Toast }) {
  const s = sources.workDuty(id);
  const { data, error, loading, reload, setData } = useAsync(s.load, s.deps, s.key);
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  if (loading && !data) return <Loading shape="form" />;
  if (error && !data) return <ErrorBox message={error} onRetry={reload} />;
  const duty = data!;

  /** Eine Aktion ausführen; die Antwort ist der Dienst danach. Die Zahl an der Kachel zählt die Übersicht neu. */
  async function run(action: () => Promise<WorkDuty>, msg: string) {
    setBusy(true);
    setFormError(null);
    try {
      setData(await action());
      onToast(msg);
      api.workDuties().then(applyWorkDuties, () => {});
    } catch (e) {
      setFormError((e as Error).message);
    } finally {
      setBusy(false);
    }
  }

  async function cancel() {
    const note = await promptAsk(
      t('Warum kannst du nicht? Die Verwaltung entscheidet dann, ob du entschuldigt bist.'),
      duty.mine?.cancel_note ?? '',
      {
        title: t('Absagen'),
        okLabel: t('Absagen'),
      },
    );
    if (note === null) return;
    await run(() => api.cancelWorkDuty(duty.id, note), t('Abgesagt'));
  }

  return (
    <div className="stack">
      <button className="btn btn-link back" onClick={() => goBack('arbeitsdienste')}>
        ‹ {t('Alle Arbeitsdienste')}
      </button>
      <header>
        <h2>{duty.title}</h2>
        <p className="muted">{dutyWhen(duty)}</p>
      </header>
      <section className="card stack">
        {duty.location && (
          <p>
            <strong>{t('Ort')}:</strong> {duty.location}
          </p>
        )}
        {duty.event_title && (
          <p>
            <strong>{t('Termin')}:</strong> {duty.event_title}
          </p>
        )}
        {duty.description && <p className="work-duty-desc">{duty.description}</p>}
        <p className="muted">{dutyPlaces(duty)}</p>
      </section>

      <section className="card stack">
        <h3>{t('Du')}</h3>
        {duty.mine === null ? (
          <p>
            {duty.can_signup
              ? t('Du stehst noch nicht auf diesem Dienst.')
              : duty.self_signup
                ? t('Melden ist nicht mehr möglich.')
                : t('Zu diesem Dienst teilt die Verwaltung ein.')}
          </p>
        ) : duty.mine.cancelled ? (
          <p>
            {t('Du hast abgesagt.')}{' '}
            {duty.mine.cancel_note && <span className="muted">{t('Grund: {note}', { note: duty.mine.cancel_note })}</span>}
          </p>
        ) : (
          <p>{duty.mine.source === 'signup' ? t('Du hast dich gemeldet.') : t('Du bist eingeteilt.')}</p>
        )}
        {formError && (
          <p className="form-error" role="alert">
            {formError}
          </p>
        )}
        {duty.can_signup && (
          <button className="btn btn-block" disabled={busy} onClick={() => run(() => api.signUpWorkDuty(duty.id), t('Gemeldet'))}>
            {t('Ich mache mit')}
          </button>
        )}
        {duty.can_withdraw && (
          <>
            <button
              className="btn btn-secondary btn-block"
              disabled={busy}
              onClick={() => run(() => api.withdrawWorkDuty(duty.id), t('Ausgetragen'))}
            >
              {t('Austragen')}
            </button>
            {duty.withdraw_until && (
              <p className="small muted">{t('Austragen geht bis {when}.', { when: formatUntil(duty.withdraw_until) })}</p>
            )}
          </>
        )}
        {duty.can_cancel && !duty.mine?.cancelled && (
          <button className="btn btn-secondary btn-block" disabled={busy} onClick={cancel}>
            {t('Absagen mit Grund')}
          </button>
        )}
        {duty.can_cancel && duty.mine?.cancelled && (
          <button
            className="btn btn-secondary btn-block"
            disabled={busy}
            onClick={() => run(() => api.uncancelWorkDuty(duty.id), t('Absage zurückgenommen'))}
          >
            {t('Absage zurücknehmen')}
          </button>
        )}
      </section>

      <section className="card stack">
        <h3>{t('Dabei')}</h3>
        {duty.people.length === 0 ? (
          <p className="muted">{t('Noch niemand.')}</p>
        ) : (
          <ul className="work-duty-people">
            {duty.people.map((p) => (
              <li key={p.user_id}>
                {p.name} {p.source === 'signup' && <span className="small muted">({t('gemeldet')})</span>}
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  );
}
