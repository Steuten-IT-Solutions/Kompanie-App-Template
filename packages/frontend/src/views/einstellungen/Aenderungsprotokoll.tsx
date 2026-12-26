import { useState } from 'react';
import { t, tn } from '../../i18n';
import { api, type ChangeLogSettings } from '../../api';
import { ErrorBox, Loading, useAsync } from '../../ui';
import { confirmAsk } from '../../ask';

/** Einstellungen → Änderungsprotokoll: ein/aus (aus löscht alles) und Frist in Tagen; die Liste steht unter Verwaltung → Änderungen. */
export function ChangeLogSection({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData, revision } = useAsync(() => api.changeLogSettings(), [], 'admin/changes/settings');
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  // key: Das Feld übernimmt die Frist einmal; weicht der frische Stand vom gespeicherten ab, neu aufbauen.
  return <ChangeLogForm key={revision} settings={data!} onSaved={setData} onToast={onToast} />;
}

function ChangeLogForm({
  settings: log,
  onSaved,
  onToast,
}: {
  settings: ChangeLogSettings;
  onSaved: (s: ChangeLogSettings) => void;
  onToast: (msg: string) => void;
}) {
  const [days, setDays] = useState(String(log.keep_days));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  async function save(data: { enabled?: boolean; keep_days?: number }, msg: string) {
    setBusy(true);
    setError(null);
    try {
      const s = await api.setChangeLogSettings(data);
      onSaved(s);
      setDays(String(s.keep_days));
      onToast(msg);
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }
  async function toggle(on: boolean) {
    if (!on && !(await confirmAsk(t('Änderungen nicht mehr protokollieren? Alle bisherigen Einträge werden sofort gelöscht.')))) return;
    await save({ enabled: on }, on ? t('Änderungsprotokoll eingeschaltet') : t('Änderungsprotokoll ausgeschaltet'));
  }
  const n = Number(days);
  const valid = Number.isInteger(n) && n >= log.keep_min && n <= log.keep_max;
  return (
    <section className="card settings-section" id="einstellungen-aenderungsprotokoll" aria-labelledby="changes-settings-title">
      <h3 id="changes-settings-title">{t('Änderungsprotokoll')}</h3>
      <label className="toggle">
        <input type="checkbox" checked={log.enabled} disabled={busy} onChange={(e) => void toggle(e.target.checked)} />
        <span>{t('Änderungen protokollieren (wer, wann, was, mit alten und neuen Werten)')}</span>
      </label>
      <form
        className="change-keep"
        onSubmit={(e) => {
          e.preventDefault();
          if (valid && n !== log.keep_days)
            void save({ keep_days: n }, tn('Einträge werden nach {count} Tag gelöscht', 'Einträge werden nach {count} Tagen gelöscht', n));
        }}
      >
        <label className="field">
          <span>{t('Einträge löschen nach (Tage, {min} bis {max})', { min: log.keep_min, max: log.keep_max })}</span>
          <input
            type="number"
            inputMode="numeric"
            min={log.keep_min}
            max={log.keep_max}
            value={days}
            onChange={(e) => setDays(e.target.value)}
          />
        </label>
        <button type="submit" className="btn btn-secondary" disabled={busy || !valid || n === log.keep_days}>
          {t('Frist speichern')}
        </button>
      </form>
      <p className="small muted">
        {t(
          'Ältere Einträge löscht die App jeden Tag, eine kürzere Frist sofort. Das Protokoll enthält persönliche Angaben und kommt nicht in die Datensicherung. Bitte nennt es in eurer Datenschutzerklärung.',
        )}
      </p>
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
    </section>
  );
}
