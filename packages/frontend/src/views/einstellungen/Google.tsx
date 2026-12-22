import { useEffect, useState, type FormEvent } from 'react';
import { t } from '../../i18n';
import { api } from '../../api';
import { confirmAsk } from '../../ask';
import { IconButton } from '../../icons';
import { type SectionProps, useSave, withPart } from './gemeinsam';

/** Kehrt der Admin von Google zurück (?google=1)? Liest den Parameter einmal und entfernt ihn aus der Adresse. */
function takeGoogleReturn(): boolean {
  const params = new URLSearchParams(window.location.search);
  if (!params.has('google')) return false;
  params.delete('google');
  const search = params.toString();
  // Den Stand des Verlaufseintrags behalten (router.ts: Kennung für die Scrollposition).
  window.history.replaceState(window.history.state, '', window.location.pathname + (search ? `?${search}` : '') + window.location.hash);
  return true;
}

/**
 * Google-Zugang für Galerie und Kalender: „Mit Google verbinden“ mit dem eigenen OAuth-Client der Installation,
 * darunter als Alternative das Dienstkonto. Nach „Speichern und mit Google verbinden“ geht es zu Google; Google leitet
 * an die Weiterleitungs-URI zurück, der Server danach hierher (?google=1) und das Ergebnis steht in last_result.
 */
