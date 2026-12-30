import { api } from './api';
import { uploadInChunks } from './chunkUpload';
import { t } from './i18n';

/**
 * Update-Paket hochladen statt herunterladen: in Stücken (jede Anfrage bleibt unter der Grenze des Servers). Der Server
 * spielt nur ein Paket ein, das genau so in der signierten Update-Liste steht.
 */
export const UPDATE_ACCEPT = '.zip,application/zip';

/**
 * Datei hochladen; gibt die Kennung der Sitzung zurück (für check und install). Bei einem Fehler ist die Sitzung gelöscht.
 *
 * @param onProgress Anteil 0 bis 1
 */
export async function uploadUpdatePackage(file: File, onProgress?: (share: number) => void): Promise<string> {
  if (!/\.zip$/i.test(file.name)) throw new Error(t('Bitte das Update-Paket als ZIP-Datei wählen (z. B. kompanie-app-standalone.zip).'));
  return uploadInChunks(file, { start: api.startUpdateUpload, chunk: api.updateUploadChunk, cancel: api.cancelUpdateUpload }, onProgress);
}
