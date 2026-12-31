import { Suspense, useCallback, useEffect, useRef, useState } from 'react';
import { api, ApiError, can, config, CONFIG_CHANGED, toLogin, newsTitle, type Capability } from './api';
import { locale, t } from './i18n';
import type { Fassungen } from './views/Hilfe';
import { LanguageButton } from './language';
import brand from './generated/brand';
import { logoSmallUrl as logoUrl } from './logo';
import { detectPlatform, isStandalone, promptInstall, useCanPrompt } from './install';
import BoardBanner from './BoardBanner';
import { caps } from './sharpS';
import IconHint from './IconHint';
import PushHint from './PushHint';
import UpdateBanner from './UpdateBanner';
import OfflineRejectedBanner from './OfflineRejectedBanner';
import UploadBanner from './UploadBanner';
import { onUploadDone, startUploadQueue } from './uploadQueue';
import { boardReadable, canManagePolls, canPostBoard, pollsVisible } from './board';
import { ErrorBoundary, lazyView, Loading } from './ui';
import { forgetPushOnLogout } from './push';
import { endPreview, previewRole, PUBLIC_PREVIEW, stopPreview } from './preview';
import { useViewTitle } from './pageTitle';
import { goBack, navigate, redirect, startOver, useRoute, viewKey } from './router';
import { focusId } from './focus';
import { AdminBack, adminTabs } from './adminNav';
import { MenuBack, InternMenu } from './internNav';
import { targetIcons, targetLabels } from './navLabels';
import {
  buildNav,
  targetAllowed,
  type FixedTarget,
  isGuestView,
  isPageTarget,
  navigationFor,
  menuOf,
  pageTarget,
  startOf,
  tabbarClass,
  viewPath,
  type NavEntry,
  type NavTarget,
} from './navigation';
import { helpSlug } from './helpSlug';
import { setReportOrigin } from './lastError';
import { photoFromPath, shareLink, shareUrl } from './share';
import { toggleTheme, useTheme } from './theme';
import News from './views/News';
import Termine, { canManageCalendar } from './views/Termine';
import { canManageGallery } from './galleryManage';
import { prefetcher, tabSources, type TabId } from './viewData';
import { whenIdle } from './prefetch';
import { clearOfflineChanges } from './attendanceSync';
import { pendingOfflineCount, syncOffline } from './offlineSync';
import { confirmAsk } from './ask';
import { CONNECTION_CHANGED, isStale } from './connection';

// Erst bei Bedarf laden: Der App-Start braucht nur die Ansichten, mit denen Gäste meist beginnen (Termine, News).
// Der Service Worker speichert alle Teile trotzdem vorab, damit sie auch offline da sind.
const Anmelden = lazyView(() => import('./views/Anmelden'));
const Registrieren = lazyView(() => import('./views/Registrieren'));
const PasswortVergessen = lazyView(() => import('./views/PasswortVergessen'));
const KiZugang = lazyView(() => import('./views/KiZugang'));
const Galerie = lazyView(() => import('./views/Galerie'));
const GalerieEinreichungen = lazyView(() => import('./views/GalerieEinreichungen'));
const GalerieGeteilt = lazyView(() => import('./views/GalerieGeteilt'));
const GalleryAlbums = lazyView(() => import('./views/GalerieAlben'));
const Kompanien = lazyView(() => import('./views/Kompanien'));
const Sponsoren = lazyView(() => import('./views/Sponsoren'));
const Seiten = lazyView(() => import('./views/Seiten'));
const Meins = lazyView(() => import('./views/Meins'));
const MaintenancePage = lazyView(() => import('./maintenance').then((m) => ({ default: m.MaintenancePage })));
const MaintenanceBanner = lazyView(() => import('./maintenance').then((m) => ({ default: m.MaintenanceBanner })));
const Einrichtung = lazyView(() => import('./views/Einrichtung'));
const Einstellungen = lazyView(() => import('./views/Einstellungen'));
const Installieren = lazyView(() => import('./views/Installieren'));
const TermineVerwalten = lazyView(() => import('./views/TermineVerwalten'));
const Verwaltung = lazyView(() => import('./views/Verwaltung'));
// Auf Englisch mit den Fassungen des Handbuchs (eigenes Teilstück, nur dann geladen)
const Hilfe = lazyView(async () => {
  const [view, en] = await Promise.all([
    import('./views/Hilfe'),
    locale() === 'en' ? import('./generated/handbuch.en.json') : Promise.resolve(null),
  ]);
  view.setTranslations(en ? (en.default as Fassungen) : null);
  return view;
});
const Benachrichtigungen = lazyView(() => import('./views/Benachrichtigungen'));
const Dokumente = lazyView(() => import('./views/Dokumente'));
const DokumenteVerwalten = lazyView(() => import('./views/DokumenteVerwalten'));
const Brett = lazyView(() => import('./views/Brett'));
const Umfragen = lazyView(() => import('./views/Umfragen'));
const Inventar = lazyView(() => import('./views/Inventar'));
const Mitglieder = lazyView(() => import('./views/Mitglieder'));
const Dienstgrade = lazyView(() => import('./views/Dienstgrade'));
const Punktekatalog = lazyView(() => import('./views/Punktekatalog'));
const Listen = lazyView(() => import('./views/Listen'));
const Arbeitsdienste = lazyView(() => import('./views/Arbeitsdienste'));

// Programmteile der Tabs, die erst bei Bedarf geladen werden: vorab anstoßen (Issue #104).
// Untermenüs (Intern oder eingerichtet) laden die Teile ihrer Bereiche (preloadEntry).
const tabViews: Partial<Record<string, { preload: () => void }>> = {
  galerie: Galerie,
  kompanien: Kompanien,
  sponsoren: Sponsoren,
  seiten: Seiten,
  dokumente: Dokumente,
  mitglieder: Mitglieder,
  brett: Brett,
  dienstgrade: Dienstgrade,
  punktekatalog: Punktekatalog,
  listen: Listen,
  arbeitsdienste: Arbeitsdienste,
  meins: Meins,
  verwaltung: Verwaltung,
};

/** Bereiche unter „Intern“ (Knöpfe auf seiner Startseite) bzw. in Untermenüs der einrichtbaren Navigation
 * (navigation.ts, Issue #277). In der Standardnavigation stehen ohne das Recht view_intern Mitglieder und Dokumente unten
 * als eigene Tabs (z. B. Mitglieder für Gäste); Schwarzes Brett, Dienstgrade und Punktekatalog gibt es dort nur unter
 * „Intern“ (Mitglieder haben das Recht immer; das Brett erreicht man sonst über das Banner). */
