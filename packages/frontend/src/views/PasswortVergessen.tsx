import { useState, type FormEvent } from 'react';
import { api, toLogin } from '../api';
import { t } from '../i18n';
import { navigate } from '../router';

/** Kürzestes Passwort (wie Passwords::MIN_LENGTH im Server) */
const MIN_LENGTH = 8;

/** „Passwort vergessen“: Link per Mail anfordern (#/passwort), mit dem Link ein neues Passwort festlegen (#/passwort/<token>). */
export default function PasswortVergessen({ token }: { token?: string }) {
  return token ? <NewPassword key={token} token={token} /> : <RequestLink />;
}

function RequestLink() {
  const [username, setUsername] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [sent, setSent] = useState(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    if (!username.trim()) return setError(t('Bitte Benutzername oder E-Mail-Adresse eingeben.'));
    setBusy(true);
    try {
      await api.requestPasswordReset(username.trim());
      setSent(true);
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  if (sent) {
    return (
      <div className="card stack" role="status">
        <h2 className="section-title">{t('Schau in dein Postfach')}</h2>
        <p>
          {t(
            'Gibt es zu deiner Eingabe ein Konto mit E-Mail-Adresse, bekommst du gleich eine Mail mit einem Link. Er gilt 60 Minuten. Schau auch im Spam-Ordner nach.',
          )}
        </p>
        <p className="muted small">
          {t('Kommt keine Mail, ist bei deinem Konto vielleicht keine E-Mail-Adresse eingetragen. Dann hilft dir ein Admin weiter.')}
        </p>
        <button type="button" className="btn btn-block" onClick={toLogin}>
          {t('Zur Anmeldung')}
        </button>
      </div>
    );
  }
  return (
    <form className="form card" onSubmit={submit}>
      <p>{t('Gib deinen Benutzernamen oder deine E-Mail-Adresse ein. Du bekommst einen Link, mit dem du ein neues Passwort festlegst.')}</p>
      <label className="field">
        <span>{t('Benutzername oder E-Mail-Adresse')}</span>
        <input
          type="text"
          name="username"
          autoComplete="username"
          autoCapitalize="none"
          autoCorrect="off"
          maxLength={190}
          value={username}
          onChange={(e) => setUsername(e.target.value)}
          required
        />
      </label>
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      <button className="btn btn-block" type="submit" disabled={busy}>
        {busy ? t('Sendet …') : t('Link anfordern')}
      </button>
    </form>
  );
}

function NewPassword({ token }: { token: string }) {
  const [password, setPassword] = useState('');
  const [repeat, setRepeat] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    if (password !== repeat) return setError(t('Die beiden Passwörter stimmen nicht überein.'));
    setBusy(true);
    try {
      await api.confirmPasswordReset(token, password);
      setDone(true);
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  if (done) {
    return (
      <div className="card stack" role="status">
        <h2 className="section-title">{t('Dein neues Passwort gilt')}</h2>
        <p>{t('Alle Geräte sind abgemeldet. Melde dich jetzt mit dem neuen Passwort an.')}</p>
        <button type="button" className="btn btn-block" onClick={toLogin}>
          {t('Zur Anmeldung')}
        </button>
      </div>
    );
  }
  return (
    <form className="form card" onSubmit={submit}>
      <h2 className="section-title">{t('Neues Passwort festlegen')}</h2>
      <label className="field">
        <span>{t('Neues Passwort (mind. {min} Zeichen)', { min: MIN_LENGTH })}</span>
        <input
          type="password"
          autoComplete="new-password"
          minLength={MIN_LENGTH}
          value={password}
          onChange={(e) => setPassword(e.target.value)}
          required
        />
      </label>
      <label className="field">
        <span>{t('Neues Passwort wiederholen')}</span>
        <input
          type="password"
          autoComplete="new-password"
          minLength={MIN_LENGTH}
          value={repeat}
          onChange={(e) => setRepeat(e.target.value)}
          required
        />
      </label>
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      <button className="btn btn-block" type="submit" disabled={busy}>
        {busy ? t('Speichert …') : t('Passwort speichern')}
      </button>
      {error && (
        <button type="button" className="btn btn-link" onClick={() => navigate('passwort')}>
          {t('Neuen Link anfordern')}
        </button>
      )}
    </form>
  );
}
