import { useEffect, useMemo, useRef, useState, type CSSProperties, type FormEvent } from 'react';
import { FONT_STACK } from '../../../../branding/fonts.mjs';
import { deriveTheme, type DarkColors } from '../../../../branding/theme.mjs';
import { api, type Branding, type BrandingPreset, type BrandingPresets, type BrandingValues } from '../../api';
import { confirmAsk, promptAsk } from '../../ask';
import { brandImages, type BrandImages } from '../../brandIcons';
import { baseLocale, t } from '../../i18n';
import { IconButton } from '../../icons';
import { logoUrl, packageLogoUrl } from '../../logo';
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
  const [logoDirty, setLogoDirty] = useState(false);
  const [formDirty, setFormDirty] = useState(false);
  // Nach dem Auswählen einer Variante beginnen beide Formulare neu, mit ihren Werten
  const [applied, setApplied] = useState(0);
  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  return (
    <>
      <PresetList
        defaults={data!.defaults}
        dirty={logoDirty || formDirty}
        onApplied={(b) => {
          setData(b);
          setApplied((n) => n + 1);
          reloadSoon();
        }}
        onToast={onToast}
      />
      <LogoForm key={`logo-${applied}`} logo={data!.logo} onSaved={setData} onDirty={setLogoDirty} onToast={onToast} />
      <AppearanceForm key={`${revision}-${applied}`} data={data!} onSaved={setData} onDirty={setFormDirty} onToast={onToast} />
    </>
  );
}

