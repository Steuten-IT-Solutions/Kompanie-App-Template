import { useState } from 'react';
import { baseLocale, t, tn, type Locale } from '../../i18n';
import { baseLanguageLabel, Flag, LANGUAGE_NAMES } from '../../language';
import { api, config, newsTitle, type NewsSourceType } from '../../api';
import { Section, type SectionProps, useSave } from './gemeinsam';

/** Bezeichnung je Quelle der News (Auswahl in den Einstellungen). */
const NEWS_SOURCE_LABELS: Record<NewsSourceType, string> = {
  none: t('Keine Neuigkeiten'),
  site: t('Beiträge dieser WordPress-Seite'),
  wordpress: t('Andere WordPress-Webseite'),
  rss: t('RSS- oder Atom-Feed'),
  app: t('In der App schreiben'),
};

export function News({ settings, onSaved, onToast }: SectionProps) {
  const n = settings.news!;
  // Ältere Server nennen keine Auswahl: dann wie bisher Webseite oder Feed.
  const choices: NewsSourceType[] = n.sources ?? ['none', 'wordpress', 'rss'];
  const [source, setSource] = useState<NewsSourceType>(n.source);
  const [url, setUrl] = useState(n.url);
  const [result, setResult] = useState<string | null>(null);
  const [testing, setTesting] = useState(false);
  const { busy, error, setError, save } = useSave((s) => {
    // Knöpfe zum Schreiben gleich zeigen bzw. ausblenden, ohne die App neu zu laden.
    if (config && s.news) config.newsInApp = s.news.source === 'app' && !!config.features.news;
    // Adresse des Editors von WordPress gilt nur mit den Beiträgen der Seite; nach einem Wechsel dorthin bringt sie das nächste Laden.
    if (config && s.news && s.news.source !== 'site') config.newsEditorUrl = null;
    onSaved(s);
  }, onToast);
  const needsUrl = source === 'wordpress' || source === 'rss';
  const unsaved = source !== n.source || (needsUrl && url.trim() !== n.url);

  async function test() {
    setTesting(true);
    setResult(null);
    setError(null);
    try {
      const r = await api.testNews();
      setResult(tn('{count} Beitrag gefunden.', '{count} Beiträge gefunden.', r.count));
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setTesting(false);
    }
  }

  return (
    <Section
      id="news"
      title={newsTitle()}
      busy={busy}
      error={error}
      onSubmit={(e) => {
        e.preventDefault();
        if (needsUrl && !url.trim()) return setError(t('Bitte die Adresse angeben.'));
        void save({ news_source: source, ...(needsUrl ? { news_url: url.trim() } : {}) });
      }}
    >
      <label className="field">
        <span>{t('Quelle')}</span>
        <select value={source} onChange={(e) => setSource(e.target.value as NewsSourceType)}>
          {choices.map((c) => (
            <option key={c} value={c}>
              {NEWS_SOURCE_LABELS[c]}
            </option>
          ))}
        </select>
      </label>
      {needsUrl && (
        <label className="field">
          <span>{source === 'wordpress' ? t('Adresse der Webseite') : t('Adresse des Feeds')}</span>
          <input
            type="url"
            inputMode="url"
            required
            placeholder={source === 'wordpress' ? t('https://www.beispiel.de') : t('https://www.beispiel.de/feed')}
            value={url}
            onChange={(e) => setUrl(e.target.value)}
          />
        </label>
      )}
      {(n.source === 'wordpress' || n.source === 'rss') &&
        (unsaved ? (
          <p className="muted small">{t('Erst speichern, dann testen.')}</p>
        ) : (
          <button type="button" className="btn btn-secondary" onClick={test} disabled={testing}>
            {testing ? t('Prüft …') : t('Neuigkeiten testen')}
          </button>
        ))}
      {result && (
        <p className="small" role="status">
          {result}
        </p>
      )}
    </Section>
  );
}