export function GoogleAccess({ settings, onSaved, onToast }: SectionProps) {
  const g = settings.google;
  const [returned] = useState(takeGoogleReturn);
  const [clientId, setClientId] = useState(g.client_id);
  const [secret, setSecret] = useState('');
  const [key, setKey] = useState('');
  const [replaceKey, setReplaceKey] = useState(false);
  const [connecting, setConnecting] = useState(false);
  const [connectError, setConnectError] = useState<string | null>(null);
  const { busy, error, save, setError } = useSave(onSaved, onToast);
  // Ergebnis der Rückkehr von Google nur direkt danach zeigen (höchstens 15 Minuten alt).
  const result = returned && g.last_result && Date.now() / 1000 - g.last_result.at < 900 ? g.last_result : null;
  const showKeyField = !g.service_account_email || replaceKey;

  useEffect(() => {
    if (returned) document.getElementById('einstellungen-google')?.scrollIntoView({ block: 'start' });
  }, [returned]);

  async function connect(e: FormEvent) {
    e.preventDefault();
    if (!clientId.trim()) return setConnectError(t('Bitte die Client-ID eintragen.'));
    setConnecting(true);
    setConnectError(null);
    try {
      const { url } = await api.googleConnect(clientId.trim(), secret.trim());
      window.location.assign(url);
    } catch (err) {
      setConnectError((err as Error).message);
      setConnecting(false);
    }
  }

  async function disconnect() {
    if (
      !(await confirmAsk(
        t('Verbindung zu Google trennen? Galerie und Kalender lesen danach nur noch über ein Dienstkonto, falls hinterlegt.'),
      ))
    )
      return;
    setConnectError(null);
    try {
      onSaved(await api.googleDisconnect());
      onToast(t('Verbindung getrennt'));
    } catch (err) {
      setConnectError((err as Error).message);
    }
  }

  async function copy() {
    try {
      await navigator.clipboard.writeText(g.redirect_uri);
      onToast(t('Kopiert'));
    } catch {
      onToast(t('Bitte die Adresse markieren und kopieren.'));
    }
  }

  return (
    <section className="card settings-section" id="einstellungen-google">
      <h3>{t('Google-Zugang')}</h3>
      {result && (
        <p className={result.ok ? 'small' : 'form-error small'} role={result.ok ? 'status' : 'alert'}>
          {result.ok ? '✓ ' : ''}
          {result.message}
        </p>
      )}
      <div className="field">
        <span id="google-redirect-label">{t('Weiterleitungs-URI (im OAuth-Client bei Google eintragen)')}</span>
        {/* Kopieren als Symbol direkt neben dem Feld */}
        <div className="copy-field">
          <input
            type="text"
            readOnly
            aria-labelledby="google-redirect-label"
            value={g.redirect_uri}
            onFocus={(e) => e.currentTarget.select()}
          />
          <IconButton icon="copy" label={t('Adresse kopieren')} onClick={() => void copy()} />
        </div>
      </div>
      {g.connected ? (
        <div className="small">
          <p>
            ✓ {g.email ? withPart(t('Verbunden mit Google als {email}.'), <code>{g.email}</code>) : t('Verbunden mit Google.')}{' '}
            {g.calendar_access
              ? t('Es darf auch den Kalender lesen.')
              : t(
                  'Den Kalender darf es noch nicht lesen. Für einen privaten Kalender: Verbindung trennen und neu verbinden, dabei beide Häkchen setzen.',
                )}
            {g.write_access === false &&
              ` ${t('Google Drive darf es nur lesen. Damit Einreichungen und hochgeladene Bilder der Galerie in Drive landen: Verbindung trennen und neu verbinden, dabei das Häkchen für Google Drive setzen.')}`}
          </p>
          <div className="button-row">
            <button type="button" className="btn btn-link" onClick={disconnect}>
              {t('Verbindung trennen')}
            </button>
          </div>
        </div>
      ) : (
        <form className="form" onSubmit={connect}>
          <label className="field">
            <span>{t('Client-ID')}</span>
            <input
              type="text"
              autoComplete="off"
              spellCheck={false}
              placeholder="….apps.googleusercontent.com"
              value={clientId}
              onChange={(e) => setClientId(e.target.value)}
            />
          </label>
          <label className="field">
            <span>{t('Clientschlüssel (Client-Secret)')}</span>
            <input
              type="password"
              autoComplete="off"
              placeholder={g.client_secret_set && clientId.trim() === g.client_id ? t('gespeichert – leer lassen, um ihn zu behalten') : ''}
              value={secret}
              onChange={(e) => setSecret(e.target.value)}
            />
          </label>
          <button className="btn btn-block" type="submit" disabled={connecting}>
            {connecting ? t('Weiter zu Google …') : t('Speichern und mit Google verbinden')}
          </button>
        </form>
      )}
      {connectError && (
        <p className="form-error" role="alert">
          {connectError}
        </p>
      )}
      <details open={!!g.service_account_email && !g.connected}>
        <summary>{t('Alternative: Dienstkonto mit JSON-Schlüssel')}</summary>
        {g.service_account_email && (
          <div className="small">
            {t('Dienstkonto:')} <code>{g.service_account_email}</code>
            {g.connected ? ` ${t('(wird nicht genutzt, solange die Verbindung mit Google besteht)')}` : ''}
            <div className="button-row">
              <button type="button" className="btn btn-link" onClick={() => setReplaceKey(!replaceKey)}>
                {replaceKey ? t('Schlüssel behalten') : t('Schlüssel ersetzen')}
              </button>
              <button
                type="button"
                className="btn btn-link"
                onClick={async () => (await confirmAsk(t('Schlüssel des Dienstkontos entfernen?'))) && save({ drive_service_account: '' })}
              >
                {t('Schlüssel entfernen')}
              </button>
            </div>
          </div>
        )}
        {showKeyField && (
          <>
            <label className="field">
              <span>{g.service_account_email ? t('Neuer Schlüssel des Dienstkontos (JSON)') : t('Schlüssel des Dienstkontos (JSON)')}</span>
              <textarea
                rows={4}
                spellCheck={false}
                value={key}
                onChange={(e) => setKey(e.target.value)}
                placeholder='{"type": "service_account", …}'
              />
            </label>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={busy}
              onClick={() =>
                key.trim()
                  ? save({ drive_service_account: key.trim() }, () => {
                      setKey('');
                      setReplaceKey(false);
                    })
                  : setError(t('Bitte den Inhalt der JSON-Datei einfügen.'))
              }
            >
              {busy ? t('Speichert …') : t('Schlüssel speichern')}
            </button>
          </>
        )}
        {error && (
          <p className="form-error" role="alert">
            {error}
          </p>
        )}
      </details>
    </section>
  );
}