/** Gespeicherte Varianten: das ganze Aussehen unter einem Namen ablegen und später wieder auswählen. */
function PresetList(props: {
  defaults: Branding['defaults'];
  /** Unten stehen Änderungen, die noch nicht gespeichert sind */
  dirty: boolean;
  onApplied: (b: Branding) => void;
  onToast: (msg: string) => void;
}) {
  const { data, error: loadError, loading, reload, setData } = useAsync(() => api.brandingPresets(), [], 'admin/branding/presets');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  if (loading && !data) return <Loading shape="form" />;
  if (loadError) return <ErrorBox message={loadError} onRetry={reload} />;
  const { presets, max } = data!;

  async function run(action: () => Promise<BrandingPresets>, done: string) {
    setBusy(true);
    setError(null);
    try {
      setData(await action());
      props.onToast(done);
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }
  const create = async () => {
    const name = await promptAsk(t('Unter welchem Namen soll das jetzige Aussehen gespeichert werden?'), '', {
      title: t('Variante speichern'),
      okLabel: t('Speichern'),
    });
    if (name !== null) await run(() => api.createBrandingPreset(name), t('Variante gespeichert'));
  };
  const rename = async (p: BrandingPreset) => {
    const name = await promptAsk(t('Neuer Name der Variante'), p.name, { title: t('Umbenennen'), okLabel: t('Speichern') });
    if (name !== null && name.trim() !== p.name) await run(() => api.renameBrandingPreset(p.id, name), t('Variante umbenannt'));
  };
  const overwrite = async (p: BrandingPreset) => {
    const question = t('„{name}“ mit dem jetzigen Aussehen überschreiben? Was bisher darin gespeichert ist, geht verloren.', {
      name: p.name,
    });
    if (await confirmAsk(question, { okLabel: t('Überschreiben') })) {
      await run(() => api.overwriteBrandingPreset(p.id), t('Variante gespeichert'));
    }
  };
  const remove = async (p: BrandingPreset) => {
    const question = t('Variante „{name}“ löschen? Das jetzige Aussehen der App ändert sich dadurch nicht.', { name: p.name });
    if (await confirmAsk(question, { okLabel: t('Löschen') })) await run(() => api.deleteBrandingPreset(p.id), t('Variante gelöscht'));
  };
  const apply = async (p: BrandingPreset) => {
    const lost = props.dirty || !presets.some((other) => other.active);
    const question = lost
      ? t('„{name}“ für alle auswählen? Das jetzige Aussehen ist in keiner Variante gespeichert und geht verloren.', { name: p.name })
      : t('„{name}“ für alle auswählen? Die Variante ersetzt Name, Texte, Farben, Schrift und Logo.', { name: p.name });
    if (!(await confirmAsk(question, { okLabel: t('Auswählen') }))) return;
    setBusy(true);
    setError(null);
    try {
      props.onApplied(await api.applyBrandingPreset(p.id));
      props.onToast(t('Variante ausgewählt'));
    } catch (err) {
      setError((err as Error).message);
      setBusy(false);
    }
  };

  return (
    <section className="card settings-section stack" id="einstellungen-varianten" aria-labelledby="brand-presets-title">
      <h3 id="brand-presets-title">{t('Gespeicherte Varianten')}</h3>
      <p className="small muted">
        {t(
          'Speichere das ganze Aussehen unter einem Namen, z. B. für ein Jubiläum, und wähle es später wieder aus. Dazu gehören Name, Texte, Farben, Schrift und Logo.',
        )}
      </p>
      {presets.length > 0 && (
        <ul className="list-plain brand-presets">
          {presets.map((p) => (
            <li key={p.id} className="brand-preset">
              <img src={p.icon ?? packageLogoUrl} alt="" className="brand-preset-icon" />
              <div className="row-main">
                <div className="row-title">
                  {p.name} {p.active && <span className="badge badge-role">{t('Ausgewählt')}</span>}
                </div>
                <PresetColors preset={p} defaults={props.defaults} />
              </div>
              <div className="brand-preset-actions">
                {!p.active && (
                  <>
                    <button
                      type="button"
                      className="btn btn-secondary btn-small"
                      disabled={busy}
                      aria-label={t('„{name}“ auswählen', { name: p.name })}
                      onClick={() => void apply(p)}
                    >
                      {t('Auswählen')}
                    </button>
                    <IconButton
                      icon="submit"
                      label={t('„{name}“ überschreiben', { name: p.name })}
                      disabled={busy || props.dirty}
                      onClick={() => void overwrite(p)}
                    />
                  </>
                )}
                <IconButton icon="edit" label={t('„{name}“ umbenennen', { name: p.name })} disabled={busy} onClick={() => void rename(p)} />
                <IconButton
                  icon="delete"
                  variant="danger"
                  label={t('„{name}“ löschen', { name: p.name })}
                  disabled={busy}
                  onClick={() => void remove(p)}
                />
              </div>
            </li>
          ))}
        </ul>
      )}
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
      <div className="brand-actions">
        <button type="button" className="btn" disabled={busy || props.dirty || presets.length >= max} onClick={() => void create()}>
          {t('Jetziges Aussehen speichern')}
        </button>
      </div>
      {props.dirty ? (
        <p className="small muted">{t('Unten stehen Änderungen, die noch nicht gespeichert sind. Speichere sie zuerst.')}</p>
      ) : (
        presets.length >= max && (
          <p className="small muted">{t('Mehr als {max} Varianten sind nicht möglich. Lösche zuerst eine.', { max })}</p>
        )
      )}
    </section>
  );
}

/** Kleine Farbfelder einer Variante: Haupt-, Akzent- und Hintergrundfarbe, hell und dunkel. */
function PresetColors({ preset, defaults }: { preset: BrandingPreset; defaults: Branding['defaults'] }) {
  const { light, dark } = deriveTheme({
    primary: preset.primary ?? defaults.primary,
    accent: preset.accent ?? defaults.accent,
    background: preset.background ?? defaults.background,
    dark: preset.dark,
  });
  const colors = [light.primary, light.accent, light.bg, dark.bg];
  return (
    <div className="brand-preset-colors" aria-hidden="true">
      {colors.map((color, i) => (
        <span key={i} style={{ background: color }} />
      ))}
    </div>
  );
}

function LogoForm(props: {
  logo: Branding['logo'];
  onSaved: (b: Branding) => void;
  onDirty: (dirty: boolean) => void;
  onToast: (msg: string) => void;
}) {
  const input = useRef<HTMLInputElement>(null);
  const [images, setImages] = useState<BrandImages | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  useUnsaved(images !== null);
  const { onDirty } = props;
  useEffect(() => onDirty(images !== null), [images, onDirty]);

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

const DARK_FIELDS: { key: keyof DarkColors; label: string; hint: string }[] = [
  { key: 'primary', label: t('Hauptfarbe'), hint: t('Kopfzeile, Leiste und Knöpfe') },
  { key: 'accent', label: t('Akzentfarbe'), hint: t('Linien und Hervorhebungen') },
  { key: 'background', label: t('Hintergrundfarbe'), hint: t('Hinter den Karten, muss dunkel sein') },
  { key: 'card', label: t('Karten'), hint: t('Fläche der Karten, etwas heller als der Hintergrund') },
  { key: 'text', label: t('Schriftfarbe'), hint: t('Text auf Karten und Hintergrund, muss hell sein') },
];

function AppearanceForm(props: {
  data: Branding;
  onSaved: (b: Branding) => void;
  onDirty: (dirty: boolean) => void;
  onToast: (msg: string) => void;
}) {
  const { data } = props;
  const before: FieldTranslations = Array.isArray(data.translations) ? {} : data.translations;
  const [values, setValues] = useState<Values>(data.values);
  const [dark, setDark] = useState<DarkColors | null>(data.dark);
  const [translations, setTranslations] = useState<FieldTranslations>(before);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const set = (key: keyof BrandingValues, value: string | null) => setValues((v) => ({ ...v, [key]: value === '' ? null : value }));
  const dirty =
    JSON.stringify(values) !== JSON.stringify(data.values) ||
    JSON.stringify(dark) !== JSON.stringify(data.dark) ||
    JSON.stringify(translations) !== JSON.stringify(before);
  useUnsaved(dirty);
  const { onDirty } = props;
  useEffect(() => onDirty(dirty), [dirty, onDirty]);

  // auto: dunkle Darstellung aus den hellen Farben berechnet, der Anfang für eigene
  const { auto, theme } = useMemo(() => {
    const colors = {
      primary: values.primary ?? data.defaults.primary,
      accent: values.accent ?? data.defaults.accent,
      background: values.background ?? data.defaults.background,
    };
    const auto = deriveTheme(colors);
    return { auto, theme: dark ? deriveTheme({ ...colors, dark }) : auto };
  }, [values.primary, values.accent, values.background, dark, data.defaults]);
  const autoDark: DarkColors = {
    primary: auto.light.primary,
    accent: auto.light.accent,
    background: auto.dark.bg,
    card: auto.dark.card,
    text: auto.dark.ink,
  };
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
      const saved = await api.saveBranding({ ...values, dark, ...(changed ? { translations: changed } : {}) });
      props.onSaved(saved);
      // Wie gespeichert (z. B. ohne Leerzeichen am Rand): Es ist nichts mehr offen, das Neuladen fragt nicht nach.
      setValues(saved.values);
      setDark(saved.dark);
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
      {auto.errors.length > 0 ? (
        <p className="form-error" role="alert">
          {t('Mit diesen Farben wäre Text nicht lesbar. Bitte eine dunklere Hauptfarbe oder einen helleren Hintergrund wählen.')}
        </p>
      ) : (
        auto.warnings.length > 0 && (
          <p className="small muted">
            {t('Eine der Farben ist als Schrift schlecht lesbar. Wo Text darin steht, nimmt die App einen passenden Ton.')}
          </p>
        )
      )}

      <h3>{t('Dunkle Darstellung')}</h3>
      <label className="toggle feature-toggle">
        <input type="checkbox" checked={dark !== null} onChange={(e) => setDark(e.target.checked ? autoDark : null)} />
        <span>
          {t('Farben selbst festlegen')}
          <span className="small muted feature-desc">
            {t('Ausgeschaltet berechnet die App die dunklen Farben aus den hellen. Eingeschaltet wählst du sie selbst.')}
          </span>
        </span>
      </label>
      {dark && (
        <div id="einstellungen-dunkel">
          {DARK_FIELDS.map((f) => (
            <div key={f.key} className="brand-color">
              <input
                type="color"
                aria-label={t('{color} (dunkel)', { color: f.label })}
                value={dark[f.key]}
                onChange={(e) => setDark({ ...dark, [f.key]: e.target.value })}
              />
              <div className="row-main">
                <strong>{f.label}</strong>
                <span className="small muted feature-desc">{f.hint}</span>
              </div>
              {dark[f.key] !== autoDark[f.key] && (
                <button
                  type="button"
                  className="btn btn-link btn-inline"
                  aria-label={t('{color} (dunkel) zurücksetzen', { color: f.label })}
                  onClick={() => setDark({ ...dark, [f.key]: autoDark[f.key] })}
                >
                  {t('Zurücksetzen')}
                </button>
              )}
            </div>
          ))}
          {theme.errors.length > auto.errors.length && (
            <p className="form-error" role="alert">
              {t('Mit diesen Farben wäre Text nicht lesbar. Bitte Hintergrund und Karten dunkler oder die Schrift heller wählen.')}
            </p>
          )}
        </div>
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
export function Preview(props: { label: string; colors: Record<string, string>; font: string; name: string; logo: string }) {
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
