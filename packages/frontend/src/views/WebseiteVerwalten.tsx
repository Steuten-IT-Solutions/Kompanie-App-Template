import { useState } from 'react';
import { api, type WebsiteSettings } from '../api';
import { t } from '../i18n';
import { ErrorBox, Loading, useAsync } from '../ui';
import { WebsitePagesForm } from './WebseiteSeiten';

/**
 * Verwaltung → Einrichtungen → Webseite (Issue #273, manage_website): Einstiegsdatei im Ordner über der App anlegen,
 * Startseite, weitere Seiten mit Adresse und Menü, Impressum und Datenschutz wählen. Die Webseite selbst rendert der Server.
 */
export function WebsiteAdmin({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(() => api.website(), [], 'website');
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  if (error) return <ErrorBox message={error} onRetry={reload} />;
  if (loading && !data) return <Loading shape="form" />;
  if (!data) return null;
  const site = data;

  async function run(action: () => Promise<WebsiteSettings>, msg: string) {
    setBusy(true);
    setFormError(null);
    try {
      setData(await action());
      onToast(msg);
    } catch (e) {
      setFormError((e as Error).message);
    } finally {
      setBusy(false);
    }
  }

  const entry = site.entry;
  const canInstall = entry.state === 'missing' || entry.state === 'outdated';

  return (
    <div className="stack">
      <section className="card settings-section">
        <h3>{t('Adresse')}</h3>
        <p>{entry.message}</p>
        {canInstall && (
          <button className="btn" disabled={busy} onClick={() => void run(() => api.installWebsiteEntry(), t('Einstiegsdatei angelegt'))}>
            {t('Einstiegsdatei anlegen')}
          </button>
        )}
        {entry.state === 'not_writable' && (
          <>
            <p className="muted small">{t('Inhalt der Datei index.php im Ordner über „{folder}“:', { folder: entry.folder })}</p>
            <pre className="small payload">{entry.content}</pre>
          </>
        )}
        {entry.state === 'installed' && site.url && (
          <a className="btn btn-secondary" href={site.url} target="_blank" rel="noopener noreferrer">
            {t('Webseite öffnen')}
          </a>
        )}
        {entry.state === 'installed' && !site.addresses.short && (
          <>
            <p className="muted small">
              {t(
                'Kurze Adressen wie „/ueber-uns“ gehen auf diesem Server noch nicht. Die Seiten sind unter Adressen wie „/?page=ueber-uns“ erreichbar.',
              )}
            </p>
            {(site.addresses.state === 'other' || site.addresses.state === 'not_writable') && (
              <details className="stack">
                <summary>{t('Kurze Adressen von Hand einrichten')}</summary>
                <p className="muted small">
                  {t(
                    'Diese Zeilen in die Datei .htaccess im Ordner über „{folder}“ eintragen und danach auf „Kurze Adressen prüfen“ tippen:',
                    {
                      folder: entry.folder,
                    },
                  )}
                </p>
                <pre className="small payload">{site.addresses.content}</pre>
              </details>
            )}
            <button
              className="btn btn-secondary"
              disabled={busy}
              onClick={() => void run(() => api.setUpWebsiteAddresses(), t('Kurze Adressen geprüft'))}
            >
              {t('Kurze Adressen prüfen')}
            </button>
          </>
        )}
      </section>

      {!site.pages_enabled || (site.pages.length === 0 && site.site_pages.length === 0) ? (
        <section className="card settings-section">
          <h3>{t('Startseite')}</h3>
          <p className="muted">
            {!site.pages_enabled
              ? t('Die Webseite zeigt eure Seiten. Bitte zuerst unter Einstellungen → Bereiche die Seiten einschalten.')
              : t(
                  'Es gibt noch keine Seite, die für alle sichtbar ist. Bitte unter Verwaltung → Seiten eine anlegen und bei „Für wen?“ „Alle, auch ohne Anmeldung“ wählen.',
                )}
          </p>
        </section>
      ) : (
        <WebsitePagesForm site={site} busy={busy} onSave={(data) => run(() => api.updateWebsite(data), t('Webseite gespeichert'))} />
      )}

      {formError && (
        <p className="form-error" role="alert">
          {formError}
        </p>
      )}
    </div>
  );
}
