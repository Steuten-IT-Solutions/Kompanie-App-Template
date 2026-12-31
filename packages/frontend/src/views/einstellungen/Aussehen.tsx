import { useEffect, useMemo, useRef, useState, type CSSProperties, type FormEvent } from 'react';
import { FONT_STACK } from '../../../../branding/fonts.mjs';
import { deriveTheme } from '../../../../branding/theme.mjs';
import { api, type Branding, type BrandingValues } from '../../api';
import { confirmAsk } from '../../ask';
import { brandImages, type BrandImages } from '../../brandIcons';
import { baseLocale, t } from '../../i18n';
import { logoUrl } from '../../logo';
import { FieldTranslationsEditor, fieldTranslationsInput, type FieldTranslations } from '../../translationFields';
import { ErrorBox, Loading, useAsync, useUnsaved } from '../../ui';

type Values = Branding['values'];
type ColorKey = 'primary' | 'accent' | 'background';

/** Name und Farben stehen in der Seite selbst (Titel, Symbol, Stylesheet), deshalb nach dem Speichern neu laden. */
const reloadSoon = () => setTimeout(() => window.location.reload(), 800);

/**
 * Einstellungen → Aussehen (nur eigenständige Version): Name, Texte, Farben, Schrift und Logo der Installation. Leere Felder
 * gelten wie im Paket; der Platzhalter zeigt, was dann erscheint.
 */
export function AppearanceSection({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData, revision } = useAsync(() => api.branding(), [], 'admin/branding');
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  return (
    <>
      <LogoForm logo={data!.logo} onSaved={setData} onToast={onToast} />
      <AppearanceForm key={revision} data={data!} onSaved={setData} onToast={onToast} />
    </>
  );
}

function LogoForm(props: { logo: Branding['logo']; onSaved: (b: Branding) => void; onToast: (msg: string) => void }) {
  const input = useRef<HTMLInputElement>(null);
  const [images, setImages] = useState<BrandImages | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  useUnsaved(images !== null);

  async function run(action: () => Promise<void>) {
    setBusy(true);
    setError(null);
    try {
      await action();
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }
  const choose = (file: File | null) => {
    if (input.current) input.current.value = '';
    if (file) void run(async () => setImages(await brandImages(file)));
  };
  const save = () =>
    run(async () => {
      props.onSaved(await api.setBrandLogo(images!));
      setImages(null);
      props.onToast(t('Logo gespeichert'));
      reloadSoon();
    });
  const remove = async () => {
    if (!(await confirmAsk(t('Eigenes Logo entfernen? Danach gilt wieder das mitgelieferte Logo.'), { okLabel: t('Entfernen') }))) return;
    await run(async () => {
      props.onSaved(await api.removeBrandLogo());
      props.onToast(t('Logo entfernt'));
      reloadSoon();
    });
  };

  return (
    <section className="card settings-section stack" id="einstellungen-logo" aria-labelledby="brand-logo-title">
      <h3 id="brand-logo-title">{t('Logo')}</h3>
      {images ? (
        <div className="brand-logos">
          <figure>
            <img src={images.logo} alt="" className="brand-logo-image" />
            <figcaption className="small muted">{t('In der App')}</figcaption>
          </figure>
          <figure>
            <img src={images['icon-192']} alt="" className="brand-logo-icon" />
            <figcaption className="small muted">{t('App-Symbol')}</figcaption>
          </figure>
          <figure>
            <img src={images['icon-maskable-512']} alt="" className="brand-logo-icon brand-logo-round" />
            <figcaption className="small muted">{t('Auf Android')}</figcaption>
          </figure>
        </div>
      ) : (
        <div className="brand-logos">
          <figure>
            <img src={props.logo.url ?? logoUrl} alt="" className="brand-logo-image" />
            <figcaption className="small muted">{props.logo.own ? t('Eigenes Logo') : t('Mitgeliefertes Logo')}</figcaption>
          </figure>
        </div>
      )}
      <p className="small muted">
        {t(
          'PNG, JPG, WebP oder SVG, am besten mit durchsichtigem Hintergrund und mindestens 512 Pixeln. Die App-Symbole entstehen daraus.',
        )}
      </p>
      <input
        ref={input}
        type="file"
        accept="image/png,image/jpeg,image/webp,image/svg+xml,.svg"
        hidden
        aria-label={t('Logo-Datei')}
        onChange={(e) => choose(e.target.files?.[0] ?? null)}
      />
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      <div className="brand-actions">
        {images ? (
          <>
            <button type="button" className="btn" disabled={busy} onClick={() => void save()}>
              {busy ? t('Speichert …') : t('Logo übernehmen')}
            </button>
            <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => setImages(null)}>
              {t('Abbrechen')}
            </button>
          </>
        ) : (
          <>
            <button type="button" className="btn" disabled={busy} onClick={() => input.current?.click()}>
              {t('Logo auswählen')}
            </button>
            {props.logo.own && (
              <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => void remove()}>
                {t('Eigenes Logo entfernen')}
              </button>
            )}
          </>
        )}
      </div>
      <p className="small muted">
        {t(
          'Ist die App schon auf dem Handy installiert, übernimmt Android das Symbol erst nach einiger Zeit. Auf dem iPhone die App vom Home-Bildschirm entfernen und neu hinzufügen.',
        )}
      </p>
    </section>
  );
}

