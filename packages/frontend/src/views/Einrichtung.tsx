import { useEffect, useRef, useState } from 'react';
import { api, applyFeatures, config, refreshRoles, type AdminSettings, type Feature } from '../api';
import { navigate } from '../router';
import { ErrorBox, Loading, useAsync } from '../ui';
import { FeatureSwitches } from './einstellungen/Bereiche';
import { Gallery } from './einstellungen/Galerie';
import { GoogleAccess } from './einstellungen/Google';
import { Legal, News } from './einstellungen/Inhalte';
import { Calendar } from './einstellungen/Kalender';
import { MemberImport } from './MitgliederImport';
import { clearSetupStep, SetupAppearance, SetupLanguage, storedSetupStep } from './SetupBranding';
import { t } from '../i18n';

type Step = 'sprache' | 'aussehen' | 'bereiche' | 'kalender' | 'galerie' | 'news' | 'rechtliches' | 'mitglieder' | 'fertig';

/**
 * Einrichtungsassistent beim ersten Öffnen durch einen Admin. Beim gemeinsamen Paket (config.setupBranding) kommen Sprache,
 * Name, Logo und Farben zuerst (SetupBranding.tsx). Dann die Bereiche wählen
 * (neue Installationen haben keine; der Schritt lässt sich nicht überspringen). Danach Kalender,
 * Galerie und Neuigkeiten, aber nur für die gewählten Bereiche, Impressum und Datenschutz und Mitglieder (diese Schritte
 * lassen sich überspringen), am Ende Statusmeldungen (nur mit Zustimmung). Alles lässt sich später unter
 * Einstellungen ändern.
 */