/**
 * Sprachen der App: Die Basissprache der Kompanie (beim Anlegen gewählt) ist immer an; weitere schaltet der Admin hier
 * ein. Erst dann erscheint die Flagge in der Kopfzeile und die Wahl unter Meins → Konto. Namen und Inhalte bleiben, wo
 * nichts anderes eingetragen ist, in der Basissprache.
 */
export function Languages({ settings, onSaved, onToast }: SectionProps) {
  const base = baseLocale();
  const saved = settings.languages ?? { enabled: [base], available: [base] };
  const [enabled, setEnabled] = useState<Locale[]>(saved.enabled);
  const { busy, error, save } = useSave((s) => {
    if (config && s.languages) config.languages = s.languages.enabled;
    onSaved(s);
  }, onToast);
  const others = saved.available.filter((l) => l !== base);
  return (
    <Section
      id="sprachen"
      title={t('Sprachen')}
      busy={busy}
      error={error}
      onSubmit={(e) => {
        e.preventDefault();
        void save({ languages: enabled.join(',') });
      }}
    >
      <p className="small muted">
        {t(
          '{base} ist die Basissprache der Kompanie und immer eingeschaltet: In ihr schreibt ihr Inhalte und Namen. Mit einer weiteren Sprache erscheint oben eine Flagge zum Wechseln; jede Person wählt ihre Sprache selbst. Mails und Benachrichtigungen kommen in der Sprache, die jemand gewählt hat.',
          { base: baseLanguageLabel() },
        )}
      </p>
      <label className="toggle">
        <input type="checkbox" checked disabled />
        <span lang={base}>
          <Flag lang={base} /> {LANGUAGE_NAMES[base]}
        </span>
      </label>
      {others.map((l) => (
        <label key={l} className="toggle">
          <input
            type="checkbox"
            checked={enabled.includes(l)}
            onChange={(e) => setEnabled(e.target.checked ? [...enabled, l] : enabled.filter((x) => x !== l))}
          />
          <span lang={l}>
            <Flag lang={l} /> {LANGUAGE_NAMES[l]}
          </span>
        </label>
      ))}
    </Section>
  );
}

/**
 * Links auf Impressum und Datenschutzerklärung (z. B. die Seiten auf der Webseite der Kompanie). Die App zeigt sie allen,
 * auch ohne Anmeldung: auf der Anmeldeseite, im Konto und in der Hilfe. Ohne einen der Links ist die Statusseite gelb.
 */
export function Legal({ settings, onSaved, onToast }: SectionProps) {
  const saved = settings.legal ?? { imprint_url: '', privacy_url: '' };
  const [imprint, setImprint] = useState(saved.imprint_url);
  const [privacy, setPrivacy] = useState(saved.privacy_url);
  // Gleich sichtbar machen (Anmeldeseite, Konto, Hilfe), ohne die App neu zu laden.
  const { busy, error, save } = useSave((s) => {
    if (config && s.legal) config.legal = { imprint: s.legal.imprint_url || null, privacy: s.legal.privacy_url || null };
    onSaved(s);
  }, onToast);
  return (
    <Section
      id="rechtliches"
      title={t('Impressum und Datenschutz')}
      busy={busy}
      error={error}
      onSubmit={(e) => {
        e.preventDefault();
        void save({ legal_imprint_url: imprint.trim(), legal_privacy_url: privacy.trim() });
      }}
    >
      <label className="field">
        <span>{t('Impressum')}</span>
        <input
          type="url"
          inputMode="url"
          placeholder={t('https://www.beispiel.de/impressum')}
          value={imprint}
          onChange={(e) => setImprint(e.target.value)}
        />
      </label>
      <label className="field">
        <span>{t('Datenschutzerklärung')}</span>
        <input
          type="url"
          inputMode="url"
          placeholder={t('https://www.beispiel.de/datenschutz')}
          value={privacy}
          onChange={(e) => setPrivacy(e.target.value)}
        />
      </label>
    </Section>
  );
}
