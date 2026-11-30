import { useEffect, useState, type FormEvent } from 'react';
import { api, applyJubileesDue, can, type Jubilee } from '../api';
import { confirmAsk } from '../ask';
import { formatDate } from '../format';
import { t, tn } from '../i18n';
import { ErrorBox, Loading, Sheet, useAsync } from '../ui';

/**
 * Verwaltung → Jubiläen (Issue #574, view_jubilees; Stufen und Abhaken mit manage_jubilees): wer im gewählten Jahr wie
 * lange Mitglied wird, nach Datum. Grundlage ist der Eintritt der aktiven Mitglieder; ist nur das Jahr bekannt, zählt
 * der 1. Januar. Ohne eingerichtete Stufen ein Hinweis (die Kompanie trägt ihre Stufen selbst ein, keine Vorgabe).
 */

const today = (): string => {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

/** Tag des Jubiläums: ganzes Datum oder, wenn nur das Jahr des Eintritts bekannt ist, das Jahr. */
const when = (j: Jubilee): string => (j.exact ? formatDate(j.date) : t('im Jahr {year}', { year: j.date.slice(0, 4) }));
const joined = (j: Jubilee): string => (j.joined.length === 10 ? formatDate(j.joined) : j.joined);

export function Jubilees({ onToast }: { onToast: (msg: string) => void }) {
  const current = new Date().getFullYear();
  const [year, setYear] = useState(current);
  const { data, error, loading, reload, setData } = useAsync(() => api.jubilees(year), [year], 'jubilees');
  const [honoring, setHonoring] = useState<Jubilee | null>(null);
  const manage = can('manage_jubilees');

  // Zahl an der Kachel: offene Jubiläen im laufenden Jahr
  useEffect(() => {
    if (data && data.year === current) applyJubileesDue(data.entries.filter((e) => e.honored_on === null).length);
  }, [data, current]);

  if (loading && !data) return <Loading />;
  if (error || !data) return <ErrorBox message={error ?? t('Fehler beim Laden')} onRetry={reload} />;

  const replace = (next: Jubilee) =>
    setData({ ...data, entries: data.entries.map((e) => (e.user_id === next.user_id && e.years === next.years ? next : e)) });

  async function unhonor(j: Jubilee) {
    if (j.honor_id === null) return;
    if (!(await confirmAsk(t('Haken „geehrt“ bei {name} entfernen?', { name: j.name }), { okLabel: t('Entfernen') }))) return;
    try {
      await api.unhonorJubilee(j.honor_id);
      replace({ ...j, honor_id: null, honored_on: null });
      onToast(t('Haken entfernt'));
    } catch (err) {
      onToast((err as Error).message);
    }
  }

  return (
    <div className="jubilees stack">
      <nav className="segmented" aria-label={t('Jahr')}>
        {[current, current + 1].map((y) => (
          <button key={y} type="button" className={y === year ? 'active' : ''} aria-pressed={y === year} onClick={() => setYear(y)}>
            {y === current ? t('Dieses Jahr ({year})', { year: y }) : t('Nächstes Jahr ({year})', { year: y })}
          </button>
        ))}
      </nav>
      {data.levels.length === 0 ? (
        <div className="card stack">
          <p>{t('Noch keine Jubiläen eingerichtet.')}</p>
          <p className="muted">
            {manage
              ? t(
                  'Trag unten ein, welche Jubiläen ihr ehrt, z. B. 25, 40, 50. Die App zeigt dann, wer in welchem Jahr so lange Mitglied ist.',
                )
              : t('Wer Jubiläen pflegen darf, trägt hier ein, welche Jubiläen ihr ehrt.')}
          </p>
        </div>
      ) : data.entries.length === 0 ? (
        <div className="card">
          <p className="muted">{t('In diesem Jahr gibt es keine Jubiläen.')}</p>
        </div>
      ) : (
        <ul className="card-list">
          {data.entries.map((j) => (
            <li key={`${j.user_id}-${j.years}`} className={`card row ${j.honored_on === null && year === current ? 'due' : ''}`}>
              <div className="row-main">
                <div className="row-title">{j.name}</div>
                <div className="row-sub">
                  {tn('{count} Jahr', '{count} Jahre', j.years)} · {when(j)} · {t('Eintritt {date}', { date: joined(j) })}
                </div>
                {j.honored_on !== null && <div className="row-sub">{t('Geehrt am {date}', { date: formatDate(j.honored_on) })}</div>}
              </div>
              {manage &&
                (j.honored_on === null ? (
                  <button type="button" className="btn btn-secondary" onClick={() => setHonoring(j)}>
                    {t('Geehrt')}
                  </button>
                ) : (
                  <span className="button-row">
                    <button type="button" className="btn btn-secondary" onClick={() => setHonoring(j)}>
                      {t('Datum ändern')}
                    </button>
                    <button type="button" className="btn btn-secondary" onClick={() => void unhonor(j)}>
                      {t('Haken entfernen')}
                    </button>
                  </span>
                ))}
            </li>
          ))}
        </ul>
      )}
      {honoring && (
        <HonorSheet
          jubilee={honoring}
          onClose={() => setHonoring(null)}
          onSaved={(j) => {
            replace(j);
            setHonoring(null);
            onToast(t('Als geehrt abgehakt'));
          }}
        />
      )}
      {manage && <LevelsForm levels={data.levels} onSaved={() => reload()} onToast={onToast} />}
    </div>
  );
}

/** Fenster „Geehrt am“: Datum der Ehrung (heute vorgeschlagen). */
function HonorSheet({ jubilee: j, onClose, onSaved }: { jubilee: Jubilee; onClose: () => void; onSaved: (j: Jubilee) => void }) {
  const [date, setDate] = useState(j.honored_on ?? today());
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    setFormError(null);
    try {
      const res = await api.honorJubilee(j.user_id, j.years, date);
      onSaved({ ...j, honor_id: res.id, honored_on: res.honored_on });
    } catch (err) {
      setFormError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Sheet title={t('{name}: {years} Jahre', { name: j.name, years: j.years })} onClose={onClose}>
      <form className="form stack" onSubmit={(e) => void submit(e)}>
        <label className="field">
          <span>{t('Geehrt am')}</span>
          <input type="date" value={date} max={today()} required onChange={(e) => setDate(e.target.value)} />
        </label>
        {formError && (
          <p className="form-error" role="alert">
            {formError}
          </p>
        )}
        <button className="btn btn-block" type="submit" disabled={busy}>
          {t('Speichern')}
        </button>
      </form>
    </Sheet>
  );
}

/** Stufen (manage_jubilees): Jahre durch Komma getrennt; keine Vorgabe. */
function LevelsForm({ levels, onSaved, onToast }: { levels: number[]; onSaved: () => void; onToast: (msg: string) => void }) {
  const [text, setText] = useState(levels.join(', '));
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    const parsed = text
      .split(/[\s,;]+/)
      .filter((p) => p !== '')
      .map((p) => Number(p));
    if (parsed.some((n) => !Number.isInteger(n))) {
      setFormError(t('Bitte nur ganze Jahre angeben, durch Komma getrennt.'));
      return;
    }
    setBusy(true);
    setFormError(null);
    try {
      const res = await api.saveJubileeSettings(parsed);
      setText(res.levels.join(', '));
      onToast(t('Gespeichert'));
      onSaved();
    } catch (err) {
      setFormError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="form card stack jubilee-levels" onSubmit={(e) => void submit(e)}>
      <h3>{t('Jubiläen einstellen')}</h3>
      <label className="field">
        <span>{t('Welche Jubiläen ihr ehrt (Jahre, durch Komma getrennt)')}</span>
        <input type="text" inputMode="numeric" placeholder={t('z. B. 25, 40, 50')} value={text} onChange={(e) => setText(e.target.value)} />
      </label>
      <p className="small muted">
        {t(
          'Gezählt werden die Jahre seit dem Eintritt der aktiven Mitglieder. Ist nur das Jahr des Eintritts bekannt, zählt der 1. Januar. Am Jahresanfang bekommen alle, die Jubiläen sehen, eine Übersicht.',
        )}
      </p>
      {formError && (
        <p className="form-error" role="alert">
          {formError}
        </p>
      )}
      <button className="btn btn-block" type="submit" disabled={busy}>
        {t('Speichern')}
      </button>
    </form>
  );
}
