/**
 * Erste Schritte der Einrichtung beim gemeinsamen Paket (ADR 0012): Es gehört keiner bestimmten Kompanie, deshalb fragt die
 * App Sprache, Name, Logo und Farben ab. Alles außer der Sprache lässt sich später unter Einstellungen → Aussehen ändern.
 */
import { useMemo, useRef, useState, type FormEvent } from 'react';
import { initialsSvg } from '../../../branding/initials.mjs';
import { deriveTheme } from '../../../branding/theme.mjs';
import { api, type Branding } from '../api';
import { brandImages, type BrandImages } from '../brandIcons';
import { baseLocale, LOCALES, t, type Locale } from '../i18n';
import { Flag, LANGUAGE_NAMES } from '../language';
import { ErrorBox, Loading, useAsync } from '../ui';
import { Preview } from './einstellungen/Aussehen';

const STEP_KEY = 'kompanie-setup-step';

/** Schritt, bei dem es nach dem Neuladen weitergeht (Sprache und Aussehen gelten erst in einer neu geladenen Seite). */
export function storedSetupStep(): number {
  try {
    const step = Number(sessionStorage.getItem(STEP_KEY));
    return step === 1 || step === 2 ? step : 0;
  } catch {
    return 0;
  }
}

export function clearSetupStep(): void {
  try {
    sessionStorage.removeItem(STEP_KEY);
  } catch {
    // ohne Speicher: nichts zu löschen
  }
}

function reloadAt(step: number): void {
  try {
    sessionStorage.setItem(STEP_KEY, String(step));
  } catch {
    // ohne Speicher beginnt der Assistent von vorn, das Gespeicherte bleibt
  }
  window.location.reload();
}

/** In der jeweiligen Sprache selbst, nicht über t(): Die Seite kennt die Sprache der Kompanie noch nicht. */
const LANGUAGE_TEXT: Record<Locale, { title: string; intro: string; fixed: string; next: string }> = {
  de: {
    title: 'Willkommen!',
    intro: 'In welcher Sprache schreibt ihr eure Inhalte?',
    fixed: 'Diese Sprache lässt sich nach der Einrichtung nicht mehr ändern. Weitere Sprachen kannst du später dazuschalten.',
    next: 'Weiter',
  },
  en: {
    title: 'Welcome!',
    intro: 'Which language do you write your content in?',
    fixed: 'This language can’t be changed after the setup. You can add more languages later.',
    next: 'Continue',
  },
};

export function SetupLanguage() {
  const [choice, setChoice] = useState<Locale>(baseLocale());
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const text = LANGUAGE_TEXT[choice];
  async function save() {
    setBusy(true);
    setError(null);
    try {
      await api.setSetupLanguage(choice);
      reloadAt(1);
    } catch (err) {
      setError((err as Error).message);
      setBusy(false);
    }
  }
  return (
    <section className="card settings-section stack" lang={choice}>
      <h3>{text.title}</h3>
      <p>{text.intro}</p>
      <div className="segmented lang-choice" role="group" aria-label={text.intro}>
        {LOCALES.map((l) => (
          <button
            key={l}
            type="button"
            lang={l}
            className={l === choice ? 'active' : ''}
            aria-pressed={l === choice}
            onClick={() => setChoice(l)}
          >
            <Flag lang={l} /> {LANGUAGE_NAMES[l]}
          </button>
        ))}
      </div>
      <p className="muted small">{text.fixed}</p>
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      <button type="button" className="btn btn-block" disabled={busy} onClick={() => void save()}>
        {text.next}
      </button>
    </section>
  );
}

export function SetupAppearance({ onBack }: { onBack: () => void }) {
  const { data, error, loading, reload } = useAsync(() => api.branding(), [], 'admin/branding');
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  return <AppearanceStep data={data!} onBack={onBack} />;
}

