import { useEffect, useState } from 'react';
import { api, can } from '../api';
import { goBack, navigate } from '../router';
import { ErrorBox, Loading, useAsync } from '../ui';
import { countFiles, isVideoFile, uploadAlbumVideo } from '../videoUpload';
import { t, tn } from '../i18n';
import { clearSharedFiles, readSharedFiles, type SharedFiles } from '../sharedFiles';

/**
 * Bilder und Videos, die jemand mit dem Recht, die Galerie zu verwalten (canManageGallery), über das Teilen-Menü des
 * Handys an die App geschickt hat (#/galerie/geteilt, sharedFiles.ts): direkt in ein Album hochladen, ohne Prüfung, wie
 * unter Galerie → Alben. Wer auch einreichen darf, kann stattdessen zum Einreichen wechseln; die Dateien bleiben dabei
 * ausgewählt. Ohne dieses Recht zeigt die App unter dieser Adresse das Einreichen.
 */
export default function GalerieGeteilt({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload } = useAsync(api.galleryAlbums, []);
  const [shared, setShared] = useState<SharedFiles | null>(null);
  const [files, setFiles] = useState<File[]>([]);
  const [album, setAlbum] = useState('');
  const [intern, setIntern] = useState(false);
  const [progress, setProgress] = useState<string | null>(null);
  const [formError, setFormError] = useState<string | null>(null);

  useEffect(() => {
    let gone = false;
    readSharedFiles()
      .then((found) => {
        if (gone) return;
        setShared(found);
        setFiles(found.files);
      })
      .catch(() => !gone && setShared({ files: [], skipped: 0 }));
    return () => {
      gone = true;
    };
  }, []);

  async function upload() {
    const albumId = Number(album);
    setFormError(null);
    let done = 0;
    try {
      for (const f of files) {
        const label = files.length > 1 ? t('Lädt {current} von {total} …', { current: done + 1, total: files.length }) : t('Lädt …');
        setProgress(label);
        if (isVideoFile(f)) {
          await uploadAlbumVideo(f, { albumId, intern, onProgress: (share) => setProgress(`${label} ${Math.floor(share * 100)} %`) });
        } else {
          await api.uploadGalleryPhoto(albumId, f, intern);
        }
        done++;
      }
      await clearSharedFiles();
      onToast(t('{files} hochgeladen', { files: countFiles(files) }));
      navigate(`galerie/${albumId}`);
    } catch (e) {
      const message = (e as Error).message;
      // Schon hochgeladene nicht noch einmal anbieten
      setFiles(files.slice(done));
      setFormError(done > 0 ? t('{count} hochgeladen, dann: {message}', { count: done, message }) : message);
    } finally {
      setProgress(null);
    }
  }

  const busy = progress !== null;
  const albums = data?.albums ?? [];

  return (
    <div className="gallery-submissions">
      <button className="btn btn-link back" onClick={() => goBack('galerie')}>
        {t('‹ Alle Alben')}
      </button>
      <form
        className="card form gallery-submit"
        onSubmit={(e) => {
          e.preventDefault();
          void upload();
        }}
      >
        <h2>{t('Geteilte Bilder und Videos hochladen')}</h2>
        {(loading && !data) || shared === null ? (
          <Loading shape="text" />
        ) : error ? (
          <ErrorBox message={error} onRetry={reload} />
        ) : (
          <>
            <p className="small" role="status">
              {files.length > 0
                ? t('{files} aus dem Teilen. Sie kommen ohne Prüfung direkt ins Album.', { files: countFiles(files) })
                : t('Keine geteilten Bilder oder Videos (mehr) da.')}
              {shared.skipped > 0 && ' '}
              {shared.skipped > 0 &&
                tn(
                  '{count} geteilte Datei hat ein Format, das die Galerie nicht annimmt.',
                  '{count} geteilte Dateien haben ein Format, das die Galerie nicht annimmt.',
                  shared.skipped,
                )}
            </p>
            {files.length > 0 && (
              <ul className="small muted">
                {files.map((f, i) => (
                  <li key={i}>{f.name}</li>
                ))}
              </ul>
            )}
            {albums.length === 0 ? (
              <p className="muted small">{t('Noch keine Alben.')}</p>
            ) : (
              <label className="field">
                <span>{t('Album')}</span>
                <select value={album} onChange={(e) => setAlbum(e.target.value)} required disabled={busy}>
                  <option value="">{t('Bitte wählen …')}</option>
                  {albums.map((a) => (
                    <option key={a.id} value={a.id}>
                      {a.year} · {a.title}
                    </option>
                  ))}
                </select>
              </label>
            )}
            <label className="toggle">
              <input type="checkbox" checked={intern} onChange={(e) => setIntern(e.target.checked)} disabled={busy} />
              <span>{t('Nur für Mitglieder (intern)')}</span>
            </label>
            {formError && (
              <p className="form-error small" role="alert">
                {formError}
              </p>
            )}
            <button className="btn btn-primary" type="submit" disabled={busy || files.length === 0 || album === ''}>
              {progress ?? t('Hochladen')}
            </button>
            {can('submit_gallery') && files.length > 0 && !busy && (
              <button type="button" className="btn btn-link" onClick={() => navigate('galerie/einreichen')}>
                {t('Stattdessen zur Prüfung einreichen')}
              </button>
            )}
          </>
        )}
      </form>
    </div>
  );
}
