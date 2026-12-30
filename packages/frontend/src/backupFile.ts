import { t } from './i18n';

/**
 * Hochgeladene Sicherungsdatei: verschlüsselt (Storage\BackupCrypto, beginnt mit MAGIC) oder JSON wie bisher.
 * Sie geht in Stücken an den Server (chunkUpload.ts), eine verschlüsselte braucht dort das Passwort für Sicherungen.
 */
export const BACKUP_MAGIC = 'KOMPANIE-BACKUP-ENC\n';

export function isEncryptedBackup(bytes: Uint8Array): boolean {
  if (bytes.length < BACKUP_MAGIC.length) return false;
  for (let i = 0; i < BACKUP_MAGIC.length; i++) {
    if (bytes[i] !== BACKUP_MAGIC.charCodeAt(i)) return false;
  }
  return true;
}

/** Base64 in Stücken (String.fromCharCode mit zu vielen Argumenten sprengt sonst den Stack). */
export function toBase64(bytes: Uint8Array): string {
  let binary = '';
  const step = 0x8000;
  for (let i = 0; i < bytes.length; i += step) {
    binary += String.fromCharCode(...bytes.subarray(i, i + step));
  }
  return btoa(binary);
}

/** Ob die gewählte Datei eine verschlüsselte Sicherung ist (liest nur den Anfang). */
export async function isEncryptedFile(file: Blob): Promise<boolean> {
  return isEncryptedBackup(new Uint8Array(await file.slice(0, BACKUP_MAGIC.length).arrayBuffer()));
}

/** Inhalt einer Datei als Base64 (ohne „data:…;base64,“), über FileReader; auch für Dateien an die API (encodeFile). */
export function readBase64(file: Blob): Promise<string> {
  if (typeof FileReader === 'undefined') return file.arrayBuffer().then((b) => toBase64(new Uint8Array(b))); // Tests in Node
  return new Promise<string>((resolve, reject) => {
    const reader = new FileReader();
    // Nur der Base64-Teil: spart auf dem Server eine Kopie der Datei.
    reader.onload = () => resolve(String(reader.result).replace(/^data:[^,]*,/, ''));
    reader.onerror = () => reject(new Error(t('Die Datei konnte nicht gelesen werden.')));
    reader.readAsDataURL(file);
  });
}
