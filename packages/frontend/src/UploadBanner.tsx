import { useEffect, useState } from 'react';
import { t } from './i18n';
import { onUploadProgress, resumeUploads, type UploadProgress } from './uploadQueue';

/**
 * Hinweis oben in der App, solange Bilder oder Videos für die Galerie noch hochgeladen werden (uploadQueue.ts): wie weit,
 * ob es im Hintergrund läuft, oder dass es weitergeht, sobald wieder Netz da ist.
 */
export default function UploadBanner() {
  const [p, setP] = useState<UploadProgress | null>(null);
  useEffect(() => onUploadProgress(setP), []);
  if (!p) return null;
  const step = { done: p.doneFiles, total: p.files };
  const text = p.background
    ? t('Lädt im Hintergrund hoch: {done} von {total} Dateien. Du kannst die App schließen.', step)
    : p.running
      ? p.share !== null
        ? t('Lädt hoch: {done} von {total} Dateien, aktuelle {percent} %', { ...step, percent: Math.floor(p.share * 100) })
        : t('Lädt hoch: {done} von {total} Dateien', step)
      : t('Hochladen unterbrochen: {done} von {total} Dateien. Geht weiter, sobald die App wieder Netz hat.', step);
  return (
    <div className="update-hint upload-hint" role="status">
      <div className="update-hint-text">
        <span>{text}</span>
      </div>
      {!p.running && !p.background && (
        <button className="btn btn-link" onClick={() => void resumeUploads()}>
          {t('Jetzt weiter')}
        </button>
      )}
    </div>
  );
}
