import { useState } from 'react';
import { t } from '../../i18n';
import { api, type SiteLink } from '../../api';
import { confirmAsk } from '../../ask';
import { dateFormat } from '../../format';
import { ErrorBox, Loading, useAsync } from '../../ui';

const day = dateFormat({ day: 'numeric', month: 'numeric', year: 'numeric' });
const time = dateFormat({ hour: '2-digit', minute: '2-digit' });

/**
 * Verbindung mit einer WordPress-Webseite (nur eigenständige Version): Plugin herunterladen, Code erstellen, lösen.
 * Verbunden wird im Plugin; die Seite erfährt es beim nächsten Laden.
 */
export function WordPressSection({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(() => api.siteLink(), [], 'admin/wordpress');
  const [code, setCode] = useState<{ code: string; expires: number } | null>(null);
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState<string | null>(null);
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const s = data!;

  async function run(action: () => Promise<void>) {
    setBusy(true);
    setActionError(null);
    try {
      await action();
    } catch (err) {
      setActionError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  async function check() {
    await run(async () => {
      const now = await api.siteLink();
      setData(now);
      onToast(now.connected ? t('Verbunden') : t('Noch nicht verbunden'));
    });
  }

  async function disconnect() {
    const question = t(
      'Die Verbindung mit der Webseite lösen? Danach meldet die App wieder selbst an. Wer hier noch kein eigenes Passwort hat, braucht eines: über „Passwort vergessen“ oder von einem Admin.',
    );
    if (!(await confirmAsk(question, { okLabel: t('Verbindung lösen') }))) return;
    await run(async () => {
      setData(await api.disconnectSite());
      onToast(t('Verbindung gelöst'));
    });
  }

  const failed = actionError && (
    <p className="form-error" role="alert">
      {actionError}
    </p>
  );
  if (s.connected) {
    return (
      <Card>
        <p>{t('Verbunden mit {site} seit {date}.', { site: s.site ?? '', date: s.since ? day.format(new Date(s.since * 1000)) : '' })}</p>
        <p className="small muted">
          {t(
            'Alle melden sich auf der Webseite an, auch für die App. Neue Konten, Namen, E-Mail-Adressen und Passwörter gleichen beide von selbst ab.',
          )}
        </p>
        {failed}
        <button type="button" className="btn btn-secondary btn-block" disabled={busy} onClick={() => void disconnect()}>
          {t('Verbindung lösen')}
        </button>
      </Card>
    );
  }
  return (
    <Card>
      <p>
        {t(
          'Hat euer Verein eine Webseite mit WordPress, verbindet ein Plugin sie mit der App: Alle melden sich dann mit ihrem Benutzer der Webseite an, und die Webseite kann Termine, Galerie und Ämter aus der App zeigen.',
        )}
      </p>
      {!s.available ? (
        <p className="small muted">{t('Ein Testsystem lässt sich nicht mit WordPress verbinden.')}</p>
      ) : (
        <>
          <ol className="stack">
            <li>
              <PluginDownload site={s} />
            </li>
            <li>{t('In WordPress unter „Plugins → Neues Plugin hinzufügen → Plugin hochladen“ installieren und aktivieren.')}</li>
            <li>{t('Hier einen Code erstellen und in WordPress unter „Einstellungen → Kompanie-Verbindung“ einfügen.')}</li>
          </ol>
          {failed}
          {code && <Code code={code} onToast={onToast} onCheck={() => void check()} />}
          <button
            type="button"
            className={code ? 'btn btn-secondary btn-block' : 'btn btn-block'}
            disabled={busy}
            onClick={() => void run(async () => setCode(await api.createSiteLinkCode()))}
          >
            {code ? t('Neuen Code erstellen') : t('Code erstellen')}
          </button>
        </>
      )}
    </Card>
  );
}

function Card({ children }: { children: React.ReactNode }) {
  return (
    <section className="card settings-section stack" id="einstellungen-wordpress">
      <h3>{t('Webseite mit WordPress verbinden')}</h3>
      {children}
    </section>
  );
}

function PluginDownload({ site }: { site: SiteLink }) {
  if (!site.plugin) return <>{t('Das Plugin „Kompanie-Verbindung“ fehlt in dieser Installation.')}</>;
  return (
    <a className="btn btn-secondary btn-block" href={site.plugin} download>
      {t('Plugin „Kompanie-Verbindung“ herunterladen')}
    </a>
  );
}

function Code({
  code,
  onToast,
  onCheck,
}: {
  code: { code: string; expires: number };
  onToast: (msg: string) => void;
  onCheck: () => void;
}) {
  return (
    <div className="field">
      <span>{t('Code für das Plugin, gilt einmal und bis {time} Uhr', { time: time.format(new Date(code.expires * 1000)) })}</span>
      <code className="settings-link-code">{code.code}</code>
      <p className="small muted">{t('Gib ihn niemandem: Wer ihn hat, kann die App mit seiner eigenen Webseite verbinden.')}</p>
      <button
        type="button"
        className="btn btn-secondary"
        onClick={() =>
          void navigator.clipboard?.writeText(code.code).then(
            () => onToast(t('Code kopiert')),
            () => onToast(t('Kopieren hat nicht geklappt')),
          )
        }
      >
        {t('Code kopieren')}
      </button>
      <button type="button" className="btn btn-link" onClick={onCheck}>
        {t('In WordPress eingefügt? Verbindung prüfen')}
      </button>
    </div>
  );
}