const TEXT_FIELDS: { key: keyof BrandingValues; label: string; max: number; multiline?: boolean; hint?: string }[] = [
  { key: 'name', label: t('Name der Kompanie'), max: 80 },
  { key: 'short_name', label: t('Kurzname'), max: 30, hint: t('Steht unter dem App-Symbol auf dem Handy, darum am besten kurz.') },
  {
    key: 'description',
    label: t('Beschreibung'),
    max: 200,
    hint: t('Ein Satz über die App, z. B. für Suchmaschinen und beim Installieren.'),
  },
  { key: 'greeting', label: t('Begrüßung'), max: 100, hint: t('{name} ersetzt die App durch den Namen der Person.', { name: '{name}' }) },
  {
    key: 'guest_welcome',
    label: t('Willkommenstext für Gäste'),
    max: 300,
    multiline: true,
    hint: t('Steht auf der Startseite, solange niemand angemeldet ist.'),
  },
];

const COLOR_FIELDS: { key: ColorKey; label: string; hint: string }[] = [
  { key: 'primary', label: t('Hauptfarbe'), hint: t('Kopfzeile, Leiste und Knöpfe') },
  { key: 'accent', label: t('Akzentfarbe'), hint: t('Linien und Hervorhebungen') },
  { key: 'background', label: t('Hintergrundfarbe'), hint: t('Hinter den Karten, muss hell sein') },
];