type InternView = 'mitglieder' | 'dokumente' | 'brett' | 'dienstgrade' | 'punktekatalog' | 'listen' | 'arbeitsdienste';
type Tab = 'termine' | 'news' | 'galerie' | 'kompanien' | 'sponsoren' | 'seiten' | 'intern' | InternView | 'meins' | 'verwaltung';
type View =
  | Tab
  | 'menue'
  | 'brett'
  | 'umfragen'
  | 'inventar'
  | 'benachrichtigungen'
  | 'installieren'
  | 'anmelden'
  | 'registrieren'
  | 'passwort'
  | 'ki-zugang'
  | 'einstellungen'
  | 'einrichtung'
  | 'hilfe';

const VIEWS: View[] = [
  'termine',
  'news',
  'galerie',
  'kompanien',
  'sponsoren',
  'seiten',
  'intern',
  'menue',
  'dokumente',
  'mitglieder',
  'dienstgrade',
  'punktekatalog',
  'listen',
  'arbeitsdienste',
  'meins',
  'verwaltung',
  'brett',
  'umfragen',
  'inventar',
  'benachrichtigungen',
  'installieren',
  'anmelden',
  'registrieren',
  'passwort',
  'ki-zugang',
  'einstellungen',
  'einrichtung',
  'hilfe',
];

/** Ältere Links weiter unterstützen. */
const ALIASES: Record<string, string[]> = {
  punkte: ['meins', 'punkte'],
  strafen: ['meins', 'strafen'],
  spiess: ['verwaltung'],
  // Das Konto steht unter „Meins“.
  konto: ['meins', 'konto'],
};

/** Bereiche, die auf der Webseite stehen: Ist nur sie gebucht, sind sie Kacheln der Verwaltung statt Punkte der Navigation. */
const WEBSITE_TARGETS: string[] = ['termine', 'news', 'galerie', 'sponsoren'];

const features = config?.features;
const sec = brand.labels.sections;

const tabLabels = (): Record<Tab | 'menue', string> => ({
  termine: sec.events,
  news: sec.news,
  galerie: sec.gallery,
  kompanien: sec.companies,
  sponsoren: sec.sponsors,
  seiten: sec.pages,
  intern: sec.intern,
  // Untermenü der einrichtbaren Navigation: Titel ist sein Name (App)
  menue: t('Menü'),
  ...internLabels(),
  meins: t('Meins'),
  verwaltung: t('Verwaltung'),
});

function internLabels(): Record<InternView, string> {
  return {
    // Nur Ämter ohne Mitgliederliste (Issue #112): Der Bereich heißt dann wie die Ämter.
    mitglieder: features?.directory || !features?.offices ? sec.directory : sec.offices,
    dokumente: sec.documents,
    brett: sec.board,
    dienstgrade: sec.ranks,
    punktekatalog: sec.catalog,
    listen: sec.lists,
    arbeitsdienste: t('Arbeitsdienste'),
  };
}

/** Programmteile eines Tabs vorab laden; bei einem Untermenü die seiner Bereiche. */
function preloadEntry(e: NavEntry) {
  (e.children ?? [e.key]).forEach((k) => tabViews[isPageTarget(k) ? 'seiten' : k]?.preload());
}

const titles = (): Record<View, string> => ({
  ...tabLabels(),
  news: newsTitle(),
  brett: sec.board,
  umfragen: sec.polls,
  inventar: sec.inventory,
  benachrichtigungen: t('Benachrichtigungen'),
  installieren: t('App installieren'),
  anmelden: t('Anmelden'),
  registrieren: t('Zugang beantragen'),
  passwort: t('Passwort vergessen'),
  'ki-zugang': t('KI-Assistent verbinden'),
  einstellungen: t('Einstellungen'),
  einrichtung: t('Einrichtung'),
  hilfe: t('Hilfe'),
});

/** Name der Ansicht: Überschrift der Seite und Titel des Browser-Tabs. */
function ViewTitle({ title }: { title: string }) {
  useViewTitle(title);
  return <h1 className="topbar-title">{title}</h1>;
}

/** Kopfzeile: zwischen hell und dunkel wechseln (feste Wahl und „Wie Gerät“ unter Meins → Konto). */
function ThemeButton() {
  const dark = useTheme().shown === 'dark';
  const label = dark ? t('Helle Darstellung') : t('Dunkle Darstellung');
  return (
    <button className="btn btn-link topbar-theme" onClick={toggleTheme} aria-label={label} title={label}>
      <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true">
        {dark ? (
          <path
            fill="currentColor"
            d="M12 7a5 5 0 1 1 0 10 5 5 0 0 1 0-10zm-1-6h2v3h-2V1zm0 19h2v3h-2v-3zM1 11h3v2H1v-2zm19 0h3v2h-3v-2zM4.22 5.64l1.42-1.42 2.12 2.12-1.42 1.42-2.12-2.12zm12.02 12.02 1.42-1.42 2.12 2.12-1.42 1.42-2.12-2.12zM4.22 18.36l2.12-2.12 1.42 1.42-2.12 2.12-1.42-1.42zM16.24 6.34l2.12-2.12 1.42 1.42-2.12 2.12-1.42-1.42z"
          />
        ) : (
          <path fill="currentColor" d="M20.5 14.6A8.5 8.5 0 0 1 9.4 3.5a8.5 8.5 0 1 0 11.1 11.1z" />
        )}
      </svg>
    </button>
  );
}

/** Neutrale Symbole ohne festen Bereich (Einstellungen → Navigation, Issue #362); Löcher über evenodd. */
const NEUTRAL_ICONS: Record<string, string | undefined> = {
  info: 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm-1 5h2v2h-2V7zm0 4h2v6h-2v-6z',
  karte: 'M12 2a7 7 0 0 0-7 7c0 5.2 7 13 7 13s7-7.8 7-13a7 7 0 0 0-7-7zm0 4.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5z',
  musik: 'M9 3v10.6A3.5 3.5 0 1 0 11 17V8h7V3H9z',
  pokal:
    'M6 3h12v2h3v3a4 4 0 0 1-4 4h-.3A5 5 0 0 1 13 14.9V18h3v3H8v-3h3v-3.1A5 5 0 0 1 7.3 12H7a4 4 0 0 1-4-4V5h3V3zM5 7v1a2 2 0 0 0 1 1.7V7H5zm13 0v2.7A2 2 0 0 0 19 8V7h-1z',
  glocke:
    'M12 2a1.5 1.5 0 0 0-1.5 1.5v.6A6 6 0 0 0 6 10v5l-2 2v1h16v-1l-2-2v-5a6 6 0 0 0-4.5-5.9v-.6A1.5 1.5 0 0 0 12 2zm-2 18a2 2 0 0 0 4 0h-4z',
  fahne: 'M5 2h2v20H5V2zm3 1h11l-2.5 4.5L19 12H8V3z',
  kamera:
    'M9 4 7.5 6H4a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-3.5L15 4H9zm3 4.5a4.5 4.5 0 1 1 0 9 4.5 4.5 0 0 1 0-9zm0 2a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5z',
  haus: 'M12 3 2 12h3v8h5v-6h4v6h5v-8h3L12 3z',
  buch: 'M3 5a3 3 0 0 1 3-3h13v16H6a1 1 0 0 0 0 2h13v2H6a3 3 0 0 1-3-3V5zm5 1v2h8V6H8z',
  uhr: 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 2a8 8 0 1 1 0 16 8 8 0 0 1 0-16zm-1 3v6l5 3 1-1.7-4-2.3V7h-2z',
};

