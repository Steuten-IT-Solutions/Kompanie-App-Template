import { useState } from 'react';
import { t, tn } from '../../i18n';
import { api, config, applyBirthdayUpcomingDays } from '../../api';
import { Caps, ErrorBox, Loading, useAsync } from '../../ui';
import { HourOptions, sec } from './gemeinsam';

/** Bis zu so vielen Tagen im Voraus zeigt die Karte „Anstehende Geburtstage“ einen Geburtstag (wie im Kern). */
const UPCOMING_DAYS_MAX = 30;

/** Benachrichtigung am Geburtstag (Issue #348): bei den übrigen Einstellungen zu Geburtstagen statt unter Benachrichtigungen. */
function BirthdayNotify({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(() => api.pushAdmin(), [], 'admin/push');
  const [busy, setBusy] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  if (loading && !data) return <Loading shape="text" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const p = data!;
  if (!p.birthdays) return null;

  async function save(change: () => ReturnType<typeof api.pushAdmin>) {
    setBusy(true);
    setSaveError(null);
    try {
      setData(await change());
      onToast(t('Gespeichert'));
    } catch (err) {
      setSaveError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <label className="toggle">
        <input
          type="checkbox"
          checked={p.birthdays.enabled}
          disabled={busy}
          onChange={(e) => save(() => api.setBirthdayNotify({ birthday_notify: e.target.checked }))}
        />
        {t('Am Geburtstag eines Mitglieds alle anderen benachrichtigen')}
      </label>
      {p.birthdays.enabled && (
        <label className="field">
          <span>{t('Benachrichtigung am Geburtstag ab')}</span>
          <select
            value={p.birthdays.hour}
            disabled={busy}
            onChange={(e) => save(() => api.setBirthdayNotify({ birthday_hour: Number(e.target.value) }))}
          >
            <HourOptions />
          </select>
        </label>
      )}
      {saveError && (
        <p className="form-error" role="alert">
          {saveError}
        </p>
      )}
    </>
  );
}

/** Geburtstage (Issue #1): wie viele Tage im Voraus die Karte „Anstehende Geburtstage“ bei den Terminen einen zeigt. */
export function BirthdaySettingsSection({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(() => api.birthdaySettings(), [], 'admin/birthdays');
  const [busy, setBusy] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  if (!config?.features.birthdays)
    return <p className="muted">{t('Der Bereich {section} ist ausgeschaltet.', { section: sec.birthdays })}</p>;
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;

  async function save(days: number) {
    setBusy(true);
    setSaveError(null);
    try {
      const next = await api.setBirthdayUpcomingDays(days);
      setData(next);
      applyBirthdayUpcomingDays(next.upcoming_days);
      onToast(t('Gespeichert'));
    } catch (err) {
      setSaveError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="card settings-section" id="einstellungen-geburtstage">
      <h3>{sec.birthdays}</h3>
      <label className="field">
        <span>
          <Caps text={t('Anstehende {section} anzeigen', { section: sec.birthdays })} />
        </span>
        <select value={data!.upcoming_days} disabled={busy} onChange={(e) => save(Number(e.target.value))}>
          {Array.from({ length: UPCOMING_DAYS_MAX + 1 }, (_, d) => (
            <option key={d} value={d}>
              {d === 0 ? t('nur am Tag selbst') : tn('{count} Tag vorher', '{count} Tage vorher', d)}
            </option>
          ))}
        </select>
      </label>
      {saveError && (
        <p className="form-error" role="alert">
          {saveError}
        </p>
      )}
      <BirthdayNotify onToast={onToast} />
    </section>
  );
}
