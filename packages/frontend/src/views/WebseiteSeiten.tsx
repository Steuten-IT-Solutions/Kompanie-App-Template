import { useEffect, useState } from 'react';
import { api, type WebsiteInput, type WebsitePage, type WebsiteSettings } from '../api';
import { useDragSort } from '../dragSort';
import { t } from '../i18n';
import { IconButton } from '../icons';

/** Eintrag im Formular: neue Seiten haben noch keine Adresse, der Server bildet sie aus dem Titel. */
type Entry = Pick<WebsitePage, 'id' | 'title' | 'slug' | 'menu' | 'public' | 'published' | 'index' | 'indexed'>;
interface Draft {
  home: number | null;
  imprint: number | null;
  privacy: number | null;
  image: { uid: string; url: string } | null;
  pages: Entry[];
}

const draftOf = (site: WebsiteSettings): Draft => ({
  home: site.home_page_id,
  imprint: site.imprint_page_id,
  privacy: site.privacy_page_id,
  image: site.header_image,
  pages: site.site_pages,
});

/** Was gespeichert wird (PATCH /admin/website). */
export function websiteInput(d: Draft): Required<WebsiteInput> {
  return {
    home_page_id: d.home,
    imprint_page_id: d.imprint,
    privacy_page_id: d.privacy,
    pages: d.pages.map((p) => ({ id: p.id, slug: p.slug.trim(), menu: p.menu, index: p.index })),
    header_image: d.image?.uid ?? null,
  };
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
  const prefix = (site.url ?? '').replace(/^https?:\/\//, '') + (site.addresses.short ? '' : '?page=');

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
        <h3>{t('Seiten und Menü')}</h3>
        <p className="muted small">
          {t('Diese Seiten stehen auf der Webseite. Im Menü erscheinen sie in dieser Reihenfolge; zum Verschieben am Griff ziehen.')}
        </p>
        <p className="muted small">
          {t(
            'Seiten mit Ansprechpartnern stehen von selbst nicht in Suchmaschinen wie Google, bis ihr das Häkchen „In Suchmaschinen“ setzt.',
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
                    {p.id === draft.privacy && <span className="badge">{t('Datenschutz')}</span>}
                  </div>
                  {!p.public && (
                    <p className="form-error">
                      {p.published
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
        {addable.length > 0 && (
          <label className="field">
            <span>{t('Seite hinzufügen')}</span>
            <select
              value=""
              disabled={busy}
              onChange={(e) => {
                const page = addable.find((p) => String(p.id) === e.target.value);
                if (page) setPages((list) => [...list, { ...page, slug: '', menu: true, public: true, published: true, index: null }]);
              }}
            >
              <option value="">{t('Bitte wählen')}</option>
              {addable.map((p) => (
                <option key={p.id} value={p.id}>
                  {p.title}
                </option>
              ))}
            </select>
          </label>
        )}
      </section>

      <button className="btn btn-block" type="submit" disabled={busy || !changed}>
        {t('Speichern')}
      </button>
    </form>
  );
}
