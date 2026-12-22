import { useState, type FormEvent } from 'react';
import { t, tn } from '../../i18n';
import { api, type MailSettings } from '../../api';
import { EmailField, ErrorBox, Loading, useAsync } from '../../ui';
import { normalizeEmail } from '../../email';
import { formatBytes } from '../../format';

/**
 * E-Mail (Issue #172): Kompanieadresse (Absender) und SMTP des Mailservers, Verbindung prüfen, Testmail, Versand in
 * Portionen. Das Passwort zeigt der Server nie an; leer lassen behält es.
 */
export function MailSection({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(() => api.mailSettings(), [], 'admin/mail');
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  return <MailForm key={JSON.stringify(data)} settings={data!} onSaved={setData} onToast={onToast} />;
}

function MailForm({
  settings,
  onSaved,
  onToast,
}: {
  settings: MailSettings;
  onSaved: (s: MailSettings) => void;
  onToast: (msg: string) => void;
}) {
  const [form, setForm] = useState({
    from: settings.from,
    from_name: settings.from_name,
    host: settings.host,
    port: String(settings.port || 587),
    secure: settings.secure,
    user: settings.user,
    password: '',
    batch_size: String(settings.batch_size),
    batch_pause: String(settings.batch_pause),
  });
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<{ ok: boolean; text: string } | null>(null);
  const [testTo, setTestTo] = useState('');
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [k]: e.target.value });

  async function run<T>(action: () => Promise<T>, done: (r: T) => void) {
    setBusy(true);
    setMessage(null);
    try {
      done(await action());
    } catch (err) {
      setMessage({ ok: false, text: (err as Error).message });
    } finally {
      setBusy(false);
    }
  }

  function save(e: FormEvent) {
    e.preventDefault();
    const { password, port, batch_size, batch_pause, ...rest } = form;
    void run(
      () =>
        api.updateMailSettings({
          ...rest,
          from: normalizeEmail(rest.from),
          port: Number(port),
          batch_size: Number(batch_size),
          batch_pause: Number(batch_pause),
          ...(password !== '' ? { password } : {}),
        }),
      (s) => {
        onSaved(s);
        onToast(t('Gespeichert'));
      },
    );
  }

  return (
    <form className="card settings-section form" id="einstellungen-email" onSubmit={save}>
      <h3>{t('E-Mail')}</h3>
      {settings.unavailable && (
        <p className="form-error" role="alert">
          {settings.unavailable}
        </p>
      )}
      <EmailField
        label={t('Kompanieadresse (Absender)')}
        className="mail-from"
        value={form.from}
        onChange={(from) => setForm({ ...form, from })}
        placeholder={t('info@beispiel.de')}
      />
      <label className="field">
        <span>{t('Absendername')}</span>
        <input type="text" value={form.from_name} onChange={set('from_name')} placeholder={settings.from_name_default} />
      </label>
      <label className="field">
        <span>{t('Mailserver (SMTP)')}</span>
        <input
          type="text"
          className="mail-host"
          value={form.host}
          onChange={set('host')}
          placeholder={t('smtp.beispiel.de')}
          autoComplete="off"
        />
      </label>
      <div className="field-row">
        <label className="field">
          <span>Port</span>
          <input type="number" min={1} max={65535} value={form.port} onChange={set('port')} />
        </label>
        <label className="field">
          <span>{t('Verschlüsselung')}</span>
          <select value={form.secure} onChange={(e) => setForm({ ...form, secure: e.target.value as MailSettings['secure'] })}>
            <option value="starttls">{t('STARTTLS (meist Port 587)')}</option>
            <option value="ssl">{t('SSL/TLS (meist Port 465)')}</option>
            <option value="none">{t('keine')}</option>
          </select>
        </label>
      </div>
      <label className="field">
        <span>{t('Benutzername')}</span>
        <input type="text" value={form.user} onChange={set('user')} autoComplete="off" />
      </label>
      <label className="field">
        <span>{settings.password_set ? t('Passwort (gespeichert – leer lassen, um es zu behalten)') : t('Passwort')}</span>
        <input type="password" value={form.password} onChange={set('password')} autoComplete="new-password" />
      </label>
      <details>
        <summary>{t('Versand in Portionen')}</summary>
        <div className="field-row">
          <label className="field">
            <span>{t('Mails je Portion')}</span>
            <input type="number" min={0} value={form.batch_size} onChange={set('batch_size')} />
          </label>
          <label className="field">
            <span>{t('Pause (Minuten)')}</span>
            <input type="number" min={0} value={form.batch_pause} onChange={set('batch_pause')} />
          </label>
        </div>
      </details>
      <button className="btn btn-block" type="submit" disabled={busy}>
        {t('Speichern')}
      </button>
      {settings.configured && (
        <>
          <div className="button-row">
            <button
              type="button"
              className="btn btn-secondary mail-check"
              disabled={busy}
              onClick={() =>
                void run(
                  () => api.checkMail(),
                  (r) => {
                    onSaved(r.settings);
                    setMessage({ ok: r.ok, text: r.message + (r.ok ? ` ${maxSizeText(r.size)}` : '') });
                  },
                )
              }
            >
              {t('Verbindung prüfen')}
            </button>
          </div>
          <EmailField label={t('Testmail an (leer: deine eigene Adresse)')} value={testTo} onChange={setTestTo} />
          <button
            type="button"
            className="btn btn-secondary mail-test"
            disabled={busy}
            onClick={() =>
              void run(
                () => api.testMail(normalizeEmail(testTo) || undefined),
                (r) => setMessage({ ok: r.sent, text: r.message }),
              )
            }
          >
            {t('Testmail senden')}
          </button>
        </>
      )}
      {message && (
        <p className={message.ok ? 'small mail-result' : 'form-error mail-result'} role={message.ok ? 'status' : 'alert'}>
          {message.text}
        </p>
      )}
      <p className="small muted">
        {settings.server_max_size
          ? maxSizeText(settings.server_max_size)
          : t('Der Mailserver hat noch keine Höchstgröße für Mails gemeldet.')}
        {settings.pending > 0 &&
          ` ${tn('{count} Mail wartet auf den Versand.', '{count} Mails warten auf den Versand.', settings.pending)}`}
      </p>
    </form>
  );
}

function maxSizeText(size: number | null): string {
  return size
    ? t('Der Mailserver nimmt Mails bis {size} an (Bilder eingerechnet).', { size: formatBytes(size) })
    : t('Der Mailserver meldet keine Höchstgröße.');
}