function Icon({ name }: { name: string }) {
  const paths: Record<string, string> = {
    termine: 'M7 2v2H5a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2h-2V2h-2v2H9V2H7zm-2 7h14v10H5V9z',
    news: 'M4 4h13v14a2 2 0 0 0 2 2H6a2 2 0 0 1-2-2V4zm15 4h1a1 1 0 0 1 1 1v9a2 2 0 0 1-4 0V8h2zM7 7v4h7V7H7zm0 6v1.5h7V13H7zm0 3v1.5h7V16H7z',
    galerie:
      'M4 5h16a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zm1 11.5V17h14v-2.5l-4-4-3.5 3.5-2-2L5 16.5zM8.5 7a1.75 1.75 0 1 0 0 3.5 1.75 1.75 0 0 0 0-3.5z',
    // Schild: Kompanien
    kompanien: 'M12 2 4 5v6c0 5 3.4 9.7 8 11 4.6-1.3 8-6 8-11V5l-8-3zm0 2.2 6 2.2V11c0 3.9-2.5 7.6-6 8.9V4.2z',
    // Herz: Sponsoren unterstützen die Kompanie
    sponsoren:
      'M12 21l-1.5-1.3C5.4 15.1 2 12 2 8.3 2 5.3 4.3 3 7.3 3c1.7 0 3.4.8 4.7 2.1C13.3 3.8 15 3 16.7 3 19.7 3 22 5.3 22 8.3c0 3.7-3.4 6.8-8.5 11.4L12 21z',
    // Blatt mit Zeilen: eigene Seiten
    seiten: 'M5 2h10l5 5v15H5V2zm9 1.5V8h4.5L14 3.5zM8 11v1.5h9V11H8zm0 3.5V16h9v-1.5H8zm0 3.5v1.5h5V18H8z',
    dokumente:
      'M6 2h8l6 6v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2zm7 1.5V9h5.5L13 3.5zM8 13v1.5h8V13H8zm0 3v1.5h8V16H8zm0-6v1.5h4V10H8z',
    mitglieder:
      'M8 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zm8.5 0a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM8 13c-3 0-7 1.5-7 4.5V20h14v-2.5C15 14.5 11 13 8 13zm8.5 0c-.6 0-1.3.1-2 .2 1.4 1 2.5 2.4 2.5 4.3V20h6v-2.5c0-3-3.9-4.5-6.5-4.5z',
    brett: 'M5 4h14a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zm2 4v2h10V8H7zm0 4v2h6v-2H7z',
    dienstgrade: 'M12 3 4 8.5v3.5L12 6.5l8 5.5V8.5L12 3zm0 7-8 5.5V19l8-5.5 8 5.5v-3.5L12 10z',
    punktekatalog: 'M4 5h2v2H4V5zm4 0h12v2H8V5zm-4 6h2v2H4v-2zm4 0h12v2H8v-2zm-4 6h2v2H4v-2zm4 0h12v2H8v-2z',
    // Blatt mit Zeilen zum Eintragen: Listen zum Ausfüllen (Issue #572)
    listen: 'M7 3h10a2 2 0 0 1 2 2v15a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2zm1 5v1.5h8V8H8zm0 4v1.5h8V12H8zm0 4v1.5h5V16H8z',
    // Schaufel: Arbeitsdienste
    arbeitsdienste: 'M14.3 2.3l7.4 7.4-1.4 1.4-2.3-2.3-6.6 6.6.9 2.6-3.6 3.6-5.7-5.7 3.6-3.6 2.6.9 6.6-6.6-2.3-2.3z',
    intern: 'M3 6a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6zm2 4v8h14v-8H5z',
    meins: 'M12 2l2.9 6.3 6.9.7-5.2 4.6 1.5 6.8L12 17l-6.1 3.4 1.5-6.8L2.2 9l6.9-.7L12 2z',
    verwaltung:
      'M12 2l8 3v6c0 5-3.4 9.4-8 11-4.6-1.6-8-6-8-11V5l8-3zm0 5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5zm-4 9.5c.8-1.6 2.3-2.5 4-2.5s3.2.9 4 2.5',
  };
  // Symbole der Untermenüs (Einstellungen → Navigation): Ordner wie „Intern“, Stern wie „Meins“
  paths.ordner = paths.intern;
  paths.stern = paths.meins;
  const own = NEUTRAL_ICONS[name];
  return (
    <svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true">
      {own ? <path d={own} fill="currentColor" fillRule="evenodd" /> : <path d={paths[name] ?? paths.intern} fill="currentColor" />}
    </svg>
  );
}

/** Banner „App aufs Handy holen“: auf Android ein Knopf, sonst Link zur bebilderten Anleitung. */
function InstallBanner({ onToast }: { onToast: (msg: string) => void }) {
  const key = 'kompanie-install-hint-dismissed';
  const canPrompt = useCanPrompt();
  const [hidden, setHidden] = useState(() => {
    try {
      return isStandalone() || localStorage.getItem(key) === '1';
    } catch {
      return isStandalone();
    }
  });
  // Am Computer nur anzeigen, wenn der Browser die Installation direkt anbietet.
  if (hidden || (!canPrompt && detectPlatform() === 'other')) return null;
  const dismiss = () => {
    try {
      localStorage.setItem(key, '1');
    } catch {
      /* egal */
    }
    setHidden(true);
  };
  async function install() {
    const result = await promptInstall();
    if (result === 'accepted') onToast(t('Die App wird installiert – gleich ist sie auf dem Startbildschirm'));
  }
  return (
    <div className="install-hint" role="note">
      <img src={logoUrl} alt="" className="install-hint-logo" />
      <div className="install-hint-text">
        <strong>{t('Die App aufs Handy holen')}</strong>
        <span>{t('Mit unserem Logo auf dem Startbildschirm – wie jede andere App.')}</span>
      </div>
      {canPrompt ? (
        <button className="btn btn-small install-hint-btn" onClick={install}>
          {t('Installieren')}
        </button>
      ) : (
        <button className="btn btn-small install-hint-btn" onClick={() => navigate('installieren')}>
          {t("So geht's")}
        </button>
      )}
      <button className="btn btn-link install-hint-close" onClick={dismiss} aria-label={t('Hinweis schließen')}>
        ✕
      </button>
    </div>
  );
}

