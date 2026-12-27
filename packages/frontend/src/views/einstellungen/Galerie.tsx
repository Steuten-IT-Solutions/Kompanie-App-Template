import { useEffect, useRef, useState } from 'react';
import { t, tn } from '../../i18n';
import { api, applyGallerySubmissions, type AdminSettings, type FailedPhoto, type GallerySourceType } from '../../api';
import { Loading } from '../../ui';
import { formatBytes } from '../../format';
import { confirmAsk } from '../../ask';
import { GoogleLink, Section, googleAccessLabel, sec, type SectionProps, useSave, withPart } from './gemeinsam';

/** Wo hochgeladene Bilder und Einreichungen landen: eigener Server oder Google Drive (Drive als Quelle, voller Zugriff). */
function GalleryStore({ g }: { g: AdminSettings['gallery'] }) {
  const d = g.drive;
  const onServer = formatBytes(g.media_bytes ?? 0);
  if (g.store === 'drive' && d) {
    return (
      <div className="small">
        <p>
          <strong>{t('Ablageort:')}</strong>{' '}
          {t(
            'Google Drive. Hochgeladene Bilder und Videos kommen in den Ordner ihres Albums. Offene Einreichungen liegen im Ordner „Einreichungen“ in der Ablage des verbundenen Google-Kontos und kommen bei der Freigabe ins Album.',
          )}
        </p>
        {d.waiting > 0 && (
          <p className="muted">
            {tn(
              '{count} Datei wartet noch auf dem Server und kommt im Hintergrund nach Drive (belegt {size}).',
              '{count} Dateien warten noch auf dem Server und kommen im Hintergrund nach Drive (belegt {size}).',
              d.waiting,
              { size: onServer },
            )}{' '}
            {t('Alben, die nur in der App angelegt sind, bleiben vorerst auf dem Server.')}
          </p>
        )}
        {d.error && (
          <p className="form-error" role="alert">
            {t('Letzter Versuch, Dateien nach Drive zu bringen: {error}', { error: d.error })}
          </p>
        )}
      </div>
    );
  }
  return (
    <div className="small">
      <p>
        <strong>{t('Ablageort:')}</strong>{' '}
        {t(
          'eigener Server. Hochgeladene Bilder belegen {size}. Die App setzt keine Grenze; behalte den Speicherplatz deines Webspace im Blick. Sie sind in der Sicherung enthalten.',
          { size: onServer },
        )}
      </p>
      {d?.needs_reconnect && (
        <p>
          {withPart(
            t(
              'Damit hochgeladene Bilder und Einreichungen in Google Drive landen, braucht die App vollen Zugriff auf Drive: unter {link} die Verbindung trennen und neu mit Google verbinden, dabei das Häkchen für Google Drive setzen. Mit einem Dienstkonto geht das nicht, es hat in Drive keinen eigenen Speicherplatz.',
            ),
            <GoogleLink />,
          )}
        </p>
      )}
    </div>
  );
}

