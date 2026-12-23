import { Suspense, useState, type FormEvent } from 'react';
import { AccountCard } from './accountCard';
import { api, config, type SecondFactorSetup } from './api';
import { t, tn } from './i18n';
import { ErrorBox, lazyView, Loading, useAsync } from './ui';

const QrCode = lazyView(() => import('./QrCode'));

/** Eingabe für einen Einmalcode (oder Ersatzcode, dann auch Buchstaben). */
export function CodeInput({ value, onChange, autoFocus }: { value: string; onChange: (v: string) => void; autoFocus?: boolean }) {
  return (
    <input
      type="text"
      name="code"
      autoComplete="one-time-code"
      autoCapitalize="none"
      autoCorrect="off"
      spellCheck={false}
      maxLength={20}
      autoFocus={autoFocus}
      value={value}
      onChange={(e) => onChange(e.target.value)}
      required
    />
  );
}

/** Zweiter Faktor unter Meins → Konto (eigenständige Version, für alle Rollen): einrichten, Ersatzcodes, ausschalten. */
export function SecondFactorCard({ onToast }: { onToast: (msg: string) => void }) {
  return (
    <AccountCard title={t('Zweiter Faktor bei der Anmeldung')} className="second-factor-card" bodyClassName="stack">
      <SecondFactor onToast={onToast} />
    </AccountCard>
  );
}

function SecondFactor({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, reload } = useAsync(() => api.secondFactor(), []);
  const [setup, setSetup] = useState<SecondFactorSetup | null>(null);
  const [recovery, setRecovery] = useState<string[] | null>(null);
  if (recovery) {
    return (
      <RecoveryCodes
        codes={recovery}
        onDone={() => {
          setRecovery(null);
          reload();
        }}
      />
    );
  }
  if (error && !data) return <ErrorBox message={error} onRetry={reload} />;
  if (!data) return <Loading />;
  if (setup) {
    return (
      <ConfirmSetup
        setup={setup}
        onDone={(codes) => {
          setSetup(null);
          setRecovery(codes);
          onToast(t('Zweiter Faktor eingeschaltet'));
        }}
      />
    );
  }
  if (data.enabled) {
    return (
      <DisableForm
        left={data.recovery_left}
        onDone={() => {
          onToast(t('Zweiter Faktor ausgeschaltet'));
          reload();
        }}
      />
    );
  }
  return <StartForm onStart={setSetup} />;
}

/** Formular mit Fehlermeldung und gesperrtem Knopf, solange die Anfrage läuft. */
function useSubmit(action: () => Promise<void>) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  async function submit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setBusy(true);
    try {
      await action();
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }
  const message = error && (
    <p className="form-error" role="alert">
      {error}
    </p>
  );
  return { busy, message, submit };
}

function PasswordField({ value, onChange }: { value: string; onChange: (v: string) => void }) {
  return (
    <>
      {/* Verstecktes Benutzerfeld, damit Passwort-Manager das Konto zuordnen. */}
      <input type="text" name="username" autoComplete="username" value={config?.user?.login ?? ''} readOnly hidden />
      <label className="field">
        <span>{t('Aktuelles Passwort')}</span>
        <input type="password" autoComplete="current-password" value={value} onChange={(e) => onChange(e.target.value)} required />
      </label>
    </>
  );
}

function StartForm({ onStart }: { onStart: (setup: SecondFactorSetup) => void }) {
  const [password, setPassword] = useState('');
  const { busy, message, submit } = useSubmit(async () => onStart(await api.beginSecondFactor(password)));
  return (
    <form className="form" onSubmit={submit}>
      <p className="muted small">
        {t(
          'Mit dem zweiten Faktor reicht dein Passwort allein nicht mehr zum Anmelden: Die App fragt zusätzlich nach einem Code aus einer Authenticator-App auf deinem Handy. Das ist freiwillig.',
        )}
        {config?.user?.level === 'admin' && <> {t('Als Admin siehst und änderst du alles, deshalb ist er für dich besonders wichtig.')}</>}
      </p>
      <PasswordField value={password} onChange={setPassword} />
      {message}
      <button className="btn btn-block" type="submit" disabled={busy}>
        {t('Zweiten Faktor einrichten')}
      </button>
    </form>
  );
}

function ConfirmSetup({ setup, onDone }: { setup: SecondFactorSetup; onDone: (recovery: string[]) => void }) {
  const [code, setCode] = useState('');
  const { busy, message, submit } = useSubmit(async () => onDone((await api.confirmSecondFactor(code)).recovery_codes));
  return (
    <form className="form" onSubmit={submit}>
      <p>
        {t(
          '1. Scanne den QR-Code mit einer Authenticator-App, z. B. Google Authenticator, Microsoft Authenticator oder dem Passwort-Manager deines Handys.',
        )}
      </p>
      <Suspense fallback={<Loading chunk />}>
        <QrCode text={setup.uri} label={t('QR-Code für die Authenticator-App')} />
      </Suspense>
      <p className="small">
        <a href={setup.uri}>{t('Auf diesem Gerät in der Authenticator-App öffnen')}</a>
      </p>
      <p className="small">{t('Oder gib diesen Schlüssel von Hand ein:')}</p>
      <code className="settings-link-code" data-testid="second-factor-secret">
        {setup.secret.replace(/(.{4})(?=.)/g, '$1 ')}
      </code>
      <label className="field">
        <span>{t('2. Code aus der Authenticator-App')}</span>
        <CodeInput value={code} onChange={setCode} />
      </label>
      {message}
      <button className="btn btn-block" type="submit" disabled={busy}>
        {t('Einschalten')}
      </button>
    </form>
  );
}

function RecoveryCodes({ codes, onDone }: { codes: string[]; onDone: () => void }) {
  return (
    <div className="stack" role="status">
      <p>
        <strong>{t('Speichere diese Ersatzcodes jetzt, sie werden nur einmal angezeigt.')}</strong>{' '}
        {t('Mit einem Ersatzcode meldest du dich an, wenn du dein Handy nicht hast. Jeder gilt ein Mal.')}
      </p>
      <ul className="recovery-codes" data-testid="recovery-codes">
        {codes.map((c) => (
          <li key={c}>
            <code>{c}</code>
          </li>
        ))}
      </ul>
      <button type="button" className="btn btn-block" onClick={onDone}>
        {t('Ich habe sie gespeichert')}
      </button>
    </div>
  );
}

function DisableForm({ left, onDone }: { left: number; onDone: () => void }) {
  const [password, setPassword] = useState('');
  const [code, setCode] = useState('');
  const { busy, message, submit } = useSubmit(async () => {
    await api.disableSecondFactor(password, code);
    onDone();
  });
  return (
    <form className="form" onSubmit={submit}>
      <p>
        <strong>{t('Der zweite Faktor ist eingeschaltet.')}</strong>{' '}
        {tn('Du hast noch {count} Ersatzcode.', 'Du hast noch {count} Ersatzcodes.', left)}
      </p>
      <p className="muted small">{t('Neues Handy oder keine Ersatzcodes mehr? Schalte ihn hier aus und richte ihn danach neu ein.')}</p>
      <PasswordField value={password} onChange={setPassword} />
      <label className="field">
        <span>{t('Code aus der Authenticator-App oder Ersatzcode')}</span>
        <CodeInput value={code} onChange={setCode} />
      </label>
      {message}
      <button className="btn btn-danger btn-block" type="submit" disabled={busy}>
        {t('Zweiten Faktor ausschalten')}
      </button>
    </form>
  );
}
