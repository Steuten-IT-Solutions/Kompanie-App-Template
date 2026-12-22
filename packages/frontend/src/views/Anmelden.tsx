import { useState, type FormEvent } from 'react';
import { api, ApiError, config } from '../api';
import brand from '../generated/brand';
import logoUrl from '../generated/logo.png';
import { LegalLinks } from '../legal';
import { navigate } from '../router';
import { withLoginParam } from '../loginRepair';
import { t } from '../i18n';
import { CodeInput } from '../secondFactor';

/** Anmeldeformular der eigenständigen Version (bei WordPress geht es zu wp-login.php). */
export default function Anmelden() {
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [remember, setRemember] = useState(true);
  // Zweiter Faktor: null, solange der Server keinen Code verlangt
  const [code, setCode] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    if (!username.trim() || !password) return setError(t('Bitte Benutzername und Passwort eingeben.'));
    setBusy(true);
    try {
      await api.login(username.trim(), password, remember, code?.trim());
      // Neu laden, damit die App mit der Anmeldung startet. Mit ?anmeldung=1: Fehlt die Anmeldung danach, kam das
      // Cookie auf dem Gerät nicht an (loginRepair.ts).
      window.location.href = withLoginParam(config?.appUrl ?? './', '1', window.location.href);
    } catch (err) {
      if (err instanceof ApiError && err.code === 'second_factor_required') setCode('');
      else setError((err as Error).message);
      setBusy(false);
    }
  }

  if (code !== null) {
    return (
      <form className="form card login" onSubmit={submit}>
        <img src={logoUrl} alt="" className="login-logo" />
        <h2>{brand.name}</h2>
        <p>{t('Dein Passwort stimmt. Gib jetzt den Code aus deiner Authenticator-App ein.')}</p>
        <label className="field">
          <span>{t('Code')}</span>
          <CodeInput value={code} onChange={setCode} autoFocus />
        </label>
        {error && (
          <p className="form-error" role="alert">
            {error}
          </p>
        )}
        <button className="btn btn-block" type="submit" disabled={busy}>
          {busy ? t('Meldet an …') : t('Anmelden')}
        </button>
        <p className="muted small">
          {t(
            'Handy nicht zur Hand? Gib einen deiner Ersatzcodes ein. Hast du keinen mehr, kann ein anderer Admin den zweiten Faktor zurücksetzen.',
          )}
        </p>
        <button
          type="button"
          className="btn btn-link"
          onClick={() => {
            setCode(null);
            setPassword('');
            setError(null);
          }}
        >
          {t('Zurück')}
        </button>
      </form>
    );
  }

  return (
    <form className="form card login" onSubmit={submit}>
      <img src={logoUrl} alt="" className="login-logo" />
      <h2>{brand.name}</h2>
      <label className="field">
        <span>{t('Benutzername')}</span>
        <input
          type="text"
          name="username"
          autoComplete="username"
          autoCapitalize="none"
          autoCorrect="off"
          value={username}
          onChange={(e) => setUsername(e.target.value)}
          required
        />
      </label>
      <label className="field">
        <span>{t('Passwort')}</span>
        <input
          type="password"
          name="password"
          autoComplete="current-password"
          value={password}
          onChange={(e) => setPassword(e.target.value)}
          required
        />
      </label>
      <label className="toggle">
        <input type="checkbox" checked={remember} onChange={(e) => setRemember(e.target.checked)} />
        {t('Angemeldet bleiben')}
      </label>
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      <button className="btn btn-block" type="submit" disabled={busy}>
        {busy ? t('Meldet an …') : t('Anmelden')}
      </button>
      {config?.passwordReset ? (
        <p className="muted small">
          <button type="button" className="btn btn-link inline-link" onClick={() => navigate('passwort')}>
            {t('Passwort vergessen?')}
          </button>
        </p>
      ) : (
        <p className="muted small">{t('Passwort vergessen? Bitte bei einem Admin melden – er kann ein neues Startpasswort erzeugen.')}</p>
      )}
      {config?.registration && (
        <p className="muted small">
          {t('Noch keinen Zugang?')}{' '}
          <button type="button" className="btn btn-link inline-link" onClick={() => navigate('registrieren')}>
            {t('Zugang beantragen')}
          </button>
        </p>
      )}
      <LegalLinks />
    </form>
  );
}
