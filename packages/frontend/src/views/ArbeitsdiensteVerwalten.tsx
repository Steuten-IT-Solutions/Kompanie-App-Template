import { useState, type FormEvent } from 'react';
import { api, can, type MemberSummary, type WorkDuty, type WorkDutyEvent, type WorkDutyInput, type WorkDutyStatus } from '../api';
import { confirmAsk } from '../ask';
import { formatWeekdayDateYear, parseLocalDate, todayYmd } from '../format';
import { t, tn } from '../i18n';
import { navigate } from '../router';
import { Empty, ErrorBox, FoldSection, Loading, MemberPicker, Sheet, useAsync, useUnsaved } from '../ui';
import { sources } from '../viewData';
import { dutyPlaces, dutyWhen, statusLabel } from '../workDuties';

type Toast = (msg: string) => void;

/**
 * Verwaltung → Arbeitsdienste. #/verwaltung/arbeitsdienste: kommende und vergangene Dienste; …/neu: anlegen;
 * …/<id>: ein Dienst mit seinen Angaben, wer darauf steht (eingeteilt oder gemeldet), Absagen mit Grund und der Stand
 * nach dem Dienst. Sehen mit view_work_duties, ändern mit manage_work_duties (prüft auch der Server).
 */
export function WorkDutyAdmin({ path, onToast }: { path: string[]; onToast: Toast }) {
  if (path[0] === 'neu' && can('manage_work_duties')) return <NewDuty onToast={onToast} />;
  if (/^\d+$/.test(path[0] ?? '')) return <DutyDetail key={path[0]} id={Number(path[0])} onToast={onToast} />;
  return <Overview />;
}

function Overview() {
  const s = sources.workDutiesManage;
  const { data, error, loading, reload } = useAsync(s.load, s.deps, s.key);
  const [pastOpen, setPastOpen] = useState(false);
  if (loading && !data) return <Loading />;
  if (error && !data) return <ErrorBox message={error} onRetry={reload} />;
  const { upcoming, past } = data!;
  return (
    <div className="stack">
      {can('manage_work_duties') && (
        <button className="btn btn-block" onClick={() => navigate('verwaltung/arbeitsdienste/neu')}>
          + {t('Neuer Arbeitsdienst')}
        </button>
      )}
      <h3 className="section-title">{t('Kommende')}</h3>
      {upcoming.length === 0 ? <Empty>{t('Keine kommenden Arbeitsdienste.')}</Empty> : <DutyList duties={upcoming} />}
      {past.length > 0 && (
        <FoldSection id="work-duties-past" title={t('Vergangene')} open={pastOpen} onToggle={() => setPastOpen(!pastOpen)}>
          <DutyList duties={past} />
        </FoldSection>
      )}
    </div>
  );
}

function DutyList({ duties }: { duties: WorkDuty[] }) {
  return (
    <ul className="card-list">
      {duties.map((d) => (
        <li key={d.id} className="card row clickable" onClick={() => navigate(`verwaltung/arbeitsdienste/${d.id}`)}>
          <div className="row-main">
            <div className="row-title">
              {d.title}{' '}
              {(d.cancelled ?? 0) > 0 && (
                <span className="badge badge-open">{tn('{count} Absage', '{count} Absagen', d.cancelled ?? 0)}</span>
              )}{' '}
              {d.started && (d.open ?? 0) > 0 && (
                <span className="badge badge-no-access">{tn('{count} Stand offen', '{count} Stände offen', d.open ?? 0)}</span>
              )}
            </div>
            <div className="row-sub">{[dutyWhen(d), d.location, dutyPlaces(d)].filter(Boolean).join(' · ')}</div>
          </div>
        </li>
      ))}
    </ul>
  );
}

const EMPTY: WorkDutyInput = {
  title: '',
  description: '',
  date: '',
  start_time: null,
  end_time: null,
  location: '',
  needed: null,
  self_signup: true,
  event_key: null,
};

function inputOf(d: WorkDuty): WorkDutyInput {
  return {
    title: d.title,
    description: d.description,
    date: d.date,
    start_time: d.start_time,
    end_time: d.end_time,
    location: d.location,
    needed: d.needed,
    self_signup: d.self_signup,
    event_key: d.event_key,
  };
}