/** showFailed: Liste der nicht geladenen Dateien gleich aufgeklappt (Link aus „Zustand der App“) */
export function Gallery({ settings, onSaved, onToast, showFailed = false }: SectionProps & { showFailed?: boolean }) {
  const g = settings.gallery;
  const [root, setRoot] = useState(g.root);
  const [source, setSource] = useState<GallerySourceType>(g.source ?? 'drive');
  const [downloads, setDownloads] = useState(!!g.downloads);
  const [submissions, setSubmissions] = useState(!!g.submissions);
  // Gespeicherten Haken „Einreichen erlauben“ übernehmen: Knopf „einreichen“ in der Galerie
  useEffect(() => {
    if (g.submissions !== undefined) applyGallerySubmissions(g.submissions);
  }, [g.submissions]);
  const [progress, setProgress] = useState<string | null>(null);
  const [syncing, setSyncing] = useState(false);
  const { busy, error, setError, save } = useSave(onSaved, onToast);
  const access = googleAccessLabel(settings.google);

  async function sync() {
    setSyncing(true);
    setError(null);
    try {
      // Erst abgleichen, dann so lange aufbereiten, bis nichts mehr aussteht.
      let r = await api.syncGallery(false);
      setProgress(
        t('{albums} Alben, {photos} Bilder und Videos gefunden – {pending} werden noch aufbereitet …', {
          albums: r.albums,
          photos: r.photos,
          pending: r.pending,
        }),
      );
      for (let round = 0; r.pending > 0 && r.processed > 0 && round < 50; round++) {
        r = await api.syncGallery(true);
        setProgress(
          t('{albums} Alben, {photos} Bilder und Videos – noch {pending} …', { albums: r.albums, photos: r.photos, pending: r.pending }),
        );
      }
      const parts = [t('{albums} Alben, {photos} Bilder und Videos.', { albums: r.albums, photos: r.photos })];
      if (r.pending > 0) parts.push(t('{count} Bilder werden stündlich automatisch weiter aufbereitet.', { count: r.pending }));
      if (r.failed > 0) parts.push(t('{count} Dateien ließen sich nicht laden (Liste unten).', { count: r.failed }));
      const details = parts.join(' ');
      setProgress(r.pending > 0 || r.failed > 0 ? t('Abgeglichen: {details}', { details }) : t('Fertig: {details}', { details }));
      onSaved(await api.settings()); // Stand des Abgleichs (z. B. alte Fehlermeldung) aktualisieren
    } catch (err) {
      setError((err as Error).message);
      setProgress(null);
    } finally {
      setSyncing(false);
    }
  }

  return (
    <Section
      id="galerie"
      title={sec.gallery}
      busy={busy}
      error={error}
      onSubmit={async (e) => {
        e.preventDefault();
        if (
          source === 'server' &&
          (g.source ?? 'drive') === 'drive' &&
          !(await confirmAsk(
            t('Nur noch der eigene Server? Alben und Bilder aus Google Drive verschwinden aus der App; hochgeladene Bilder bleiben.'),
          ))
        )
          return;
        void save(
          g.source === undefined
            ? { gallery_root: root.trim() }
            : {
                gallery_source: source,
                ...(source === 'drive' ? { gallery_root: root.trim() } : {}),
                ...(g.downloads !== undefined ? { gallery_downloads: downloads ? '1' : '0' } : {}),
                ...(g.submissions !== undefined ? { gallery_submissions: submissions ? '1' : '0' } : {}),
              },
        );
      }}
    >
      {g.source !== undefined && (
        <>
          <label className="field">
            <span>{t('Quelle')}</span>
            <select value={source} onChange={(e) => setSource(e.target.value as GallerySourceType)}>
              <option value="drive">{t('Google Drive (dazu Alben der App)')}</option>
              <option value="server">{t('Eigener Server (nur Alben der App)')}</option>
            </select>
          </label>
          <GalleryStore g={g} />
        </>
      )}
      {source === 'drive' && (
        <>
          <p className="small">
            {access
              ? withPart(t('Gelesen wird über {access} ({link}).', { access }), <GoogleLink />)
              : withPart(
                  t('Noch kein Zugang zu Google: zuerst unter {link} mit Google verbinden oder ein Dienstkonto hinterlegen.'),
                  <GoogleLink />,
                )}
          </p>
          <label className="field">
            <span>{t('Link zum Galerie-Ordner')}</span>
            <input
              type="text"
              autoComplete="off"
              placeholder="https://drive.google.com/drive/folders/…"
              value={root}
              onChange={(e) => setRoot(e.target.value)}
            />
          </label>
        </>
      )}
      {g.downloads !== undefined && (
        <label className="toggle feature-toggle">
          <input type="checkbox" checked={downloads} onChange={(e) => setDownloads(e.target.checked)} />
          <span>
            {t('Knöpfe zum Herunterladen zeigen')}
            <span className="small muted feature-desc">
              {t(
                'Wer die {section} sieht, kann dann jedes Bild und Video in der Großansicht und jedes Album als ZIP herunterladen (Bilder in Originalauflösung, Videos unverändert).',
                { section: sec.gallery },
              )}
            </span>
          </span>
        </label>
      )}
      {g.submissions !== undefined && (
        <label className="toggle feature-toggle">
          <input type="checkbox" checked={submissions} onChange={(e) => setSubmissions(e.target.checked)} />
          <span>
            {t('Einreichen von Bildern und Videos durch Mitglieder erlauben')}
            <span className="small muted feature-desc">
              {t(
                'Wer das Recht „Bilder und Videos einreichen“ hat, kann dann Bilder und Videos für die {section} einreichen. Sie erscheinen erst, wenn jemand sie unter „Einreichungen prüfen“ freigibt.',
                { section: sec.gallery },
              )}
            </span>
          </span>
        </label>
      )}
      {source === 'drive' && g.status.error && (
        <p className="form-error small">{t('Letzter Abgleich: {error}', { error: g.status.error })}</p>
      )}
      {g.configured && source === 'drive' && (
        <button type="button" className="btn btn-secondary" onClick={sync} disabled={syncing}>
          {syncing ? t('Gleicht ab …') : t('Jetzt abgleichen')}
        </button>
      )}
      {progress && (
        <p className="small" role="status">
          {progress}
        </p>
      )}
      {(g.status.failed ?? 0) > 0 && (
        <FailedPhotos
          key={g.status.failed}
          count={g.status.failed ?? 0}
          show={showFailed}
          disabled={syncing}
          onRetry={async () => {
            await api.retryGallery();
            await sync();
          }}
        />
      )}
    </Section>
  );
}