/**
 * Vorschau „App als Rolle ansehen“ (Issue #63): auf jeder Seite oben, mit „Beenden“ (zurück zu Einstellungen → Rollen,
 * als Person zu ihrer Seite). Als Person stehen ihre Rollen dahinter.
 * Änderungen lehnt der Server in der Vorschau ab; die Knöpfe bleiben, wie die Rolle sie sieht.
 */
function PreviewBanner() {
  const p = config?.preview;
  if (!p) return null;
  return (
    <div className="preview-banner" role="status">
      <span>
        <strong>{p.role === PUBLIC_PREVIEW ? t('Vorschau ohne Anmeldung') : t('Vorschau als {role}', { role: p.label })}</strong>
        {p.person !== undefined && p.roles && p.roles.length > 0 && ` (${p.roles.join(', ')})`} – {t('nur ansehen')}
      </span>
      <button className="btn btn-small" onClick={endPreview}>
        {t('Beenden')}
      </button>
    </div>
  );
}

/** Beim Abmelden: alle gespeicherten Daten löschen. Die Programmdateien bleiben (sie enthalten keine Daten), damit die
 * App weiter offline startet. */
async function clearCaches() {
  if ('caches' in window) {
    const keys = await caches.keys();
    await Promise.all(keys.filter((k) => !k.startsWith('kompanie-static-')).map((k) => caches.delete(k)));
  }
}

/**
 * Abmelden. Im Formular-Modus erst auf dem Server: Klappt das nicht (z. B. offline),
 * bleibt alles, wie es ist – sonst sähe die App abgemeldet aus, die Sitzung bestünde aber weiter.
 */
async function logout(onError: (msg: string) => void) {
  // In der Vorschau: erst beenden, sonst lehnte der Server das Abmelden der Benachrichtigungen ab.
  if (previewRole()) stopPreview();
  // Offline gespeicherte Änderungen (offlineSync.ts) erst übertragen: Beim Abmelden löscht die App sie vom Gerät.
  if (pendingOfflineCount() > 0) {
    await syncOffline();
    if (
      pendingOfflineCount() > 0 &&
      !(await confirmAsk(
        t(
          'Offline gespeicherte Änderungen (Anwesenheit, Zu- und Absagen, Punkte und Strafen) sind noch nicht übertragen und gehen beim Abmelden verloren. Trotzdem abmelden?',
        ),
        {
          okLabel: t('Abmelden'),
        },
      ))
    ) {
      return;
    }
  }
  // Solange die Sitzung noch gilt: Dieses Gerät bekommt keine Nachrichten des Kontos mehr.
  const finishPush = await forgetPushOnLogout();
  if (config?.auth.mode === 'form') {
    try {
      await api.logout();
    } catch (err) {
      // 401: Die Sitzung ist auf dem Server schon beendet.
      if (!(err instanceof ApiError && err.status === 401)) {
        await finishPush(false);
        onError(t('Abmelden hat nicht geklappt. Bitte mit Internetverbindung erneut versuchen.'));
        return;
      }
    }
  }
  await finishPush(true);
  clearOfflineChanges();
  await clearCaches().catch(() => undefined);
  if (config?.auth.mode === 'redirect' && config.auth.logoutUrl) {
    window.location.href = config.auth.logoutUrl;
  } else {
    window.location.href = config?.appUrl ?? './';
  }
}

/** Eigenes Konto löschen: wie abmelden, nur beendet der Server die Sitzung mit dem Löschen selbst. Fehler gehen nach oben. */
async function deleteAccount(password: string) {
  const finishPush = await forgetPushOnLogout();
  try {
    await api.deleteOwnAccount(password);
  } catch (err) {
    await finishPush(false);
    throw err;
  }
  await finishPush(true);
  clearOfflineChanges();
  await clearCaches().catch(() => undefined);
  window.location.href = config?.appUrl ?? './';
}

export function greeting(name: string): string {
  // Als Funktion, damit $-Zeichen im Namen nicht als Ersetzungsmuster gelten.
  return brand.greeting.replace('{name}', () => name);
}

