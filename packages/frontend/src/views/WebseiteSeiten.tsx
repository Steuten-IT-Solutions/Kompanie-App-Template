import { useEffect, useState } from 'react';
import { api, type WebsiteInput, type WebsitePage, type WebsiteSettings } from '../api';
import { useDragSort } from '../dragSort';
import { isLocale, t } from '../i18n';
import { IconButton } from '../icons';
import { languageLabel } from '../language';

/** Eintrag im Formular: neue Seiten haben noch keine Adresse, der Server bildet sie aus dem Titel. */
type Entry = Pick<WebsitePage, 'id' | 'title' | 'slug' | 'menu' | 'public' | 'published' | 'index' | 'indexed'> &
  Partial<Pick<WebsitePage, 'versions' | 'kind'>>;
interface Draft {
  home: number | null;
  imprint: number | null;
  privacy: number | null;
  image: { uid: string; url: string } | null;
  pages: Entry[];
  contact: string;
}

const draftOf = (site: WebsiteSettings): Draft => ({
  home: site.home_page_id,
  imprint: site.imprint_page_id,
  privacy: site.privacy_page_id,
  image: site.header_image,
  pages: site.site_pages,
  contact: site.contact.email,
});

/** Neuigkeiten, Termine oder Galerie der App oder das Kontaktformular statt einer eigenen Seite */
const isArea = (p: Entry): boolean => p.kind !== undefined && p.kind !== 'page';

/** Was gespeichert wird (PATCH /admin/website). */
export function websiteInput(d: Draft): Required<WebsiteInput> {
  return {
    home_page_id: d.home,
    imprint_page_id: d.imprint,
    privacy_page_id: d.privacy,
    pages: d.pages.map((p) => ({
      id: p.id,
      slug: p.slug.trim(),
      menu: p.menu,
      index: p.index,
      slugs: Object.fromEntries(Object.entries(p.versions ?? {}).map(([lang, v]) => [lang, v.slug.trim()])),
    })),
    header_image: d.image?.uid ?? null,
    contact_email: d.contact.trim(),
  };
}

const label = (lang: string): string => (isLocale(lang) ? languageLabel(lang) : lang);