function AppearanceForm(props: { data: Branding; onSaved: (b: Branding) => void; onToast: (msg: string) => void }) {
  const { data } = props;
  const before: FieldTranslations = Array.isArray(data.translations) ? {} : data.translations;
  const [values, setValues] = useState<Values>(data.values);
  const [translations, setTranslations] = useState<FieldTranslations>(before);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const set = (key: keyof BrandingValues, value: string | null) => setValues((v) => ({ ...v, [key]: value === '' ? null : value }));
  const dirty = JSON.stringify(values) !== JSON.stringify(data.values) || JSON.stringify(translations) !== JSON.stringify(before);
  useUnsaved(dirty);

  const theme = useMemo(
    () =>
      deriveTheme({
        primary: values.primary ?? data.defaults.primary,
        accent: values.accent ?? data.defaults.accent,
        background: values.background ?? data.defaults.background,
      }),
    [values.primary, values.accent, values.background, data.defaults],
  );
  const shown: Record<ColorKey, string> = { primary: theme.light.primary, accent: theme.light.accent, background: theme.light.bg };
  const font = values.font ?? data.defaults.font;
  // Solange nichts Eigenes eingetragen ist, folgen Kurzname und Beschreibung dem Namen; das rechnet der Server beim Speichern.
  const name = values.name ?? data.defaults.name;

  async function submit(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const changed = fieldTranslationsInput(['greeting', 'guest_welcome'], translations, before);
      const saved = await api.saveBranding({ ...values, ...(changed ? { translations: changed } : {}) });
      props.onSaved(saved);
      // Wie gespeichert (z. B. ohne Leerzeichen am Rand): Es ist nichts mehr offen, das Neuladen fragt nicht nach.
      setValues(saved.values);
      setTranslations(Array.isArray(saved.translations) ? {} : saved.translations);
      props.onToast(t('Gespeichert'));
      reloadSoon();
    } catch (err) {
      setError((err as Error).message);
      setBusy(false);
    }
  }

  return (
    <form className="form card settings-section" id="einstellungen-aussehen" onSubmit={submit}>
      <h3>{t('Name und Texte')}</h3>
      <p className="small muted">{t('Leere Felder gelten wie mitgeliefert; der graue Text zeigt, was dann erscheint.')}</p>
      {TEXT_FIELDS.map((f) => {
        const common = {
          value: values[f.key] ?? '',
          maxLength: f.max,
          placeholder:
            (f.key === 'short_name' || f.key === 'description') && name !== (data.values.name ?? data.defaults.name)
              ? ''
              : (data.defaults[f.key] ?? ''),
        };
        return (
          <label key={f.key} className="field">
            <span>{f.label}</span>
            {f.multiline ? (
              <textarea rows={3} {...common} onChange={(e) => set(f.key, e.target.value)} />
            ) : (
              <input type="text" {...common} onChange={(e) => set(f.key, e.target.value)} />
            )}
            {f.hint && <span className="small muted">{f.hint}</span>}
          </label>
        );
      })}
      {baseLocale() === 'de' && (
        <FieldTranslationsEditor
          fields={[
            { key: 'greeting', label: (language) => t('Begrüßung ({language})', { language }), maxLength: 100 },
            { key: 'guest_welcome', label: (language) => t('Willkommenstext für Gäste ({language})', { language }), multiline: true },
          ]}
          german={{
            greeting: values.greeting ?? data.defaults.greeting,
            guest_welcome: values.guest_welcome ?? data.defaults.guest_welcome,
          }}
          value={translations}
          onChange={setTranslations}
          hint={(language) => t('Für alle, die die App auf {language} nutzen. Leere Felder zeigen den deutschen Text.', { language })}
        />
      )}

      <h3>{t('Farben')}</h3>
      {COLOR_FIELDS.map((f) => (
        <div key={f.key} className="brand-color">
          <input type="color" aria-label={f.label} value={shown[f.key]} onChange={(e) => set(f.key, e.target.value)} />
          <div className="row-main">
            <strong>{f.label}</strong>
            <span className="small muted feature-desc">{f.hint}</span>
          </div>
          {values[f.key] !== null && (
            <button
              type="button"
              className="btn btn-link btn-inline"
              aria-label={t('{color} zurücksetzen', { color: f.label })}
              onClick={() => set(f.key, null)}
            >
              {t('Zurücksetzen')}
            </button>
          )}
        </div>
      ))}
      {theme.errors.length > 0 ? (
        <p className="form-error" role="alert">
          {t('Mit diesen Farben wäre Text nicht lesbar. Bitte eine dunklere Hauptfarbe oder einen helleren Hintergrund wählen.')}
        </p>
      ) : (
        theme.warnings.length > 0 && (
          <p className="small muted">
            {t('Eine der Farben ist als Schrift schlecht lesbar. Wo Text darin steht, nimmt die App einen passenden Ton.')}
          </p>
        )
      )}

      <label className="field">
        <span>{t('Schrift für Überschriften')}</span>
        <select value={font} onChange={(e) => set('font', e.target.value === data.defaults.font ? null : e.target.value)}>
          {data.fonts.map((f) => (
            <option key={f} value={f}>
              {f === 'System' ? t('Schrift des Geräts') : f}
            </option>
          ))}
        </select>
      </label>

      <h3>{t('Vorschau')}</h3>
      <div className="brand-previews">
        <Preview label={t('Hell')} colors={theme.light} font={font} name={name} logo={data.logo.url ?? logoUrl} />
        <Preview label={t('Dunkel')} colors={{ ...theme.light, ...theme.dark }} font={font} name={name} logo={data.logo.url ?? logoUrl} />
      </div>
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      <button className="btn btn-block" type="submit" disabled={busy || theme.errors.length > 0}>
        {busy ? t('Speichert …') : t('Speichern')}
      </button>
    </form>
  );
}

/** Kleines Bild der App mit den gewählten Farben: dieselben Variablen und Klassen wie in der App selbst. */
function Preview(props: { label: string; colors: Record<string, string>; font: string; name: string; logo: string }) {
  const box = useRef<HTMLDivElement>(null);
  // Nur Ansicht: weder mit der Tastatur erreichbar noch für den Bildschirmleser
  useEffect(() => box.current?.setAttribute('inert', ''), []);
  const vars: Record<string, string> = { '--font-head': FONT_STACK[props.font] };
  for (const [key, value] of Object.entries(props.colors)) vars['--' + key] = value;
  return (
    <figure className="brand-preview-figure">
      <div ref={box} className="brand-preview" style={vars as CSSProperties} aria-hidden="true">
        <div className="brand-preview-head">
          <img src={props.logo} alt="" />
          <span>{props.name}</span>
        </div>
        <div className="brand-preview-body">
          <div className="brand-preview-card">
            <strong>{t('Überschrift')}</strong>
            <span>{t('So sieht Text auf einer Karte aus.')}</span>
            <span className="brand-preview-muted">{t('Hinweis')}</span>
            <span className="brand-preview-button">{t('Knopf')}</span>
          </div>
        </div>
      </div>
      <figcaption className="small muted">{props.label}</figcaption>
    </figure>
  );
}
