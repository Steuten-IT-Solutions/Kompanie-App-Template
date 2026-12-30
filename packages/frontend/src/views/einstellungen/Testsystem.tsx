import { useState } from 'react';
import { t } from '../../i18n';
import { api } from '../../api';
import { confirmAsk } from '../../ask';
import { ErrorBox, Loading, useAsync } from '../../ui';

/**
 * Einstellungen → Testsystem (nur eigenständige Version): Die App verschickt nichts und bekommt ein gekennzeichnetes Symbol.
 * Der Hinweis auf jeder Seite und das Symbol stehen in der App-Seite selbst, deshalb lädt die App nach dem Wechsel neu.
 */
export function TestSystemSection({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(() => api.testSystem(), [], 'admin/test-system');
  const [busy, setBusy] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;

  async function change(enabled: boolean) {
    const question = enabled
      ? t(
          'Diese App zum Testsystem machen? Sie verschickt dann an niemanden mehr E-Mails und Benachrichtigungen, auch nicht für „Passwort vergessen“. Was gerade auf den Versand wartet, wird verworfen.',
        )
      : t(
          'Testsystem ausschalten? Die App verschickt dann wieder E-Mails und Benachrichtigungen an alle Personen, die in ihr stehen, und ändert wieder Dateien in Google Drive. Nach dem Einspielen einer Sicherung sind das die echten Mitglieder.',
        );
    if (!(await confirmAsk(question, { okLabel: enabled ? t('Einschalten') : t('Ausschalten') }))) return;
    setBusy(true);
    setSaveError(null);
    try {
      setData(await api.setTestSystem(enabled));
      onToast(enabled ? t('Testsystem ist an.') : t('Testsystem ist aus.'));
      setTimeout(() => window.location.reload(), 800);
    } catch (err) {
      setSaveError((err as Error).message);
      setBusy(false);
    }
  }

  return (
    <section className="card settings-section stack" id="einstellungen-testsystem" aria-labelledby="test-system-title">
      <h3 id="test-system-title">{t('Testsystem')}</h3>
      <label className="toggle feature-toggle">
        <input type="checkbox" checked={data!.enabled} disabled={busy} onChange={(e) => void change(e.target.checked)} />
        <span>
          {t('Diese App ist ein Testsystem')}
          <span className="small muted feature-desc">
            {t(
              'Sie verschickt keine E-Mails und Benachrichtigungen, ändert nichts in Google Drive und zeigt oben auf jeder Seite einen Hinweis. Das App-Symbol trägt einen roten Streifen „TEST“.',
            )}
          </span>
        </span>
      </label>
      {saveError && (
        <p className="form-error" role="alert">
          {saveError}
        </p>
      )}
      <p className="small muted">
        {t(
          'Der Schalter gilt nur für diese Installation: Eine eingespielte Sicherung ändert ihn nicht, und eine Sicherung von hier trägt ihn nicht in eine andere App.',
        )}
      </p>
      <p className="small muted">
        {t(
          'Ist die App schon auf dem Handy installiert, übernimmt Android das Symbol erst nach einiger Zeit. Auf dem iPhone die App vom Home-Bildschirm entfernen und neu hinzufügen.',
        )}
      </p>
    </section>
  );
}