export default function App({ notice = null }: { notice?: string | null }) {
  const rawPath = useRoute();
  const path = ALIASES[rawPath[0]] ?? rawPath;
  const user = config?.user ?? null;
  // Jeder Knopf mit eigenem Recht (wie die Routen im Kern); ohne Anmeldung die Rechte von Gast (can). Die Bereiche der
  // Navigation nach einer Regel (targetAllowed), die auch Einstellungen → Navigation nutzt.
  const shown = (t: FixedTarget): boolean => targetAllowed(t, can, (f) => !!features?.[f]);
  const pageIds = new Set((config?.pages ?? []).map((p) => p.id));
  const allowed: Record<View, boolean> = {
    // Geburtstage (Issue #1) stehen bei den Terminen: für alle, die sie sehen, auch wenn es sonst keine Termine gibt.
    termine: shown('termine'),
    news: shown('news'),
    galerie: shown('galerie'),
    // Kompanien (Issue #280): mit view_companies sehen, mit manage_companies (Verwaltung) ohnehin
    kompanien: shown('kompanien'),
    // Sponsoren (Issue #279): mit view_sponsors sehen, mit manage_sponsors (Verwaltung) ohnehin
    sponsoren: shown('sponsoren'),
    // Eigene Seiten (Issue #287): #/seiten/<id>, wenn es eine gibt, die die Person lesen darf; wer sie pflegt, ohnehin
    seiten: !!features?.pages && ((config?.pages?.length ?? 0) > 0 || can('manage_pages')),
    dokumente: shown('dokumente'),
    // Mitgliederliste, Ehemalige und Ämter (Issue #112) unter einem Knopf
    mitglieder: shown('mitglieder'),
    // Dienstgrade und Punktekatalog zum Nachschlagen
    dienstgrade: shown('dienstgrade'),
    punktekatalog: shown('punktekatalog'),
    // Listen zum Ausfüllen (Issue #572): wer freigegebene Listen sieht; aus der Verwaltung auch, wer Listen sieht oder alle
    // Zeilen ändert (Knopf „Zum Ausfüllen öffnen“). In der Navigation nur mit freigegebenen Listen (unten).
    listen: !!features?.lists && !!user && ((config?.listsToFill?.lists ?? 0) > 0 || can('view_lists') || can('edit_list_rows')),
    // Arbeitsdienste: ansehen und melden (Mitglieder)
    arbeitsdienste: shown('arbeitsdienste'),
    // Intern bzw. ein Untermenü: unten aus der Navigation bestimmt
    intern: false,
    menue: false,
    // Eigene Daten (Mitglieder) und das Konto (alle Angemeldeten)
    meins: !!user,
    // Verwaltung: Mitgliederliste und Pflege (Punkte, Strafen, Dienstgrade …), dazu Schwarzes Brett, Umfragen und Inventar.
    verwaltung: adminTabs().length > 0,
    // Schwarzes Brett (Issue #5): öffentliche Nachrichten alle (auch ohne Anmeldung, über Banner und Benachrichtigung),
    // interne mit view_board; mit post_board schreiben. In der Navigation nur mit view_board (unten).
    brett: boardReadable(),
    // Umfragen (Issue #4): mit vote_polls antworten, manage_polls verwaltet; laufende stehen am Brett.
    umfragen: pollsVisible() || canManagePolls() || (!!features?.polls && can('view_poll_results')),
    // Inventar (Issue #6): sehen mit view_inventory, ändern mit manage_inventory, Einstieg über das Menü der Verwaltung.
    inventar: !!features?.inventory && can('view_inventory'),
    benachrichtigungen: true,
    installieren: true,
    anmelden: !user && config?.auth.mode === 'form',
    // Zugang beantragen (Issue #314): auch der Link aus der Mail (bestaetigen/<token>) und der Stand der Anfrage
    registrieren: !!config?.registration || path[1] === 'bestaetigen' || path[1] === 'stand',
    // Passwort vergessen (eigenständige Version mit Mailversand): Link anfordern, mit dem Link aus der Mail auch angemeldet
    passwort: !!config?.passwordReset && (!user || !!path[1]),
    // Anmeldung eines KI-Assistenten (Plan „MCP-Server“): zustimmen nur angemeldet
    'ki-zugang': !!user && !!path[1],
    einstellungen: can('manage_settings'),
    einrichtung: can('manage_settings'),
    hilfe: true,
  };
  // Tab-Leiste: eingerichtet (Einstellungen → Navigation, Issue #277) oder die Standardnavigation; nur, was die Person
  // sehen darf. Das Brett zum Lesen (view_board); wer schreibt, hat es außerdem in der Verwaltung.
  // Gäste (ohne Anmeldung oder mit der Grundrolle Gast, auch in der Vorschau) haben ggf. eine eigene Leiste und Startseite.
  const guestView = isGuestView(user);
  // Nur die Webseite gebucht: Die App ist bloß ihre Verwaltung. Was auf der Webseite steht, wird dort gepflegt (adminTabs);
  // ohne Anmeldung gibt es keine Bereiche, nur das Anmeldeformular.
  const websiteOnly = !!config?.websiteOnly;
  if (websiteOnly && !user) {
    allowed.termine = allowed.news = allowed.galerie = allowed.sponsoren = allowed.seiten = false;
  }
  const navEntries = buildNav(websiteOnly ? null : navigationFor(config, guestView), {
    // Eigene Seiten (Issue #287): jede, die die Person lesen darf (/config), als eigener Punkt
    visible: (t: NavTarget) =>
      websiteOnly && (isPageTarget(t) || WEBSITE_TARGETS.includes(t) || !user)
        ? false
        : t === 'brett'
          ? shown('brett')
          : t === 'listen'
            ? allowed.listen && (config?.listsToFill?.lists ?? 0) > 0
            : isPageTarget(t)
              ? allowed.seiten && pageIds.has(Number(t.slice(7)))
              : allowed[t],
    intern: can('view_intern'),
    label: (t: NavTarget) => targetLabels()[t] ?? t,
    pages: (config?.pages ?? []).map((p) => pageTarget(p.id)),
    // Eigene Namen und Symbole (Einstellungen → Navigation, Issue #362)
    icons: targetIcons(),
    internLabel: sec.intern,
    // Reihenfolge in „Intern“ (Einstellungen → Navigation), ohne eigene Navigation
    internOrder: config?.navigation_intern_order,
  });
  allowed.intern = navEntries.some((e) => e.key === 'intern');
  // „Meins“ ganz rechts, die Verwaltung davor.
  const fixed: NavEntry[] = (['verwaltung', 'meins'] as const)
    .filter((t) => allowed[t])
    .map((t) => ({ key: t, label: tabLabels()[t], icon: t, children: null }));
  const tabs: NavEntry[] = [...navEntries, ...fixed];
  const requested = path[0] as View;
  allowed.menue = requested === 'menue' && navEntries.some((e) => e.key === `menue/${path[1]}`);
  // Startseite (Issue #362): eingestellt für Gäste bzw. Angemeldete, wenn sie in der Leiste der Person steht, sonst der
  // erste Punkt. Neue Installation ohne Bereiche: Der Admin landet direkt in der Einrichtung.
  const startKey = startOf(tabs, guestView ? config?.navigation_start?.guest : config?.navigation_start?.member);
  const start: string =
    startKey ??
    (config?.setupPending && allowed.einrichtung ? 'einrichtung' : websiteOnly && allowed.anmelden ? 'anmelden' : 'installieren');
  // Tab der Startseite (bei einem Bereich in einem Untermenü das Untermenü): Begrüßung und Hinweise stehen dort.
  const homeTab = tabs.find((t) => t.key === startKey || t.children?.includes(startKey as NavTarget))?.key;
  const valid = VIEWS.includes(requested) && allowed[requested];
  // Gezeigte Ansicht: der Aufruf oder die Startseite (eine eigene Seite als Startseite ist seiten/<id>)
  const route = viewPath(path, valid, start);
  const tab = route[0] as View;
  // Untermenü (Intern oder eingerichtet), das gerade offen ist bzw. in dem der Bereich steht
  const menuKey = valid ? (tab === 'intern' ? 'intern' : `menue/${path[1]}`) : start;
  const openMenu = tab === 'intern' || tab === 'menue' ? navEntries.find((e) => e.key === menuKey) : undefined;
  // Schwarzes Brett, Umfragen, Inventar und Einstellungen gehören für alle, die sie pflegen, zur Verwaltung (Knopf dort, Tab unten).
  const adminView =
    ['brett', 'umfragen', 'inventar', 'einstellungen', ...(websiteOnly ? WEBSITE_TARGETS : [])].includes(tab) &&
    adminTabs().some((t) => t.id === tab)
      ? tab
      : null;
  // „‹ Verwaltung“ nur auf der Seite, zu der der Knopf führt; Unterseiten haben ihren eigenen Rückweg.
  // brett/<id> (Ziel einer Benachrichtigung) ist dieselbe Seite wie brett.
  const adminStart = !!adminView && adminTabs().find((t) => t.id === adminView)?.route === (tab === 'brett' ? 'brett' : path.join('/'));
  // Die Bereiche eines Untermenüs („Intern“ oder eingerichtet) gehören zu diesem Tab unten; „‹ Intern“ bzw. „‹ <Name>“
  // auf ihrer ersten Seite, Unterseiten (ein Dokument, eine Person, Dokumente verwalten) haben ihren eigenen Rückweg.
  // Wer am Brett schreibt, hat es in der Verwaltung (adminView), auch wenn er es über das Untermenü öffnet.
  // Eine eigene Seite ist ihr eigener Punkt der Navigation (seiten/<id>).
  const navKey: string = tab === 'seiten' && /^\d+$/.test(route[1] ?? '') ? pageTarget(Number(route[1])) : tab;
  const parentMenu = adminView ? undefined : menuOf(navEntries, navKey);
  const menuStart =
    tab === 'brett' ||
    tab === 'dienstgrade' ||
    tab === 'punktekatalog' ||
    (tab === 'listen' && !path[1]) ||
    (tab === 'arbeitsdienste' && !path[1]) ||
    tab === 'seiten' ||
    (['termine', 'news', 'galerie', 'kompanien', 'sponsoren', 'dokumente'].includes(tab) && !path[1]) ||
    (tab === 'mitglieder' && !/^\d+$/.test(path[1] ?? '') && !path[2]);
  const activeTab: string = adminView ? 'verwaltung' : (parentMenu?.key ?? openMenu?.key ?? navKey);
  // Gast öffnet einen geteilten Link auf eine Seite für Angemeldete: Hinweis; nach der Anmeldung geht sie auf (share.ts).
  const canLogin = config?.auth.mode === 'form' || !!config?.auth.loginUrl;
  const loginFirst = !user && canLogin && VIEWS.includes(requested) && requested !== 'anmelden' && !allowed[requested];
  // Gäste: Hinweis „Zugang beantragen“ (Issue #314) auf der ersten Seite und bei Seiten, die eine Anmeldung brauchen
  const canRegister = !user && !!config?.registration;

  // Als Objekt: Derselbe Text noch einmal ist ein neuer Hinweis und bekommt wieder die volle Zeit.
  const [toast, setToast] = useState<{ text: string } | null>(notice ? { text: notice } : null);
  const [online, setOnline] = useState(navigator.onLine);
  const [stale, setStale] = useState(isStale);
  const showToast = useCallback((msg: string) => setToast({ text: msg }), []);
  // Leiste unten auf den schon offenen Tab getippt: Die Ansicht fängt neu an (wie beim Wechsel dorthin).
  const [restart, setRestart] = useState(0);
  // Bereiche wurden ein- oder ausgeschaltet: Tabs und Ansichten neu bestimmen.
  const [, setConfigVersion] = useState(0);
  useEffect(() => {
    const changed = () => setConfigVersion((v) => v + 1);
    window.addEventListener(CONFIG_CHANGED, changed);
    return () => window.removeEventListener(CONFIG_CHANGED, changed);
  }, []);
  // Ohne Adresse eine andere Startseite als der erste Punkt (Issue #362): dorthin, ohne Eintrag im Verlauf. Geteilte Links,
  // Benachrichtigungen und die gemerkte Seite vor der Anmeldung haben eine Adresse und bleiben, wo sie hinführen.
  const startRedirect = rawPath.length === 0 && startKey !== undefined && startKey !== tabs[0]?.key ? startKey : null;
  useEffect(() => {
    if (startRedirect) redirect(startRedirect);
  }, [startRedirect]);

  // Daten eines Tabs; „Intern“ zeigt zuerst nur seine Knöpfe, geladen werden die Bereiche dahinter.
  const sourcesOf = (t: NavEntry) => (t.children ? t.children.flatMap((v) => tabSources(v)) : tabSources(t.key as TabId));
  // Nach dem Start im Leerlauf die Daten der übrigen Tabs vorab laden (Issue #104), damit sie schon beim ersten Öffnen
  // ohne „Lädt …“ erscheinen. Nur einmal, in der Reihenfolge der Tab-Leiste; Bedingungen in viewData.ts und prefetch.ts.
  const idleStarted = useRef(false);
  useEffect(() => {
    if (idleStarted.current || !config) return;
    idleStarted.current = true;
    const others = tabs.filter((t) => t.key !== activeTab);
    void prefetcher.idle(others.flatMap(sourcesOf));
    // Programmteile nur, wenn der Service Worker sie schon gespeichert hat (kein zusätzlicher Download im Leerlauf).
    if (navigator.serviceWorker?.controller) void whenIdle().then(() => others.forEach(preloadEntry));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  // Beim Antippen eines Tabs (pointerdown, etwa 100–300 ms vor dem click) bzw. Fokus per Tastatur.
  const prefetchTab = (t: NavEntry) => {
    if (t.key === activeTab || prefetcher.blocked()) return;
    void prefetcher.tap(sourcesOf(t));
    preloadEntry(t);
  };

  useEffect(() => {
    if (!toast) return;
    // Nur diesen Hinweis wegnehmen: Ein neuer kann schon gesetzt sein, wenn die Zeit des alten gerade abläuft.
    const t = setTimeout(() => setToast((current) => (current === toast ? null : current)), 3500);
    return () => clearTimeout(t);
  }, [toast]);

  // Bilder und Videos für die Galerie, deren Hochladen unterbrochen wurde, weiter hochladen; Meldung, wenn eins fertig
  // ist (auch aus dem Hintergrund), uploadQueue.ts.
  const signedIn = !!user;
  useEffect(() => {
    if (!signedIn) return;
    startUploadQueue();
    return onUploadDone(showToast);
  }, [signedIn, showToast]);

  // Offline gespeicherte Änderungen übertragen: beim Start und sobald wieder Netz da ist (offlineSync.ts).
  useEffect(() => {
    const sync = () =>
      void syncOffline().then((messages) => {
        if (messages.length > 0) showToast(messages.join(' · '));
      });
    sync();
    window.addEventListener('online', sync);
    return () => window.removeEventListener('online', sync);
  }, [showToast]);

  useEffect(() => {
    const on = () => setOnline(true);
    const off = () => setOnline(false);
    const connection = () => setStale(isStale());
    window.addEventListener('online', on);
    window.addEventListener('offline', off);
    window.addEventListener(CONNECTION_CHANGED, connection);
    return () => {
      window.removeEventListener('online', on);
      window.removeEventListener('offline', off);
      window.removeEventListener(CONNECTION_CHANGED, connection);
    };
  }, []);

  if (!config) {
    return (
      <main className="content">
        <p className="error">{t('Die App muss über ihre Adresse auf der Webseite geöffnet werden.')}</p>
      </main>
    );
  }

  // Wartungsmodus (Issue #42): alle außer Admins sehen nur die Wartungsseite; die Anmeldung bleibt erreichbar.
  const maintenance = config.maintenance?.on ? config.maintenance : null;
  if (maintenance && !can('manage_settings') && tab !== 'anmelden') {
    return (
      <div className="app">
        <PreviewBanner />
        <ErrorBoundary>
          <Suspense fallback={<Loading chunk />}>
            <MaintenancePage reason={maintenance.reason} />
          </Suspense>
        </ErrorBoundary>
      </div>
    );
  }

  const albumId = tab === 'galerie' && /^\d+$/.test(path[1] ?? '') ? Number(path[1]) : undefined;
  const companyId = tab === 'kompanien' && /^\d+$/.test(path[1] ?? '') ? Number(path[1]) : undefined;
  const docId = tab === 'dokumente' && /^\d+$/.test(path[1] ?? '') ? Number(path[1]) : undefined;
  const newsId = tab === 'news' && /^[A-Za-z0-9_-]+$/.test(path[1] ?? '') ? path[1] : undefined;

  // Eine eigene Seite trägt ihren Titel (wie ihr Punkt in der Navigation).
  const title =
    tab === 'menue'
      ? (openMenu?.label ?? titles().menue)
      : navKey !== tab
        ? (targetLabels()[navKey as NavTarget] ?? titles()[tab])
        : titles()[tab];
  // Ist der Start ein Untermenü (menue/<n>), gehört seine Nummer in den Link.
  const pageUrl = shareUrl(config.appUrl, valid ? tab : start, requested, path);
  const head = (
    <header className="topbar">
      <img src={logoUrl} alt="" className="logo" />
      <div className="topbar-text">
        <ViewTitle title={title} />
        <div className="topbar-sub">{user ? greeting(user.name) : brand.name}</div>
      </div>
      {!['anmelden', 'einrichtung'].includes(tab) &&
        !(tab === 'registrieren' && path[1] === 'bestaetigen') &&
        !(tab === 'passwort' && path[1]) && (
          <button
            className="btn btn-link topbar-share"
            onClick={() => void shareLink(pageUrl, `${brand.shortName}: ${title}`, showToast)}
            aria-label={t('Link zu dieser Seite teilen')}
            title={t('Link zu dieser Seite teilen')}
          >
            <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true">
              <path
                d="M18 16.1c-.8 0-1.5.3-2 .8l-7.1-4.2c.1-.2.1-.5.1-.7s0-.5-.1-.7l7-4.1c.5.5 1.3.8 2.1.8 1.7 0 3-1.3 3-3s-1.3-3-3-3-3 1.3-3 3c0 .2 0 .5.1.7l-7 4.1C7.5 9.3 6.8 9 6 9c-1.7 0-3 1.3-3 3s1.3 3 3 3c.8 0 1.5-.3 2-.8l7.1 4.2c-.1.2-.1.4-.1.6 0 1.6 1.3 2.9 2.9 2.9s2.9-1.3 2.9-2.9-1.2-2.9-2.8-2.9z"
                fill="currentColor"
              />
            </svg>
          </button>
        )}
      <button
        className={`btn btn-link topbar-help ${tab === 'hilfe' ? 'active' : ''}`}
        onClick={() => {
          // Für „Fehler melden“ (Issue #64): die Seite, auf der jemand Hilfe sucht
          if (tab !== 'hilfe') setReportOrigin('#/' + [tab, ...path.slice(1)].join('/'));
          const slug = helpSlug([tab, ...path.slice(1)], {
            boardWriter: canPostBoard(),
            can: (c) => can(c as Capability),
            features: config?.features ?? {},
          });
          navigate(slug ? `hilfe/${slug}` : 'hilfe');
        }}
        aria-label={t('Hilfe')}
        aria-current={tab === 'hilfe' ? 'page' : undefined}
      >
        ?
      </button>
      <LanguageButton />
      <ThemeButton />
      {!user && tab !== 'anmelden' && (
        <button className="btn btn-link topbar-account" onClick={toLogin}>
          {t('Login')}
        </button>
      )}
    </header>
  );

  return (
    <div className="app">
      {config.preview ? (
        // In der Vorschau bleibt das Banner mit der Kopfzeile oben stehen.
        <div className="preview-sticky">
          <PreviewBanner />
          {head}
        </div>
      ) : (
        head
      )}

      {config.testCopy && (
        <div className="offline" role="note">
          {t(
            'Testsystem: Diese App verschickt keine E-Mails und Benachrichtigungen und ändert nichts in Google Drive. Eingaben hier landen nicht in der echten App.',
          )}
        </div>
      )}
      {maintenance && (
        <ErrorBoundary>
          <Suspense fallback={null}>
            <MaintenanceBanner reason={maintenance.reason} onToast={showToast} />
          </Suspense>
        </ErrorBoundary>
      )}
      <UpdateBanner />
      {user && <OfflineRejectedBanner />}
      {user && <UploadBanner />}
      {boardReadable() && tab !== 'brett' && <BoardBanner />}
      {!online && <div className="offline">{t('Offline – angezeigt werden die zuletzt geladenen Daten.')}</div>}
      {online && stale && (
        <div className="offline" role="status">
          {t('Schlechte Verbindung – angezeigt werden die zuletzt geladenen Daten.')}
        </div>
      )}
      {!websiteOnly &&
        !['installieren', 'anmelden', 'registrieren', 'passwort', 'ki-zugang', 'einstellungen', 'einrichtung'].includes(tab) && (
          <>
            <InstallBanner onToast={showToast} />
            <IconHint />
          </>
        )}
      {/* Gleich nach der Anmeldung, auf jeder Seite (auch nach einem geteilten Link): Benachrichtigungen anbieten */}
      {user &&
        !websiteOnly &&
        !config.setupPending &&
        !['anmelden', 'registrieren', 'passwort', 'ki-zugang', 'einrichtung', 'benachrichtigungen', 'installieren'].includes(tab) && (
          <PushHint onToast={showToast} />
        )}

      <main className="content">
        <ErrorBoundary key={`${viewKey(path)}#${restart}`}>
          <Suspense fallback={<Loading chunk />}>
            {config.setupPending && tab !== 'einrichtung' && (
              <div className="card setup-hint">
                <p>
                  <strong>{t('Willkommen!')}</strong>{' '}
                  {websiteOnly
                    ? t('Jetzt noch auswählen, was auf eurer Webseite stehen soll, dauert ein paar Minuten.')
                    : t(
                        'Die App ist installiert. Jetzt noch auswählen, welche Bereiche eure Kompanie nutzt, und sie verbinden – dauert ein paar Minuten.',
                      )}
                </p>
                <button className="btn btn-block" onClick={() => navigate('einrichtung')}>
                  {t('Einrichtung starten')}
                </button>
              </div>
            )}
            {loginFirst && (
              <div className="card login-first" role="note">
                <p>{t('Diese Seite ist erst nach der Anmeldung zu sehen. Danach geht sie direkt auf.')}</p>
                <button className="btn btn-block" onClick={toLogin}>
                  {t('Anmelden')}
                </button>
                {canRegister && (
                  <button className="btn btn-secondary btn-block" onClick={() => navigate('registrieren')}>
                    {t('Noch keinen Zugang? Zugang beantragen')}
                  </button>
                )}
              </div>
            )}
            {!user && brand.guestWelcome && activeTab === homeTab && <p className="guest-welcome card">{brand.guestWelcome}</p>}
            {adminStart && <AdminBack />}
            {/* Rückweg ins Untermenü über dem Inhalt, wie „‹ Verwaltung“ (vor allen Bereichen, die darin stehen können) */}
            {parentMenu && menuStart && <MenuBack to={parentMenu.key} label={parentMenu.label} />}
            {canRegister && !loginFirst && activeTab === homeTab && !path[1] && (
              <p className="registration-hint muted small">
                {t('Du gehörst dazu und hast noch keinen Zugang?')}{' '}
                <button type="button" className="btn btn-link inline-link" onClick={() => navigate('registrieren')}>
                  {t('Zugang beantragen')}
                </button>
              </p>
            )}
            {tab === 'termine' &&
              (path[1] === 'verwalten' && features?.events && can('manage_events') ? (
                <TermineVerwalten onToast={showToast} />
              ) : path[1] === 'kalender' && canManageCalendar() ? (
                <TermineVerwalten internal onToast={showToast} />
              ) : (
                <Termine focus={path[1] === 'termin' ? focusId(path[2]) : undefined} onToast={showToast} />
              ))}
            {tab === 'news' && <News id={newsId} onToast={showToast} />}
            {tab === 'galerie' &&
              // Über das Teilen-Menü des Handys geschickt (sharedFiles.ts): Verwalter laden direkt hoch, sonst einreichen
              (path[1] === 'geteilt' && canManageGallery() ? (
                <GalerieGeteilt onToast={showToast} />
              ) : (path[1] === 'einreichen' || path[1] === 'geteilt') && can('submit_gallery') ? (
                <GalerieEinreichungen
                  mode="einreichen"
                  albumId={/^\d+$/.test(path[2] ?? '') ? Number(path[2]) : undefined}
                  onToast={showToast}
                />
              ) : path[1] === 'pruefen' && can('view_submissions') ? (
                <GalerieEinreichungen mode="pruefen" onToast={showToast} />
              ) : path[1] === 'verwalten' && canManageGallery() ? (
                <div>
                  <button className="btn btn-link back" onClick={() => goBack('galerie')}>
                    ‹ {t('Alle Alben')}
                  </button>
                  <GalleryAlbums onToast={showToast} />
                </div>
              ) : (
                <Galerie albumId={albumId} photoId={photoFromPath(path)} onToast={showToast} />
              ))}
            {tab === 'kompanien' && <Kompanien id={companyId} />}
            {tab === 'sponsoren' && <Sponsoren />}
            {tab === 'seiten' && <Seiten id={/^\d+$/.test(route[1] ?? '') ? Number(route[1]) : null} />}
            {openMenu?.children && (
              <InternMenu
                page={openMenu.key}
                label={openMenu.label}
                tabs={openMenu.children.map((v) => ({ id: v, label: targetLabels()[v] ?? v }))}
              />
            )}
            {tab === 'dokumente' &&
              (path[1] === 'verwalten' && can('manage_documents') ? (
                <DokumenteVerwalten onToast={showToast} />
              ) : (
                <Dokumente docId={docId} onToast={showToast} />
              ))}
            {tab === 'mitglieder' && <Mitglieder path={path.slice(1)} />}
            {tab === 'dienstgrade' && <Dienstgrade />}
            {tab === 'punktekatalog' && <Punktekatalog />}
            {tab === 'listen' && <Listen path={path.slice(1)} onToast={showToast} />}
            {tab === 'arbeitsdienste' && <Arbeitsdienste path={path.slice(1)} onToast={showToast} />}
            {tab === 'meins' && (
              <Meins
                sub={path[1]}
                focus={focusId(path[2])}
                onToast={showToast}
                onLogout={() => logout(showToast)}
                onDeleteAccount={deleteAccount}
              />
            )}
            {tab === 'verwaltung' && <Verwaltung path={path.slice(1)} onToast={showToast} />}
            {tab === 'brett' && <Brett focus={focusId(path[1])} onToast={showToast} />}
            {tab === 'umfragen' && <Umfragen path={path.slice(1)} onToast={showToast} />}
            {tab === 'inventar' && <Inventar path={path.slice(1)} onToast={showToast} />}
            {tab === 'benachrichtigungen' && <Benachrichtigungen onToast={showToast} />}
            {tab === 'installieren' && <Installieren onToast={showToast} />}
            {tab === 'anmelden' && <Anmelden />}
            {tab === 'registrieren' && <Registrieren path={path.slice(1)} />}
            {tab === 'passwort' && <PasswortVergessen token={path[1]} />}
            {tab === 'ki-zugang' && path[1] && <KiZugang requestKey={path[1]} />}
            {tab === 'einstellungen' && <Einstellungen path={path.slice(1)} onToast={showToast} />}
            {tab === 'einrichtung' && <Einrichtung onToast={showToast} />}
            {tab === 'hilfe' && <Hilfe slug={path[1]} />}
          </Suspense>
        </ErrorBoundary>
      </main>

      {toast && (
        <div className="toast" role="status" aria-live="polite">
          {toast.text}
        </div>
      )}

      {tabs.length > 1 && (
        <nav className={tabbarClass(tabs.length, config?.navigation_labels !== false)} aria-label={t('Hauptnavigation')}>
          {tabs.map((t) => (
            <button
              key={t.key}
              className={activeTab === t.key ? 'active' : ''}
              aria-label={t.label}
              onClick={() => {
                // Über die Leiste immer die Startansicht des Tabs (oben, ohne gemerkten Stand), auch wenn sie schon offen ist.
                if (rawPath.join('/') === t.key) {
                  startOver();
                  setRestart((n) => n + 1);
                } else navigate(t.key);
              }}
              onPointerDown={() => prefetchTab(t)}
              onFocus={() => prefetchTab(t)}
              aria-current={activeTab === t.key ? 'page' : undefined}
            >
              <Icon name={t.icon} />
              <span>{caps(t.label)}</span>
            </button>
          ))}
        </nav>
      )}
    </div>
  );
}