function AppearanceStep({ data, onBack }: { data: Branding; onBack: () => void }) {
  const input = useRef<HTMLInputElement>(null);
  const [name, setName] = useState(data.values.name ?? '');
  const [shortName, setShortName] = useState(data.values.short_name ?? '');
  const [primary, setPrimary] = useState(data.values.primary);
  const [accent, setAccent] = useState(data.values.accent);
  const [images, setImages] = useState<BrandImages | null>(null);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const theme = useMemo(
    () =>
      deriveTheme({
        primary: primary ?? data.defaults.primary,
        accent: accent ?? data.defaults.accent,
        background: data.values.background ?? data.defaults.background,
        dark: data.dark,
      }),
    [primary, accent, data],
  );
  // Ohne Logo: eines aus den Anfangsbuchstaben, wie früher beim Bauen
  const initials = initialsSvg(name.trim() || data.defaults.name, theme.light.primary, theme.light['on-primary']);
  const logo = images?.logo ?? data.logo.url ?? `data:image/svg+xml,${encodeURIComponent(initials)}`;

  async function choose(file: File | null) {
    if (input.current) input.current.value = '';
    if (!file) return;
    setBusy(true);
    setProblem(null);
    try {
      setImages(await brandImages(file));
    } catch (err) {
      setProblem((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  async function submit(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    setProblem(null);
    try {
      await api.saveBranding({ name, short_name: shortName, primary, accent });
      const logoImages = images ?? (data.logo.own ? null : await brandImages(new File([initials], 'logo.svg', { type: 'image/svg+xml' })));
      if (logoImages) await api.setBrandLogo(logoImages);
      reloadAt(2);
    } catch (err) {
      setProblem((err as Error).message);
      setBusy(false);
    }
  }

  const colors = [
    { key: 'primary', label: t('Hauptfarbe'), hint: t('Kopfzeile, Leiste und Knöpfe'), value: theme.light.primary, set: setPrimary },
    { key: 'accent', label: t('Akzentfarbe'), hint: t('Linien und Hervorhebungen'), value: theme.light.accent, set: setAccent },
  ];
  return (
    <form className="form card settings-section" onSubmit={submit}>
      <h3>{t('Name, Logo und Farben')}</h3>
      <p className="small muted">{t('Das alles lässt sich später unter Einstellungen → Aussehen ändern.')}</p>
      <label className="field">
        <span>{t('Name der Kompanie')}</span>
        <input type="text" required maxLength={80} value={name} onChange={(e) => setName(e.target.value)} />
      </label>
      <label className="field">
        <span>{t('Kurzname')}</span>
        <input
          type="text"
          maxLength={30}
          value={shortName}
          placeholder={name.slice(0, 30)}
          onChange={(e) => setShortName(e.target.value)}
        />
        <span className="small muted">{t('Steht unter dem App-Symbol auf dem Handy, darum am besten kurz.')}</span>
      </label>

      <h3>{t('Logo')}</h3>
      <div className="brand-logos">
        <figure>
          <img src={logo} alt="" className="brand-logo-image" />
        </figure>
      </div>
      <p className="small muted">
        {t('PNG, JPG, WebP oder SVG mit mindestens 512 Pixeln. Ohne Logo nimmt die App die Anfangsbuchstaben des Namens.')}
      </p>
      <input
        ref={input}
        type="file"
        accept="image/png,image/jpeg,image/webp,image/svg+xml,.svg"
        hidden
        aria-label={t('Logo-Datei')}
        onChange={(e) => void choose(e.target.files?.[0] ?? null)}
      />
      <div className="brand-actions">
        <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => input.current?.click()}>
          {t('Logo auswählen')}
        </button>
      </div>

      <h3>{t('Farben')}</h3>
      {colors.map((c) => (
        <div key={c.key} className="brand-color">
          <input type="color" aria-label={c.label} value={c.value} onChange={(e) => c.set(e.target.value)} />
          <div className="row-main">
            <strong>{c.label}</strong>
            <span className="small muted feature-desc">{c.hint}</span>
          </div>
        </div>
      ))}
      <div className="brand-previews">
        <Preview label={t('Hell')} colors={theme.light} font={data.defaults.font} name={name || data.defaults.name} logo={logo} />
        <Preview
          label={t('Dunkel')}
          colors={{ ...theme.light, ...theme.dark }}
          font={data.defaults.font}
          name={name || data.defaults.name}
          logo={logo}
        />
      </div>
      {theme.errors.length > 0 && (
        <p className="form-error" role="alert">
          {t('Mit diesen Farben wäre Text nicht lesbar. Bitte eine dunklere Hauptfarbe oder einen helleren Hintergrund wählen.')}
        </p>
      )}
      {problem && (
        <p className="form-error" role="alert">
          {problem}
        </p>
      )}
      <div className="button-row">
        <button type="button" className="btn btn-secondary" disabled={busy} onClick={onBack}>
          {t('Zurück')}
        </button>
        <button type="submit" className="btn" disabled={busy || theme.errors.length > 0}>
          {busy ? t('Speichert …') : t('Weiter')}
        </button>
      </div>
    </form>
  );
}
