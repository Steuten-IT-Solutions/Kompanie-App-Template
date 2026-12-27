import { useState } from 'react';
import { api, config, type OAuthRequest } from '../api';
import { SCOPE_LABELS } from '../aiAccess';
import { t } from '../i18n';
import { ErrorBox, Loading, useAsync } from '../ui';

/**
 * Anmeldung eines KI-Assistenten (Plan „MCP-Server“, #/ki-zugang/<Schlüssel>): Der Server leitet nach /oauth/authorize
 * hierher. Die angemeldete Person sieht Programm, Ziel der Antwort und Umfang, wählt „Nur lesen“ oder „Lesen und ändern“
 * (höchstens das Erbetene; bei einem Programm ohne geprüfte Herkunft anfangs „Nur lesen“), hakt die Bereiche an, auf die der Assistent zugreifen darf (anfangs alle), und stimmt zu
 * oder lehnt ab; danach geht es zurück zum Programm. Der Server prüft die Bereiche bei jeder Anfrage selbst.
 */
export default function KiZugang({ requestKey }: { requestKey: string }) {
  const { data, error, loading } = useAsync<OAuthRequest>(() => api.oauthRequest(requestKey), [requestKey]);
  const [scope, setScope] = useState<'read' | 'write' | null>(null);
  // Abgewählte Bereiche (so sind neu angebotene Bereiche von selbst angehakt)
  const [off, setOff] = useState<Set<string>>(new Set());
  const [busy, setBusy] = useState(false);
  const [decideError, setDecideError] = useState<string | null>(null);

  if (loading && !data) return <Loading shape="form" />;
  if (error || !data) return <ErrorBox message={error ?? t('Diese Anfrage ist abgelaufen. Bitte im KI-Assistenten neu verbinden.')} />;
  // Ohne Adresse des Programms (client_host) hat es sich selbst angemeldet: Name frei gewählt, nur das Ziel ist sicher.
  const unverified = !data.client_host;
  const chosen = scope ?? (unverified ? 'read' : data.scope);
  const scopes: ('read' | 'write')[] = data.scope === 'write' ? ['read', 'write'] : ['read'];
  const areas = data.areas ?? [];
  const chosenAreas = areas.filter((a) => !off.has(a.key)).map((a) => a.key);
  // Ältere Server ohne Bereiche: keine Häkchen, keine Auswahl mitschicken
  const noArea = data.areas !== undefined && areas.length > 0 && chosenAreas.length === 0;

  function toggleArea(key: string, on: boolean) {
    setOff((prev) => {
      const next = new Set(prev);
      if (on) next.delete(key);
      else next.add(key);
      return next;
    });
  }

  async function decide(approve: boolean) {
    setBusy(true);
    setDecideError(null);
    try {
      const res = await api.decideOAuthRequest(
        requestKey,
        approve,
        approve ? chosen : undefined,
        approve && data?.areas !== undefined ? chosenAreas : undefined,
      );
      // Zurück zum Programm (eine andere Seite): Der Knopf bleibt gesperrt, bis sie lädt.
      window.location.assign(res.redirect);
    } catch (err) {
      setDecideError((err as Error).message);
      setBusy(false);
    }
  }

  return (
    <section className="card form ai-consent stack">
      <h2>{t('KI-Assistent verbinden')}</h2>
      <p>
        {t('„{client}“ möchte als {name} auf {installation} zugreifen, mit deinen Rechten.', {
          client: data.client || data.client_host,
          name: config?.user?.name ?? '',
          installation: data.installation,
        })}
      </p>
      {unverified ? (
        <div className="ai-consent-unverified">
          <p>{t('Den Namen hat das Programm selbst angegeben, er ist nicht geprüft. Der Zugang geht an:')}</p>
          <p className="ai-consent-host">{data.redirect_host}</p>
          <p>{t('Kennst du diese Adresse nicht, lehne ab.')}</p>
        </div>
      ) : (
        <p className="muted small">
          {data.client_host === data.redirect_host
            ? t('Programm von {host}.', { host: data.client_host })
            : t('Programm von {host}, die Antwort geht an {redirect}.', { host: data.client_host, redirect: data.redirect_host })}
        </p>
      )}
      {scopes.length > 1 ? (
        <div className="field" role="radiogroup" aria-label={t('Was darf der KI-Assistent?')}>
          <span>{t('Was darf der KI-Assistent?')}</span>
          {scopes.map((s) => (
            <label key={s} className="toggle">
              <input type="radio" name="ai-scope" checked={chosen === s} disabled={busy} onChange={() => setScope(s)} />
              <span>{SCOPE_LABELS[s]}</span>
            </label>
          ))}
        </div>
      ) : (
        <p>{t('Der KI-Assistent darf nur lesen.')}</p>
      )}
      {areas.length > 0 && (
        <fieldset className="field ai-consent-areas">
          <legend>{t('Worauf darf der KI-Assistent zugreifen?')}</legend>
          <p className="muted small">{t('Nur, soweit du es mit deinen Rechten in der App auch darfst.')}</p>
          <div className="ai-consent-area-actions">
            <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => setOff(new Set())}>
              {t('Alle')}
            </button>
            <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => setOff(new Set(areas.map((a) => a.key)))}>
              {t('Keine')}
            </button>
          </div>
          {areas.map((a) => (
            <label key={a.key} className="toggle">
              <input type="checkbox" checked={!off.has(a.key)} disabled={busy} onChange={(e) => toggleArea(a.key, e.target.checked)} />
              <span>{a.label}</span>
            </label>
          ))}
        </fieldset>
      )}
      <p className="muted small">
        {t(
          'Nur verbinden, wenn du die Verbindung gerade selbst im KI-Assistenten gestartet hast. Entfernen kannst du den Zugang jederzeit unter Meins → Konto.',
        )}
      </p>
      {decideError && (
        <p className="form-error" role="alert">
          {decideError}
        </p>
      )}
      {noArea && <p className="form-error">{t('Bitte mindestens einen Bereich anhaken.')}</p>}
      <button type="button" className="btn btn-block" disabled={busy || noArea} onClick={() => void decide(true)}>
        {t('Erlauben')}
      </button>
      <button type="button" className="btn btn-secondary btn-block" disabled={busy} onClick={() => void decide(false)}>
        {t('Ablehnen')}
      </button>
    </section>
  );
}
