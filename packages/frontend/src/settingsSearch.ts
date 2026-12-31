import { t } from './i18n';

/**
 * Suche in der Übersicht der Einstellungen: was auf den Seiten einzustellen ist, mit den Texten, die dort stehen
 * (test/settingsSearch.test.ts prüft, dass es sie noch gibt). words: andere Wörter, unter denen man es suchen könnte.
 */
export type SettingsEntry = { page: string; label: string; words?: string };

export const SETTINGS_ENTRIES: readonly SettingsEntry[] = [
  { page: 'aussehen', label: t('Name der Kompanie'), words: t('Kurzname Titel Vereinsname') },
  { page: 'aussehen', label: t('Logo'), words: t('App-Symbol Icon Emblem Bild') },
  { page: 'aussehen', label: t('Farben'), words: t('Hauptfarbe Akzentfarbe Hintergrund Design') },
  { page: 'aussehen', label: t('Dunkle Darstellung'), words: t('Dunkelmodus Dark Mode Farben Nacht') },
  { page: 'aussehen', label: t('Gespeicherte Varianten'), words: t('Vorlage Design Paket speichern wiederherstellen') },
  { page: 'aussehen', label: t('Schrift für Überschriften'), words: t('Schriftart Font') },
  { page: 'aussehen', label: t('Begrüßung'), words: t('Willkommenstext Gäste') },
  { page: 'navigation', label: t('Unten in der Leiste'), words: t('Menü Reiter Tabs Reihenfolge Symbol') },
  { page: 'navigation', label: t('Weitere Bezeichnungen'), words: t('Bereiche umbenennen Name Strafen Punkte Dienstgrad Titel') },
  { page: 'navigation', label: t('Startseite') },
  { page: 'navigation', label: t('Darstellung') },
  { page: 'rechtliches', label: t('Impressum') },
  { page: 'rechtliches', label: t('Datenschutzerklärung') },
  { page: 'sprachen', label: t('Übersetzungen'), words: t('Englisch') },
  { page: 'rollen', label: t('Zugang beantragen'), words: t('Registrierung Anfragen neue Konten') },
  { page: 'ki-zugang', label: t('Verbundene KI-Assistenten'), words: 'Claude ChatGPT MCP' },
  { page: 'aufbewahrung', label: t('Aufbewahrungsfrist für Ehemalige'), words: t('Löschfrist Datenschutz DSGVO') },
  { page: 'benachrichtigungen', label: t('Erinnerung an Termine am nächsten Tag ab'), words: t('Push Uhrzeit') },
  { page: 'email', label: t('Kompanieadresse (Absender)') },
  { page: 'email', label: t('Mailserver (SMTP)'), words: t('Postfach Passwort Port') },
  { page: 'email', label: t('Versand in Portionen') },
  { page: 'email', label: t('Testmail an (leer: deine eigene Adresse)') },
  { page: 'google', label: t('Client-ID'), words: 'OAuth Google Drive' },
  { page: 'google', label: t('Alternative: Dienstkonto mit JSON-Schlüssel') },
  { page: 'galerie', label: t('Link zum Galerie-Ordner'), words: t('Google Drive Fotos Bilder Alben') },
  { page: 'galerie', label: t('Einreichen von Bildern und Videos durch Mitglieder erlauben') },
  { page: 'galerie', label: t('Knöpfe zum Herunterladen zeigen') },
  { page: 'news', label: t('Adresse des Feeds'), words: 'RSS' },
  { page: 'wordpress', label: t('Webseite mit WordPress verbinden'), words: t('Plugin Homepage Anmeldung') },
  { page: 'kalender', label: t('Google-Kalender-IDs') },
  { page: 'kalender', label: t('Geheime iCal-Adresse'), words: 'ICS' },
  { page: 'kalender', label: t('Zu- und Absagen bei Terminen'), words: t('Rückmeldung Teilnahme') },
  { page: 'kalender', label: t('Kalender-Abo für alle') },
  { page: 'kalender', label: t('Terminarten') },
  { page: 'kalender', label: t('Benachrichtigung am Geburtstag ab'), words: t('Geburtstage') },
  { page: 'zustand', label: t('Updates'), words: t('Version Vorabversionen aktualisieren') },
  { page: 'zustand', label: t('Update-Paket hochladen') },
  { page: 'zustand', label: t('Auf eine ältere Version zurück') },
  { page: 'zustand', label: t('Fehlerprotokoll') },
  { page: 'datensicherung', label: t('Passwort für Sicherungen'), words: t('Backup verschlüsseln') },
  { page: 'datensicherung', label: t('Sicherungen in Google Drive'), words: 'Backup' },
  { page: 'datensicherung', label: t('Sicherungen auf dem Server'), words: 'Backup' },
  {
    page: 'aenderungsprotokoll',
    label: t('Änderungen protokollieren (wer, wann, was, mit alten und neuen Werten)'),
    words: t('Löschfrist Datenschutz DSGVO'),
  },
  { page: 'testsystem', label: t('Diese App ist ein Testsystem'), words: t('Testkopie Entwicklung keine Mails Symbol') },
  { page: 'nutzung', label: t('Erfassung je Person') },
];

/** Ohne Groß- und Kleinschreibung und Akzente („ubersetzung“ findet „Übersetzungen“). */
const fold = (s: string) =>
  s
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase();

export type SettingsHit = { page: string; title: string; labels: string[] };

/**
 * Seiten zur Suche, in ihrer Reihenfolge: Jedes Wort muss im Titel, in der Gruppe oder bei einer Einstellung der Seite
 * vorkommen. labels: die Einstellungen, die selbst passen (leer, wenn nur Titel oder Gruppe passen).
 */
export function searchSettings(
  pages: readonly { id: string; title: string; group: string }[],
  query: string,
  entries: readonly SettingsEntry[] = SETTINGS_ENTRIES,
): SettingsHit[] {
  const words = fold(query).split(/\s+/).filter(Boolean);
  if (words.length === 0) return [];
  return pages.flatMap((p) => {
    const page = fold(`${p.title} ${p.group}`);
    const inPage = words.every((w) => page.includes(w));
    const labels = entries
      .filter((e) => {
        if (e.page !== p.id) return false;
        const own = fold(`${e.label} ${e.words ?? ''}`);
        // Mindestens ein Wort trifft die Einstellung selbst, die übrigen dürfen die Seite nennen („Google Mail“).
        return words.some((w) => own.includes(w)) && words.every((w) => own.includes(w) || page.includes(w));
      })
      .map((e) => e.label);
    return inPage || labels.length > 0 ? [{ page: p.id, title: p.title, labels }] : [];
  });
}