/** Stand der weiteren Sprachen: online, oder welche Fassungen dort noch fehlen. */
function WebsiteLanguages({ site }: { site: WebsiteSettings }) {
  const names = { home: t('Startseite'), imprint: t('Impressum'), privacy: t('Datenschutzerklärung') };
  return (
    <section className="card settings-section">
      <h3>{t('Weitere Sprachen')}</h3>
      {site.languages.map((l) => (
        <p key={l.locale}>
          {l.online ? (
            <>
              {t('Auf {language} ist die Webseite online:', { language: label(l.locale) })}{' '}
              <a href={l.url} target="_blank" rel="noopener noreferrer">
                {l.url.replace(/^https?:\/\//, '')}
              </a>
            </>
          ) : (
            t('Auf {language} ist die Webseite noch nicht online. Dort fehlt: {missing}.', {
              language: label(l.locale),
              missing: l.missing.map((m) => names[m]).join(', '),
            })
          )}
        </p>
      ))}
      <p className="muted small">
        {t('Eine Seite gibt es in einer weiteren Sprache, sobald ihr Titel übersetzt ist. Übersetzt wird unter Einstellungen → Sprachen.')}
      </p>
    </section>
  );
}

/**
 * Seiten der Webseite (Issue #273): Startseite, welche eigenen Seiten sonst dort stehen, unter welcher Adresse, welche im
 * Menü und in welcher Reihenfolge, dazu Impressum und Datenschutz (Pflicht, bevor die Webseite online geht). Alles mit
 * einem Speichern, damit beim Speichern des einen keine Eingabe beim anderen verloren geht.
 */
export function WebsitePagesForm({
  site,
  busy,
  onSave,
}: {
  site: WebsiteSettings;
  busy: boolean;
  onSave: (data: WebsiteInput) => Promise<void>;
}) {
  const [draft, setDraft] = useState<Draft>(() => draftOf(site));
  useEffect(() => setDraft(draftOf(site)), [site]);
  const patch = (p: Partial<Draft>) => setDraft((d) => ({ ...d, ...p }));
  const setPages = (change: (list: Entry[]) => Entry[]) => setDraft((d) => ({ ...d, pages: change(d.pages) }));
  const sort = useDragSort(draft.pages, (pages) => patch({ pages }), busy);

  const changed = JSON.stringify(websiteInput(draft)) !== JSON.stringify(websiteInput(draftOf(site)));
  const fixed = [draft.home, draft.imprint, draft.privacy];
  const addable = site.pages.filter((p) => !draft.pages.some((e) => e.id === p.id));
  const areas = site.areas.filter(
    (a) => (a.kind === 'contact' ? site.contact.mail && draft.contact.trim() !== '' : a.visible) && !draft.pages.some((e) => e.id === a.id),
  );
  const prefix = (site.url ?? '').replace(/^https?:\/\//, '') + (site.addresses.short ? '' : '?page=');
  const setSlug = (id: number, lang: string, slug: string) =>
    setPages((list) =>
      list.map((x) =>
        x.id === id && x.versions?.[lang] ? { ...x, versions: { ...x.versions, [lang]: { ...x.versions[lang], slug } } } : x,
      ),
    );

  /** Gewählte Startseite und Rechtliches gleich in der Liste zeigen (auf der Webseite sind sie immer). */
  function choose(key: 'home' | 'imprint' | 'privacy', value: string) {
    const id = value === '' ? null : Number(value);
    const page = addable.find((p) => p.id === id);
    patch({
      [key]: id,
      ...(page ? { pages: [...draft.pages, { ...page, slug: '', menu: key === 'home', public: true, published: true, index: null }] } : {}),
    });
  }

  const [uploading, setUploading] = useState(false);
  const [imageError, setImageError] = useState<string | null>(null);
  async function upload(file: File | null) {
    if (!file) return;
    setUploading(true);
    setImageError(null);
    try {
      patch({ image: await api.uploadRichImage(file) });
    } catch (e) {
      setImageError((e as Error).message);
    } finally {
      setUploading(false);
    }
  }

  const choice = (label: string, key: 'home' | 'imprint' | 'privacy', none: string) => (
    <label className="field">
      <span>{label}</span>
      <select value={draft[key] ?? ''} onChange={(e) => choose(key, e.target.value)}>
        <option value="">{none}</option>
        {site.pages.map((p) => (
          <option key={p.id} value={p.id}>
            {p.title}
          </option>
        ))}
      </select>
    </label>
  );

  return (
    <form
      className="stack"
      onSubmit={(e) => {
        e.preventDefault();
        void onSave(websiteInput(draft));
      }}
    >
      <section className="card settings-section">
        <h3>{t('Startseite')}</h3>
        {choice(t('Seite'), 'home', t('Keine'))}
        <p className="muted small">
          {t('Die Webseite zeigt die Seite so, wie Gäste sie in der App sehen. Blöcke nur für Mitglieder fehlen dort.')}
        </p>
        {site.home_page_missing && (
          <p className="form-error">
            {t('Die gewählte Startseite gibt es nicht mehr, sie ist nur für Mitglieder oder ein Entwurf. Bitte eine andere wählen.')}
          </p>
        )}
        <div className="field">
          <span>{t('Kopfbild (optional)')}</span>
          {draft.image && <img className="website-header-image" src={draft.image.url} alt={t('Kopfbild')} />}
          <div className="button-row">
            <label className="btn btn-small btn-secondary">
              {uploading ? t('Lädt …') : draft.image ? t('Bild ersetzen') : t('Bild wählen')}
              <input
                type="file"
                accept=".jpg,.jpeg,.png,.webp"
                hidden
                aria-label={t('Kopfbild')}
                disabled={uploading || busy}
                onChange={(e) => {
                  void upload(e.target.files?.[0] ?? null);
                  e.target.value = '';
                }}
              />
            </label>
            {draft.image && (
              <button type="button" className="btn btn-small btn-secondary" disabled={busy} onClick={() => patch({ image: null })}>
                {t('Bild entfernen')}
              </button>
            )}
          </div>
          <small className="muted">
            {t('Es steht über die ganze Breite oben auf der Startseite. Am besten passt ein Bild im Querformat.')}
          </small>
        </div>
        {imageError && (
          <p className="form-error" role="alert">
            {imageError}
          </p>
        )}
      </section>

      <section className="card settings-section">
        <h3>{t('Impressum und Datenschutz')}</h3>
        {site.legal.message ? (
          <p className="form-error">{site.legal.message}</p>
        ) : (
          <p className="muted small">{t('Beides ist da und steht im Fuß jeder Seite der Webseite.')}</p>
        )}
        {choice(t('Impressum'), 'imprint', t('Link aus den Einstellungen'))}
        {choice(t('Datenschutzerklärung'), 'privacy', t('Link aus den Einstellungen'))}
        <p className="muted small">
          {t('Den Link tragt ihr unter Einstellungen → Impressum und Datenschutz ein. Eine Seite, die ihr hier wählt, hat Vorrang.')}
        </p>
      </section>

      <section className="card settings-section">
        <h3>{t('Kontaktformular')}</h3>
        {site.contact.mail ? (
          <>
            <label className="field">
              <span>{t('Nachrichten gehen an')}</span>
              <input
                type="email"
                value={draft.contact}
                maxLength={100}
                autoCapitalize="none"
                autoComplete="off"
                onChange={(e) => patch({ contact: e.target.value })}
              />
            </label>
            <p className="muted small">
              {t(
                'Besucher schreiben euch darüber eine E-Mail. Die App speichert die Nachricht nicht. Tragt hier die Adresse ein und fügt unten unter „Seiten und Menü“ die Seite „Kontakt“ hinzu.',
              )}
            </p>
            <p className="muted small">{t('Bitte nennt das Kontaktformular in eurer Datenschutzerklärung.')}</p>
          </>
        ) : (
          <p className="muted">
            {t(
              'Damit Besucher euch über die Webseite schreiben können, richtet bitte zuerst den Mailversand unter Einstellungen → E-Mail ein.',
            )}
          </p>
        )}
      </section>

      {site.languages.length > 0 && <WebsiteLanguages site={site} />}

      <section className="card settings-section">
        <h3>{t('Seiten und Menü')}</h3>
        <p className="muted small">
          {t('Diese Seiten stehen auf der Webseite. Im Menü erscheinen sie in dieser Reihenfolge; zum Verschieben am Griff ziehen.')}
        </p>
        <p className="muted small">
          {t(
            'Seiten mit Ansprechpartnern und die Galerie stehen von selbst nicht in Suchmaschinen wie Google, bis ihr das Häkchen „In Suchmaschinen“ setzt.',
          )}
        </p>
        {draft.pages.length > 0 && (
          <ul className="card-list website-pages">
            {draft.pages.map((p, i) => (
              <li key={p.id} {...sort.itemProps(i, 'card row')}>
                {draft.pages.length > 1 && sort.handle(i, p.title)}
                <div className="row-main stack">
                  <div className="row-title">
                    {p.title} {p.id === draft.home && <span className="badge">{t('Startseite')}</span>}{' '}
                    {p.id === draft.imprint && <span className="badge">{t('Impressum')}</span>}{' '}
                    {p.id === draft.privacy && <span className="badge">{t('Datenschutz')}</span>}{' '}
                    {isArea(p) && <span className="badge">{p.kind === 'contact' ? t('Formular') : t('Liste aus der App')}</span>}
                  </div>
                  {!p.public && (
                    <p className="form-error">
                      {p.kind === 'contact'
                        ? t('Fehlt auf der Webseite: Es ist keine E-Mail-Adresse eingetragen, oder der Mailversand ist nicht eingerichtet.')
                        : isArea(p)
                          ? t('Fehlt auf der Webseite: Der Bereich ist aus, oder Gäste dürfen ihn nicht sehen.')
                          : p.published
                            ? t('Diese Seite ist nur noch für Mitglieder und fehlt deshalb auf der Webseite.')
                            : t('Diese Seite ist ein Entwurf. Auf der Webseite erscheint sie, sobald sie veröffentlicht ist.')}
                    </p>
                  )}
                  {p.id !== draft.home && (
                    <label className="field">
                      <span>{t('Adresse')}</span>
                      <div className="website-address">
                        <span className="muted small">{prefix}</span>
                        <input
                          type="text"
                          value={p.slug}
                          maxLength={60}
                          autoCapitalize="none"
                          autoCorrect="off"
                          spellCheck={false}
                          placeholder={t('von selbst aus dem Titel')}
                          onChange={(e) => setPages((list) => list.map((x) => (x.id === p.id ? { ...x, slug: e.target.value } : x)))}
                        />
                      </div>
                    </label>
                  )}
                  {p.versions &&
                    site.languages.map(({ locale: lang }) => {
                      const v = p.versions?.[lang];
                      const language = label(lang);
                      if (!v) {
                        return (
                          <p key={lang} className="muted small">
                            {t('Noch nicht auf {language}', { language })}
                          </p>
                        );
                      }
                      return (
                        <div key={lang} className="stack">
                          {p.id !== draft.home && (
                            <label className="field">
                              <span>{t('Adresse auf {language}', { language })}</span>
                              <div className="website-address">
                                <span className="muted small">
                                  {prefix}
                                  {lang}/
                                </span>
                                <input
                                  type="text"
                                  value={v.slug}
                                  maxLength={60}
                                  autoCapitalize="none"
                                  autoCorrect="off"
                                  spellCheck={false}
                                  placeholder={t('von selbst aus dem Titel')}
                                  onChange={(e) => setSlug(p.id, lang, e.target.value)}
                                />
                              </div>
                            </label>
                          )}
                          {v.partly && (
                            <p className="muted small">
                              {t('Auf {language} fehlen noch Texte. Besucher sehen sie in der Basissprache.', { language })}
                            </p>
                          )}
                        </div>
                      );
                    })}
                  <div className="row-actions website-page-actions">
                    <label className="toggle">
                      <input
                        type="checkbox"
                        checked={p.menu}
                        onChange={(e) => setPages((list) => list.map((x) => (x.id === p.id ? { ...x, menu: e.target.checked } : x)))}
                      />
                      <span>{t('Im Menü')}</span>
                    </label>
                    <label className="toggle">
                      <input
                        type="checkbox"
                        checked={p.index ?? p.indexed}
                        onChange={(e) => setPages((list) => list.map((x) => (x.id === p.id ? { ...x, index: e.target.checked } : x)))}
                      />
                      <span>{t('In Suchmaschinen')}</span>
                    </label>
                    {!fixed.includes(p.id) && (
                      <IconButton
                        icon="delete"
                        label={t('„{title}“ von der Webseite nehmen', { title: p.title })}
                        disabled={busy}
                        onClick={() => setPages((list) => list.filter((x) => x.id !== p.id))}
                      />
                    )}
                  </div>
                </div>
              </li>
            ))}
          </ul>
        )}
        {addable.length + areas.length > 0 && (
          <label className="field">
            <span>{t('Seite hinzufügen')}</span>
            <select
              value=""
              disabled={busy}
              onChange={(e) => {
                const page = addable.find((p) => String(p.id) === e.target.value);
                if (page) setPages((list) => [...list, { ...page, slug: '', menu: true, public: true, published: true, index: null }]);
                const area = areas.find((a) => String(a.id) === e.target.value);
                if (area)
                  setPages((list) => [
                    ...list,
                    { ...area, slug: '', menu: true, public: true, published: true, index: null, indexed: area.kind !== 'gallery' },
                  ]);
              }}
            >
              <option value="">{t('Bitte wählen')}</option>
              {areas.map((a) => (
                <option key={a.id} value={a.id}>
                  {a.kind === 'news'
                    ? t('{title} (Liste der Neuigkeiten)', { title: a.title })
                    : a.kind === 'events'
                      ? t('{title} (Liste der öffentlichen Termine)', { title: a.title })
                      : a.kind === 'contact'
                        ? t('{title} (Kontaktformular)', { title: a.title })
                        : t('{title} (Alben mit öffentlichen Bildern)', { title: a.title })}
                </option>
              ))}
              {addable.map((p) => (
                <option key={p.id} value={p.id}>
                  {p.title}
                </option>
              ))}
            </select>
            {areas.some((a) => a.kind !== 'contact') && (
              <small className="muted">
                {t(
                  'Die Listen der Neuigkeiten, Termine und Alben bleiben von selbst aktuell. Besucher sehen dort, was Gäste auch in der App sehen.',
                )}
              </small>
            )}
          </label>
        )}
      </section>

      <button className="btn btn-block" type="submit" disabled={busy || !changed}>
        {t('Speichern')}
      </button>
    </form>
  );
}
