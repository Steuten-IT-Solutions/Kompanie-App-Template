import { useState, type FormEvent, type ReactNode } from 'react';
import brand from '../../generated/brand';
import { t } from '../../i18n';
import { api, type AdminSettings } from '../../api';
import { navigate } from '../../router';

export const sec = brand.labels.sections;

/**
 * Übersetzter Satz mit einem Element (Knopf, Hervorhebung) an der Stelle des Platzhalters, z. B.
 * withPart(t('Unter {link} trennen.'), <GoogleLink />): So bleibt der Satz als Ganzes übersetzbar.
 */
export function withPart(text: string, part: ReactNode): ReactNode {
  const [before, after = ''] = text.split(/\{\w+\}/);
  return (
    <>
      {before}
      {part}
      {after}
    </>
  );
}

/** Volle Stunden 00:00 bis 23:00 für die Auswahl einer Uhrzeit. */
export function HourOptions() {
  return (
    <>
      {Array.from({ length: 24 }, (_, h) => (
        <option key={h} value={h}>
          {t('{time} Uhr', { time: `${String(h).padStart(2, '0')}:00` })}
        </option>
      ))}
    </>
  );
}

/**
 * Zum Abschnitt eines Bereichs (Kalender, Galerie, News, Google-Zugang), z. B. aus „noch nicht eingerichtet“: steht er
 * auf derselben Seite (Einrichtungsassistent), dorthin scrollen, sonst seine Seite der Einstellungen öffnen.
 */
export function scrollToSetup(setup: string) {
  const el = document.getElementById(`einstellungen-${setup}`);
  if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
  else navigate(`einstellungen/${setup}`);
}

export type SectionProps = { settings: AdminSettings; onSaved: (s: AdminSettings) => void; onToast: (msg: string) => void };

export function Section({
  id,
  title,
  children,
  onSubmit,
  busy,
  error,
}: {
  id?: string;
  title: string;
  children: ReactNode;
  onSubmit: (e: FormEvent) => void;
  busy: boolean;
  error: string | null;
}) {
  return (
    <form className="form card settings-section" id={id ? `einstellungen-${id}` : undefined} onSubmit={onSubmit}>
      <h3>{title}</h3>
      {children}
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      <button className="btn btn-block" type="submit" disabled={busy}>
        {busy ? t('Speichert …') : t('Speichern')}
      </button>
    </form>
  );
}

/** Speichern mit Fehleranzeige; gemeinsam für alle Abschnitte. */
export function useSave(onSaved: (s: AdminSettings) => void, onToast: (msg: string) => void) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  async function save(input: Parameters<typeof api.updateSettings>[0], done?: () => void) {
    setBusy(true);
    setError(null);
    try {
      onSaved(await api.updateSettings(input));
      onToast(t('Gespeichert'));
      done?.();
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }
  return { busy, error, setError, save };
}

/** Kurzbeschreibung des Google-Zugangs für Kalender und Galerie ('' ohne Zugang). */
export function googleAccessLabel(g: AdminSettings['google']): string {
  if (g.connected) return g.email ? t('die Verbindung mit Google ({email})', { email: g.email }) : t('die Verbindung mit Google');
  if (g.service_account_email) return t('das Dienstkonto {email}', { email: g.service_account_email });
  return '';
}

/** Verweis auf den Abschnitt Google-Zugang (in den Einstellungen und im Assistenten darüber). */
export function GoogleLink() {
  return (
    <button type="button" className="btn btn-link btn-inline" onClick={() => scrollToSetup('google')}>
      {t('Google-Zugang')}
    </button>
  );
}