function NewDuty({ onToast }: { onToast: Toast }) {
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  async function save(input: WorkDutyInput) {
    setBusy(true);
    setFormError(null);
    try {
      const d = await api.createWorkDuty(input);
      onToast(t('Arbeitsdienst angelegt'));
      navigate(`verwaltung/arbeitsdienste/${d.id}`);
    } catch (e) {
      setFormError((e as Error).message);
    } finally {
      setBusy(false);
    }
  }
  return (
    <div className="stack">
      <button className="btn btn-link back" onClick={() => navigate('verwaltung/arbeitsdienste')}>
        ‹ {t('Alle Arbeitsdienste')}
      </button>
      <DutyForm initial={EMPTY} eventTitle={null} busy={busy} error={formError} submitLabel={t('Anlegen')} onSave={save} />
    </div>
  );
}

/**
 * Angaben eines Dienstes. Wer einen Termin des internen Kalenders wählt, bekommt dessen Datum, Uhrzeit und Ort als
 * Vorschlag; der Dienst behält trotzdem eigene Angaben (z. B. Aufbau schon morgens).
 */
function DutyForm({
  initial,
  eventTitle,
  busy,
  error,
  submitLabel,
  onSave,
}: {
  initial: WorkDutyInput;
  eventTitle: string | null;
  busy: boolean;
  error: string | null;
  submitLabel: string;
  onSave: (input: WorkDutyInput) => void;
}) {
  const [draft, setDraft] = useState<WorkDutyInput>(initial);
  const [events, setEvents] = useState<WorkDutyEvent[] | null>(null);
  const [eventsError, setEventsError] = useState<string | null>(null);
  const dirty = JSON.stringify(draft) !== JSON.stringify(initial);
  useUnsaved(dirty);
  const update = (patch: Partial<WorkDutyInput>) => setDraft((d) => ({ ...d, ...patch }));

  async function loadEvents() {
    setEventsError(null);
    try {
      setEvents(await api.workDutyEvents());
    } catch (e) {
      setEventsError((e as Error).message);
    }
  }

  function pickEvent(key: string) {
    if (key === '') {
      update({ event_key: null });
      return;
    }
    const ev = events?.find((x) => x.key === key);
    if (!ev) return;
    update({
      event_key: ev.key,
      date: ev.date,
      start_time: ev.start_time,
      end_time: ev.end_time,
      location: ev.location || draft.location,
      title: draft.title || ev.title,
    });
  }

  function submit(e: FormEvent) {
    e.preventDefault();
    onSave({ ...draft, title: draft.title.trim(), location: draft.location.trim(), description: draft.description.trim() });
  }

  const linked = draft.event_key !== null && draft.event_key === initial.event_key ? eventTitle : null;

  return (
    <form className="form card" onSubmit={submit}>
      <label className="field">
        <span>{t('Titel')}</span>
        <input
          type="text"
          maxLength={120}
          value={draft.title}
          onChange={(e) => update({ title: e.target.value })}
          placeholder={t('z. B. Zelt aufbauen')}
          required
        />
      </label>
      <div className="field">
        <span>{t('Termin im Kalender (optional)')}</span>
        {events === null ? (
          <p className="small muted">
            {linked ? t('Verknüpft mit „{title}“.', { title: linked }) : t('Nicht verknüpft.')}{' '}
            <button type="button" className="btn btn-link" onClick={loadEvents}>
              {t('Termin wählen')}
            </button>
            {linked && (
              <button type="button" className="btn btn-link" onClick={() => update({ event_key: null })}>
                {t('Verknüpfung lösen')}
              </button>
            )}
          </p>
        ) : (
          <select value={draft.event_key ?? ''} onChange={(e) => pickEvent(e.target.value)} aria-label={t('Termin im Kalender (optional)')}>
            <option value="">{t('Kein Termin')}</option>
            {draft.event_key && !events.some((ev) => ev.key === draft.event_key) && (
              <option value={draft.event_key}>{eventTitle ?? draft.event_key}</option>
            )}
            {events.map((ev) => (
              <option key={ev.key} value={ev.key}>
                {`${formatWeekdayDateYear(parseLocalDate(ev.date))} – ${ev.title}`}
              </option>
            ))}
          </select>
        )}
        {events !== null && events.length === 0 && <span className="small muted">{t('Im Kalender stehen keine kommenden Termine.')}</span>}
        {eventsError && <span className="form-error">{eventsError}</span>}
      </div>
      <div className="field-row">
        <label className="field">
          <span>{t('Datum')}</span>
          <input type="date" value={draft.date} onChange={(e) => update({ date: e.target.value })} required />
        </label>
        <label className="field">
          <span>{t('Beginn (optional)')}</span>
          <input type="time" value={draft.start_time ?? ''} onChange={(e) => update({ start_time: e.target.value || null })} />
        </label>
        <label className="field">
          <span>{t('Ende (optional)')}</span>
          <input type="time" value={draft.end_time ?? ''} onChange={(e) => update({ end_time: e.target.value || null })} />
        </label>
      </div>
      <label className="field">
        <span>{t('Ort (optional)')}</span>
        <input type="text" maxLength={191} value={draft.location} onChange={(e) => update({ location: e.target.value })} />
      </label>
      <label className="field">
        <span>{t('Beschreibung (optional)')}</span>
        <textarea
          rows={3}
          maxLength={2000}
          value={draft.description}
          onChange={(e) => update({ description: e.target.value })}
          placeholder={t('z. B. Arbeitshandschuhe mitbringen')}
        />
      </label>
      <label className="field">
        <span>{t('Benötigte Personen (optional)')}</span>
        <input
          type="number"
          min={1}
          max={999}
          inputMode="numeric"
          value={draft.needed ?? ''}
          onChange={(e) => update({ needed: e.target.value === '' ? null : Number(e.target.value) })}
        />
        <span className="small muted">{t('Leer: beliebig viele. Sind alle Plätze belegt, kann sich niemand mehr melden.')}</span>
      </label>
      <label className="toggle">
        <input type="checkbox" checked={draft.self_signup} onChange={(e) => update({ self_signup: e.target.checked })} />
        <span>{t('Mitglieder dürfen sich selbst melden')}</span>
      </label>
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      <button className="btn btn-block" type="submit" disabled={busy || !dirty}>
        {busy ? t('Speichert …') : submitLabel}
      </button>
    </form>
  );
}

