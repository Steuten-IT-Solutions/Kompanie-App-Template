import { useState } from 'react';
import { t, tn } from '../../i18n';
import { api, config, type PushAdmin } from '../../api';
import { ErrorBox, Loading, useAsync } from '../../ui';
import { formatUntil } from '../../format';
import { HourOptions } from './gemeinsam';

const devicesText = (n: number): string => (n === 0 ? t('an kein Gerät') : tn('an {count} Gerät', 'an {count} Geräte', n));

/** Zuletzt verschickt je Art, dazu zuletzt vom Push-Dienst angenommen bzw. abgelehnt; nichts, solange noch nichts verschickt wurde. */
function PushLog({ log }: { log: PushAdmin['log'] }) {
  if (log.types.length === 0 && !log.accepted && !log.rejected) return null;
  return (
    <div className="push-log">
      <h4>{t('Zuletzt verschickt')}</h4>
      {log.types.length > 0 && (
        <ul className="small muted">
          {log.types.map((x) => (
            <li key={x.type}>
              {x.label} – {formatUntil(x.at)}, {devicesText(x.devices)}
            </li>
          ))}
        </ul>
      )}
      {log.accepted && (
        <p className="small muted">
          {t('Zuletzt vom Push-Dienst angenommen: {time} ({messages}).', {
            time: formatUntil(log.accepted.at),
            messages: tn('{count} Nachricht', '{count} Nachrichten', log.accepted.count),
          })}
        </p>
      )}
      {log.rejected && (
        <p className="small muted">
          {t('Zuletzt vom Push-Dienst abgelehnt: {time} ({messages}, {reason}).', {
            time: formatUntil(log.rejected.at),
            messages: tn('{count} Nachricht', '{count} Nachrichten', log.rejected.count),
            reason: log.rejected.reason,
          })}
        </p>
      )}
    </div>
  );
}

/**
 * Benachrichtigungen: wie viele Geräte angemeldet sind und wann die Erinnerung an Termine am nächsten Tag kommt. Ob und ab
 * wann am Geburtstag benachrichtigt wird, steht bei den Geburtstagen (BirthdayNotify, Issue #348).
 */
export function PushSettings({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(() => api.pushAdmin(), [], 'admin/push');
  const [busy, setBusy] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const p = data!;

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
    <section className="card settings-section" id="einstellungen-benachrichtigungen">
      <h3>{t('Benachrichtigungen')}</h3>
      {p.supported ? (
        <p className="small muted">
          {t('{devices} angemeldet ({accounts}, {guests}).', {
            devices: tn('{count} Gerät', '{count} Geräte', p.devices),
            accounts: tn('{count} Konto', '{count} Konten', p.accounts),
            guests: tn('{count} Gast', '{count} Gäste', p.guests),
          })}
          {p.queued > 0 && ` ${tn('{count} Nachricht wartet auf den Versand.', '{count} Nachrichten warten auf den Versand.', p.queued)}`}
        </p>
      ) : config?.testCopy ? (
        <p className="small muted">{t('Diese App ist ein Testsystem und verschickt keine Benachrichtigungen.')}</p>
      ) : (
        <p className="small" role="alert">
          {t(
            'Der Server kann keine Benachrichtigungen senden. Es fehlt: {missing}. Dein Hoster kann das in den PHP-Einstellungen einschalten.',
            {
              missing: p.missing.join(', '),
            },
          )}
        </p>
      )}
      <label className="field">
        <span>{t('Erinnerung an Termine am nächsten Tag ab')}</span>
        <select value={p.reminderHour} disabled={busy} onChange={(e) => save(() => api.setPushReminderHour(Number(e.target.value)))}>
          <HourOptions />
        </select>
      </label>
      <PushLog log={p.log} />
      {saveError && (
        <p className="form-error" role="alert">
          {saveError}
        </p>
      )}
      <p className="small muted">
        {t('Jede Person wählt auf ihrem Gerät selbst, worüber sie benachrichtigt wird (Meins → Konto → Benachrichtigungen).')}
      </p>
    </section>
  );
}