export default function Einrichtung({ onToast }: { onToast: (msg: string) => void }) {
  const settings = useAsync(() => api.settings(), [], 'settings');
  const status = useAsync(() => api.status(), [], 'admin/status');
  const features = useAsync(() => api.features(), [], 'features');
  const [chosen, setChosen] = useState<Record<Feature, boolean> | null>(null);
  const [index, setIndex] = useState(config?.setupBranding ? storedSetupStep : 0);
  // Statusmeldungen sind vorausgewählt; der Admin kann den Haken vor dem Abschluss entfernen.
  const [reports, setReports] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const stepRef = useRef<HTMLParagraphElement>(null);
  // Beim Schrittwechsel den Fokus mitnehmen (Bildschirmleser, Tastatur).
  useEffect(() => {
    if (index > 0) stepRef.current?.focus();
  }, [index]);

  if ((settings.loading && !settings.data) || (features.loading && !features.data)) return <Loading shape="form" />;
  if (settings.error) return <ErrorBox message={settings.error} onRetry={settings.reload} />;
  if (features.error) return <ErrorBox message={features.error} onRetry={features.reload} />;
  const s = settings.data!;
  const list = features.data!;
  // Nur die Webseite gebucht: Sie und die Seiten sind vorausgewählt, der Schritt „Mitglieder“ entfällt.
  const websiteOnly = !!config?.websiteOnly;
  const preset = (key: Feature) => websiteOnly && (key === 'website' || key === 'pages');
  const value = chosen ?? (Object.fromEntries(list.map((x) => [x.key, x.enabled || preset(x.key)])) as Record<Feature, boolean>);
  // Der Zustand wird nur für die Statusmeldungen gebraucht; fehlt er, geht es ohne diese Frage weiter.
  const reportsAvailable = !!status.data?.statusReports.available;
  // Folgeschritte nach der Auswahl (nicht nach „eingerichtet“: genau das passiert in diesen Schritten).
  const steps: Step[] = [...(config?.setupBranding ? (['sprache', 'aussehen'] as const) : []), 'bereiche'];
  if (value.calendar) steps.push('kalender');
  if (value.gallery) steps.push('galerie');
  if (value.news && s.news) steps.push('news');
  steps.push('rechtliches', ...(websiteOnly ? [] : (['mitglieder'] as const)), 'fertig');
  const step = steps[Math.min(index, steps.length - 1)];
  const next = () => setIndex(index + 1);
  const onSaved = (n: AdminSettings) => settings.setData(n);

  async function saveFeatures() {
    setBusy(true);
    setError(null);
    try {
      const saved = await api.setFeatures(value);
      features.setData(saved);
      setChosen(null);
      applyFeatures(saved);
      await refreshRoles();
      clearSetupStep();
      next();
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  async function finish() {
    setBusy(true);
    setError(null);
    try {
      if (reports) await api.updateOptions({ status_reports: true });
      await api.setupDone();
      if (config) config.setupPending = config.setupBranding = false;
      // Kalender, Galerie und News sind jetzt ggf. eingerichtet: Tabs der App neu bestimmen.
      applyFeatures(await api.features());
      onToast(t('Einrichtung abgeschlossen'));
      navigate(websiteOnly && config?.features.website ? 'verwaltung/webseite' : 'verwaltung');
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="settings">
      <p className="setup-steps small" ref={stepRef} tabIndex={-1} aria-live="polite">
        {t('Schritt {step} von {count}', { step: steps.indexOf(step) + 1, count: steps.length })}
      </p>
      {step === 'sprache' && <SetupLanguage />}
      {step === 'aussehen' && <SetupAppearance onBack={() => setIndex(index - 1)} />}
      {step === 'bereiche' && (
        <section className="card settings-section">
          <h3>{config?.setupBranding ? t('Bereiche') : t('Willkommen!')}</h3>
          <p>
            {websiteOnly
              ? t('Hier pflegt ihr eure Webseite. Wähle zuerst, was auf ihr stehen soll. Danach richten wir die gewählten Bereiche ein.')
              : t(
                  'Die App läuft. Wähle zuerst, welche Bereiche eure Kompanie nutzen möchte. Danach verbinden wir die gewählten Bereiche, z. B. mit dem Kalender oder den Fotos.',
                )}
          </p>
          <FeatureSwitches list={list} value={value} disabled={busy} onChange={(key, on) => setChosen({ ...value, [key]: on })} />
          <p className="muted small">
            {t('Die Auswahl lässt sich jederzeit unter Einstellungen → Bereiche ändern. Die folgenden Schritte lassen sich überspringen.')}
          </p>
          {!websiteOnly && !Object.values(value).some(Boolean) && (
            <p className="small">{t('Ohne Bereich zeigt die App nur die Installationsanleitung.')}</p>
          )}
          {error && (
            <p className="form-error" role="alert">
              {error}
            </p>
          )}
          <button type="button" className="btn btn-block" disabled={busy} onClick={saveFeatures}>
            {busy ? t('Speichert …') : t('Weiter')}
          </button>
        </section>
      )}
      {/* Google-Zugang beim ersten Schritt, der ihn braucht: Galerie, sonst Kalender (für Kalender-IDs). */}
      {/* key: Die Formulare übernehmen ihre Felder einmal; weicht der frische Stand vom gespeicherten ab, neu aufbauen.
          Mit dem Namen davor: Geschwister mit gleichem key ließe React beim Schrittwechsel stehen. */}
      {(step === 'galerie' || (step === 'kalender' && !value.gallery)) && (
        <GoogleAccess key={`google-${settings.revision}`} settings={s} onSaved={onSaved} onToast={onToast} />
      )}
      {step === 'kalender' && <Calendar key={`kalender-${settings.revision}`} settings={s} onSaved={onSaved} onToast={onToast} />}
      {step === 'galerie' && <Gallery key={`galerie-${settings.revision}`} settings={s} onSaved={onSaved} onToast={onToast} />}
      {step === 'news' && <News key={`news-${settings.revision}`} settings={s} onSaved={onSaved} onToast={onToast} />}
      {step === 'rechtliches' && <Legal key={`rechtliches-${settings.revision}`} settings={s} onSaved={onSaved} onToast={onToast} />}
      {step === 'mitglieder' && (
        <section className="card settings-section">
          <h3>{t('Mitglieder übernehmen')}</h3>
          <p className="small">
            {t(
              'Habt ihr eine Mitgliederliste in Excel oder als CSV? Dann lassen sich alle Mitglieder auf einmal anlegen, auf Wunsch auch Ehemalige. Sonst einfach weiter: Mitglieder legst du jederzeit unter Verwaltung an.',
            )}
          </p>
          <MemberImport onDone={next} doneLabel={t('Weiter zum letzten Schritt')} />
        </section>
      )}
      {step === 'fertig' && (
        <section className="card settings-section">
          <h3>{t('Fast fertig')}</h3>
          <p className="small">
            {t(
              'Updates kommen automatisch; vor jedem Update werden die Daten gesichert. Den Zustand der App, Updates und die Datensicherung findest du unter',
            )}{' '}
            <strong>{t('Verwaltung → Einstellungen')}</strong>.
          </p>
          {reportsAvailable && (
            <label className="toggle">
              <input type="checkbox" checked={reports} onChange={(e) => setReports(e.target.checked)} />
              <span>
                {t(
                  'Statusmeldungen an die Betreuer der App senden: stündlich ein Lebenszeichen (Version, PHP-Version, Ampel je Bereich, Fehlercodes mit Ursache, z. B. „Kalender: HTTP 404“, und Nutzungszahlen: Zahl der Konten, aktive Konten, Personen je Bereich), schwere Fehler sofort; keine Namen, Inhalte oder Fehlertexte. So fallen Probleme früher auf. Die Fehlertexte bleiben auf eurem Server (Einstellungen → Zustand und Updates → Fehlerprotokoll).',
                )}
              </span>
            </label>
          )}
          <p className="small">
            {websiteOnly
              ? t(
                  'Wer die Webseite mit pflegen soll, bekommt unter Verwaltung → Mitglieder ein eigenes Konto mit Benutzername und Startpasswort.',
                )
              : t('Weitere Mitglieder legst du unter Verwaltung an; sie bekommen von dir Benutzername und Startpasswort.')}
          </p>
          {error && (
            <p className="form-error" role="alert">
              {error}
            </p>
          )}
          <button type="button" className="btn btn-block" disabled={busy} onClick={finish}>
            {busy ? t('Speichert …') : t('Einrichtung abschließen')}
          </button>
        </section>
      )}
      {!['sprache', 'aussehen', 'bereiche', 'fertig'].includes(step) && (
        <div className="button-row">
          <button type="button" className="btn btn-secondary" onClick={() => setIndex(index - 1)}>
            {t('Zurück')}
          </button>
          <button type="button" className="btn" onClick={next}>
            {t('Weiter')}
          </button>
        </div>
      )}
    </div>
  );
}