function DutyDetail({ id, onToast }: { id: number; onToast: Toast }) {
  const s = sources.workDuty(id);
  const { data, error, loading, reload, setData } = useAsync(s.load, s.deps, s.key);
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [picking, setPicking] = useState<number[] | null>(null);
  const manage = can('manage_work_duties');

  if (loading && !data) return <Loading shape="form" />;
  if (error && !data) return <ErrorBox message={error} onRetry={reload} />;
  const duty = data!;

  async function run(action: () => Promise<WorkDuty>, msg: string): Promise<boolean> {
    setBusy(true);
    setFormError(null);
    try {
      setData(await action());
      onToast(msg);
      return true;
    } catch (e) {
      setFormError((e as Error).message);
      return false;
    } finally {
      setBusy(false);
    }
  }

  async function remove() {
    if (!(await confirmAsk(t('Arbeitsdienst „{title}“ löschen? Alle Einteilungen gehen dabei verloren.', { title: duty.title })))) return;
    setBusy(true);
    try {
      await api.deleteWorkDuty(duty.id);
      onToast(t('Gelöscht'));
      navigate('verwaltung/arbeitsdienste');
    } catch (e) {
      setFormError((e as Error).message);
      setBusy(false);
    }
  }

  // „Erschienen“ und „fehlt“ erst ab dem Tag des Dienstes (prüft auch der Server); „entschuldigt“ jederzeit
  const early = duty.date > todayYmd();
  const candidates = (duty.candidates ?? []).map((c) => ({ id: c.id, name: c.name, level: 'member', member: true }) as MemberSummary);

  return (
    <div className="stack">
      <button className="btn btn-link back" onClick={() => navigate('verwaltung/arbeitsdienste')}>
        ‹ {t('Alle Arbeitsdienste')}
      </button>
      <header>
        <h2>{duty.title}</h2>
        <p className="muted">{[dutyWhen(duty), duty.location, dutyPlaces(duty)].filter(Boolean).join(' · ')}</p>
      </header>

      <section className="card stack">
        <h3>{t('Personen')}</h3>
        {duty.people.length === 0 ? (
          <p className="muted">{t('Noch niemand eingeteilt oder gemeldet.')}</p>
        ) : (
          <ul className="work-duty-people">
            {duty.people.map((p) => (
              <li key={p.user_id} className="work-duty-person">
                <span>
                  {p.name} <span className="small muted">({p.source === 'signup' ? t('gemeldet') : t('eingeteilt')})</span>
                  {p.cancelled && (
                    <span className="small">
                      {' '}
                      · <strong>{t('abgesagt')}</strong>
                      {p.cancel_note ? `: ${p.cancel_note}` : ''}
                    </span>
                  )}
                </span>
                {manage ? (
                  <select
                    value={p.status ?? ''}
                    disabled={busy}
                    aria-label={t('Stand von {name}', { name: p.name })}
                    onChange={(e) =>
                      run(
                        () => api.setWorkDutyStatus(duty.id, p.user_id, (e.target.value || null) as WorkDutyStatus | null),
                        t('Gespeichert'),
                      )
                    }
                  >
                    <option value="">{t('offen')}</option>
                    <option value="present" disabled={early && p.status !== 'present'}>
                      {statusLabel('present')}
                    </option>
                    <option value="excused">{statusLabel('excused')}</option>
                    <option value="absent" disabled={early && p.status !== 'absent'}>
                      {statusLabel('absent')}
                    </option>
                  </select>
                ) : (
                  p.status && <span className="badge badge-role">{statusLabel(p.status)}</span>
                )}
              </li>
            ))}
          </ul>
        )}
        {formError && (
          <p className="form-error" role="alert">
            {formError}
          </p>
        )}
        {manage && (
          <button className="btn btn-secondary btn-block" disabled={busy} onClick={() => setPicking(duty.people.map((p) => p.user_id))}>
            {t('Personen einteilen')}
          </button>
        )}
      </section>

      {manage && (
        <DutyForm
          // Nach dem Speichern neu aufbauen: der gespeicherte Stand ist der neue Ausgangspunkt
          key={JSON.stringify(inputOf(duty))}
          initial={inputOf(duty)}
          eventTitle={duty.event_title}
          busy={busy}
          error={null}
          submitLabel={t('Speichern')}
          onSave={(input) => run(() => api.updateWorkDuty(duty.id, input), t('Gespeichert'))}
        />
      )}
      {!manage && (duty.description || duty.event_title) && (
        <section className="card stack">
          {duty.event_title && (
            <p>
              <strong>{t('Termin')}:</strong> {duty.event_title}
            </p>
          )}
          {duty.description && <p className="work-duty-desc">{duty.description}</p>}
        </section>
      )}
      {manage && (
        <button className="btn btn-danger btn-block" disabled={busy} onClick={remove}>
          {t('Arbeitsdienst löschen')}
        </button>
      )}

      {picking !== null && (
        <Sheet title={t('Personen einteilen')} onClose={() => setPicking(null)}>
          <div className="stack">
            <p className="small muted">
              {t(
                'Neu Ausgewählte sind eingeteilt und bekommen den Dienst angezeigt. Wer abgewählt wird, steht nicht mehr darauf, auch wer sich selbst gemeldet hat.',
              )}
            </p>
            <MemberPicker members={candidates} selected={picking} onChange={setPicking} />
            <button
              className="btn btn-block"
              disabled={busy}
              onClick={async () => {
                if (await run(() => api.setWorkDutyPeople(duty.id, picking), t('Gespeichert'))) setPicking(null);
              }}
            >
              {t('Übernehmen')}
            </button>
          </div>
        </Sheet>
      )}
    </div>
  );
}
