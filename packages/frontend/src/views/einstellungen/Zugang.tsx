import { useState } from 'react';
import { t } from '../../i18n';
import { api, applyRegistration, registrationRoles } from '../../api';
import { ErrorBox, Loading, useAsync } from '../../ui';
import { AiTokenList, McpUrl } from '../../aiAccess';

/**
 * Zugang beantragen (Issue #314): ein- und ausschalten, Rolle, die beim Freigeben vorgeschlagen ist, Link zum Weitergeben.
 * Ohne Mailversand geht es auch; dann bestätigt niemand seine Adresse, und das Ergebnis sieht die Person beim Anmelden.
 */
/**
 * Zugang für KI-Assistenten (Plan „MCP-Server“): Schalter (Vorgabe aus), Adresse zum Eintragen und alle Zugänge zum
 * Entfernen. Aus heißt: Kein Zugang gilt, und es wird keiner ausgestellt; die Zugänge bleiben.
 */
export function AiAccessSection({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(() => api.adminAiAccess(), [], 'admin/ai-access');
  const [busy, setBusy] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const s = data!;

  async function toggle(enabled: boolean) {
    setBusy(true);
    setSaveError(null);
    try {
      await api.setAiAccess(enabled);
      // Neu laden: Ob die Anmeldung per OAuth geht, hängt am Schalter
      setData(await api.adminAiAccess());
      onToast(enabled ? t('Zugang für KI-Assistenten: an') : t('Zugang für KI-Assistenten: aus'));
    } catch (err) {
      setSaveError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <section className="card settings-section stack" id="einstellungen-ki-zugang">
        <h3>{t('KI-Assistenten')}</h3>
        <label className="toggle">
          <input type="checkbox" checked={s.enabled} disabled={busy} onChange={(e) => void toggle(e.target.checked)} />
          <span>{t('Angemeldete können einen KI-Assistenten (z. B. Claude) mit der App verbinden')}</span>
        </label>
        <p className="small muted">
          {t(
            'Der KI-Assistent handelt mit den Rechten der Person, die ihn verbindet, und darf nur lesen oder auch ändern, wie sie es beim Verbinden wählt. Änderungen stehen im Änderungsprotokoll mit dem Namen des Programms.',
          )}
        </p>
        {s.enabled && <McpUrl access={s} onToast={onToast} />}
        {saveError && (
          <p className="form-error" role="alert">
            {saveError}
          </p>
        )}
      </section>
      <section className="settings-section stack">
        <h3>{t('Verbundene KI-Assistenten')}</h3>
        <AiTokenList
          tokens={s.tokens}
          onToast={onToast}
          onRevoke={async (id) => {
            await api.revokeAiAccess(id);
            setData({ ...s, tokens: s.tokens.filter((x) => x.id !== id) });
          }}
        />
      </section>
    </>
  );
}

export function RegistrationSection({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(() => api.registrationSettings(), [], 'admin/registration');
  const [busy, setBusy] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const s = data!;
  const roles = registrationRoles();

  async function save(change: { enabled?: boolean; default_role?: string }) {
    setBusy(true);
    setSaveError(null);
    try {
      const next = await api.setRegistrationSettings(change);
      setData(next);
      applyRegistration(next.enabled);
      onToast(t('Gespeichert'));
    } catch (err) {
      setSaveError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="card settings-section" id="einstellungen-zugang">
      <h3>{t('Zugang beantragen')}</h3>
      <label className="toggle">
        <input type="checkbox" checked={s.enabled} disabled={busy} onChange={(e) => save({ enabled: e.target.checked })} />
        <span>{t('Personen können selbst einen Zugang beantragen')}</span>
      </label>
      {roles.length > 1 && (
        <label className="field">
          <span>{t('Vorgeschlagene Rolle beim Freigeben')}</span>
          <select value={s.default_role} disabled={busy} onChange={(e) => save({ default_role: e.target.value })}>
            {roles.map((r) => (
              <option key={r.key} value={r.key}>
                {r.label}
              </option>
            ))}
          </select>
        </label>
      )}
      <p className="small muted">
        {s.email_confirmation
          ? t(
              'Der Mailversand ist eingerichtet: Wer einen Zugang beantragt, bestätigt zuerst die E-Mail-Adresse und erfährt das Ergebnis per Mail.',
            )
          : t(
              'Ohne eingerichteten Mailversand (Einstellungen → E-Mail) wird die E-Mail-Adresse nicht geprüft. Das Ergebnis erfährt die Person, wenn sie sich anmeldet oder den Stand ihrer Anfrage prüft.',
            )}
      </p>
      {s.enabled && (
        <div className="field">
          <span>{t('Link zum Formular (zum Weitergeben)')}</span>
          <code className="settings-link-code">{s.link}</code>
          <button
            type="button"
            className="btn btn-secondary"
            onClick={() =>
              void navigator.clipboard?.writeText(s.link).then(
                () => onToast(t('Link kopiert')),
                () => onToast(t('Kopieren hat nicht geklappt')),
              )
            }
          >
            {t('Link kopieren')}
          </button>
        </div>
      )}
      {saveError && (
        <p className="form-error" role="alert">
          {saveError}
        </p>
      )}
    </section>
  );
}
