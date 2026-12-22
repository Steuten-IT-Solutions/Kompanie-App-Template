import { useEffect } from 'react';
import brand from './generated/brand';
import { joinTitle } from './joinTitle';

/**
 * Titel des Browser-Tabs: „Termine – Musterkompanie Beispielstadt“, auf Unterseiten der Verwaltung und der Einstellungen
 * mit ihrem Namen davor. So lassen sich Tabs, Verlauf und Lesezeichen unterscheiden, und Screenreader nennen die Seite.
 */
let view = '';
let page = '';
let fileTitle: string | null = null;

function show() {
  document.title = fileTitle ?? joinTitle([page, view, brand.name]);
}

/** Name der Ansicht (wie in der Kopfzeile). */
export function useViewTitle(title: string) {
  useEffect(() => {
    view = title;
    show();
  }, [title]);
}

/** Name der Unterseite, solange sie offen ist; '' ohne eigene. */
export function usePageTitle(title: string) {
  useEffect(() => {
    page = title;
    show();
    return () => {
      page = '';
      show();
    };
  }, [title]);
}

/**
 * Nur dieser Titel, solange ein Dokument offen ist: Browser schlagen ihn beim Speichern als PDF als Dateinamen vor.
 */
export function useDocumentTitle(title: string) {
  useEffect(() => {
    fileTitle = title;
    show();
    return () => {
      fileTitle = null;
      show();
    };
  }, [title]);
}