/**
 * Bilder und Videos, die sich nicht laden ließen: Dateiname, Album, Fehlermeldung und Link zur Datei in Google Drive. Die Liste
 * lädt erst beim Aufklappen; mit show ist sie gleich offen und die Seite scrollt hin. „Erneut versuchen“ reiht alle wieder ein, auch nach mehreren gescheiterten Versuchen.
 */
function FailedPhotos({
  count,
  show,
  disabled,
  onRetry,
}: {
  count: number;
  show: boolean;
  disabled: boolean;
  onRetry: () => Promise<void>;
}) {
  const box = useRef<HTMLDetailsElement>(null);
  const [open, setOpen] = useState(show);
  const [list, setList] = useState<{ photos: FailedPhoto[]; total: number } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [retrying, setRetrying] = useState(false);

  useEffect(() => {
    if (!open || list) return;
    api.galleryFailed().then(setList, (err: Error) => setError(err.message));
  }, [open, list]);

  // Erst mit der Liste scrollen: Vorher ist die Seite dafür oft noch zu kurz.
  useEffect(() => {
    if (show && list) box.current?.scrollIntoView({ block: 'start' });
  }, [show, list]);

  return (
    <details ref={box} className="gallery-failed" open={open} onToggle={(e) => setOpen(e.currentTarget.open)}>
      <summary>{tn('{count} Datei ließ sich nicht laden – anzeigen', '{count} Dateien ließen sich nicht laden – anzeigen', count)}</summary>
      {error && (
        <p className="form-error small" role="alert">
          {error}
        </p>
      )}
      {open && !list && !error && <Loading shape="text" />}
      {list && (
        <>
          <ul className="gallery-failed-list">
            {list.photos.map((p) => (
              <li key={p.id}>
                <strong>{p.name}</strong>
                <span className="small muted">
                  {' '}
                  {p.album || t('ohne Album')}
                  {p.intern && ` (${t('intern')})`}
                  {!p.unsupported && ` · ${tn('{count} Versuch', '{count} Versuche', p.attempts)}`}
                </span>
                <br />
                <span className="small">{p.error || t('ohne Fehlermeldung')}</span>{' '}
                {p.drive_url ? (
                  <a className="small" href={p.drive_url} target="_blank" rel="noopener noreferrer">
                    {t('In Google Drive öffnen')}
                  </a>
                ) : (
                  <span className="small muted">{t('hochgeladen')}</span>
                )}
              </li>
            ))}
          </ul>
          {list.total > list.photos.length && (
            <p className="small muted">
              {t('Gezeigt werden die ersten {count} von {total}.', { count: list.photos.length, total: list.total })}
            </p>
          )}
        </>
      )}
      <button
        type="button"
        className="btn btn-secondary"
        disabled={disabled || retrying}
        onClick={() => {
          setRetrying(true);
          setError(null);
          onRetry()
            .catch((err: Error) => setError(err.message))
            .finally(() => setRetrying(false));
        }}
      >
        {retrying ? t('Wird erneut versucht …') : t('Alle erneut versuchen')}
      </button>
    </details>
  );
}
