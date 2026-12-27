import { useEffect } from 'react';
import {
  api,
  can,
  config,
  inBackground,
  isMember,
  storedFirst,
  type Attachment,
  type AttendanceEvent,
  type AttendanceSummary,
  type CalendarEvent,
  type DocumentInfo,
  type EventAttachment,
  type GalleryAlbum,
} from './api';
import { cacheKey, dataCache, prefetch } from './dataCache';
import { createPrefetcher, idleNetworkOk, type NetworkInfo } from './prefetch';
import { previewRole } from './preview';

/**
 * Daten der Ansichten an einer Stelle (Issue #104): Schlüssel und Ladefunktion wie in useAsync(load, deps, key). Die
 * Ansichten laden damit, und das Vorabladen (prefetch.ts) legt die Daten unter demselben Schlüssel ab; so können beide
 * nicht auseinanderlaufen. tabSources sagt, was eine Ansicht beim Öffnen braucht.
 */
export interface Source<T = unknown> {
  key: string;
  deps: unknown[];
  load: () => Promise<T>;
}

const source = <T>(key: string, load: () => Promise<T>, deps: unknown[] = []): Source<T> => ({ key, deps, load });

export type EventLike = CalendarEvent & { url?: string };

/** Mitglieder und Anwärter sehen den Kalender mit allen Terminen, Gäste die öffentliche Terminliste. */
/** Datei an einem Termin der App in der Form eines Anhangs aus Google (wie EventAttachmentService::asEventAttachment). */
export function fileAsEventAttachment(f: Attachment): EventAttachment {
  return { title: f.name, mime: f.mime, url: f.url, drive_url: null, size: f.size };
}

/** Verknüpftes Dokument in der Form eines Anhangs aus Google (wie EventAttachmentService::documentAsEventAttachment). */
export function documentAsEventAttachment(d: DocumentInfo): EventAttachment {
  return { title: d.title, mime: d.mime, url: d.url, drive_url: null, size: d.size };
}

async function loadEvents(): Promise<EventLike[]> {
  if (can('calendar') && config?.features.calendar) return api.calendar();
  const list = await api.events();
  // Dateien der öffentlichen Termine wie Anhänge aus Google zeigen (gleiche Liste am Termin, eventAttachments.tsx)
  // Erst die verknüpften Dokumente, dann die hochgeladenen Dateien (wie der Server beim internen Kalender)
  return list.map(({ files, documents, ...ev }) => {
    const attachments = [...(documents ?? []).map(documentAsEventAttachment), ...(files ?? []).map(fileAsEventAttachment)];
    return { ...ev, id: `p${ev.id}`, ...(attachments.length > 0 ? { attachments } : {}) };
  });
}

export const sources = {
  termine: source('termine', loadEvents),
  upcomingBirthdays: source('geburtstage-anstehend', () => api.birthdays(upcomingBirthdayDays())),
  news: (page: number) => source('news', () => api.news(page), [page]),
  gallery: source('galerie', api.gallery),
  album: (id: number) => source('galerie-album', () => api.galleryAlbum(id), [id]),
  sponsors: source('sponsors', api.sponsors),
  pages: source('pages', api.pages),
  page: (id: number) => source('page', () => api.page(id), [id]),
  pageDraft: (id: number) => source('page-draft', () => api.pagePreview(id), [id]),
  companies: source('companies', api.companies),
  documents: source('documents', api.documents),
  directory: source('directory', api.directory),
  directoryCounts: source('directory-counts', api.directoryCounts),
  directoryFormer: source('directory-former', api.directoryFormer),
  offices: source('offices', api.offices),
  ranks: source('ranks', () => api.ranks()),
  catalog: source('catalog', () => api.catalog()),
  me: source('me', api.me),
  myBirthday: source('me/birthday', api.myBirthday),
  myJoinYear: source('me/join-year', api.myJoinYear),
  poll: (id: number) => source('poll', () => api.poll(id), [id]),
  attendance: (id: number) => source('attendance', () => api.attendance(id), [id]),
  member: (id: number) => source('member', () => api.member(id), [id]),
  // Unterseiten von „Meins“
  myPoints: source('me/points', api.myPoints),
  myPenalties: source('me/penalties', api.myPenalties),
  myRank: source('me/rank', api.myRank),
  myAttendance: source('my-attendance', api.myAttendance),
  ownAccount: source('me/account', api.ownAccount),
  // Seiten der Verwaltung
  members: source('members', () => api.members(false, true), [false]),
  formerMembers: source('former-members', () => api.formerMembers()),
  membersAndCatalog: source('members-catalog', () => Promise.all([api.members(), api.catalog()])),
  catalogAll: source('catalog-all', () => api.catalog(true)),
  ranksAll: source('ranks-all', () => api.ranks(true)),
  promotions: source('promotions', api.promotions),
  admissions: source('admissions', api.admissions),
  jubilees: source('jubilees', () => api.jubilees()),
  titles: source('titles', api.titles),
  attendanceOverview: source('attendance-overview', loadAttendanceOverview),
  polls: source('polls', () => api.polls()),
  inventory: source('inventory', api.inventory),
  inventoryLocations: source('inventory-locations', api.inventoryLocations),
  inventoryIssues: source('inventory-issues', api.inventoryIssues),
  inventoryMaterials: source('inventory-materials', api.inventoryMaterials),
  inventoryReservations: source('inventory-reservations', api.inventoryReservations),
  lists: source('lists', api.lists),
  list: (id: number) => source('list', () => api.list(id), [id]),
  // Listen zum Ausfüllen (Issue #572)
  fillLists: source('fill-lists', api.fillLists),
  fillList: (id: number) => source('fill-list', () => api.fillList(id), [id]),
  // Arbeitsdienste: kommende unter Intern, alle in der Verwaltung, ein einzelner Dienst
  workDuties: source('work-duties', api.workDuties),
  workDutiesManage: source('work-duties-manage', api.workDutiesManage),
  workDuty: (id: number) => source('work-duty', () => api.workDuty(id), [id]),
  events: source('events', api.events),
  eventsSource: source('events-source', api.eventsSource),
  calendarEntries: source('calendar-entries', api.calendarEntries),
  // Einstellungen (/admin/…: nur im Speicher der App, nie im Service Worker)
  settings: source('settings', () => api.settings()),
  features: source('features', () => api.features()),
  roles: source('admin/roles', () => api.roles(), [0]),
  status: source('admin/status', () => api.status()),
  maintenance: source('admin/maintenance', () => api.maintenance()),
};

/** Anwesenheit: Übersicht mit Terminen aus dem Kalender und den letzten Listen (Anwesenheit.tsx). */
async function loadAttendanceOverview(): Promise<[AttendanceEvent[] | string, AttendanceSummary[]]> {
  // Ohne erreichbaren Kalender bleiben freie Termine und die letzten Listen nutzbar.
  const events = config?.features.calendar ? api.attendanceEvents().catch((e: Error) => e.message) : Promise.resolve([]);
  return Promise.all([events, api.attendanceLists()]);
}

/**
 * Daten der Seiten hinter einem Menü (Issue #104, Fortsetzung): Sobald das Menü zu sehen ist, lädt die App sie im
 * Leerlauf vorab, beim Antippen sofort. Gemessen (0,8 s Serverzeit je Anfrage): Ohne das wartete jede dieser Seiten beim
 * ersten Öffnen eine ganze Serverantwort. Welche Einträge es gibt (Rechte, Bereiche), entscheidet das Menü selbst.
 * - meins/<Seite>: Punkte, Strafen, Dienstgrad, Anwesenheit, Konto
 * - verwaltung/<Bereich> (adminTabs in adminNav.tsx), dazu Umfragen, Inventar und Einstellungen
 * - einstellungen/<Seite>: Bereiche, Rollen, Zustand, Wartungsmodus und die Seiten aus settings
 */
export function menuSources(menu: 'meins' | 'verwaltung' | 'einstellungen', id: string): Source[] {
  const s = sources;
  const pages: Record<string, Record<string, Source[]>> = {
    meins: {
      punkte: [s.myPoints],
      strafen: [s.myPenalties],
      dienstgrad: [s.myRank],
      anwesenheit: [s.myAttendance],
      konto: [s.ownAccount],
    },
    verwaltung: {
      mitglieder: [s.members],
      ehemalige: [s.formerMembers],
      punkte: [s.membersAndCatalog],
      katalog: [s.catalogAll],
      dienstgrade: [s.ranksAll],
      befoerderungen: [s.promotions],
      aufnahmen: [s.admissions],
      jubilaeen: [s.jubilees],
      titel: [s.titles],
      aemter: [s.offices],
      sponsoren: [s.sponsors],
      seiten: [s.pages],
      kompanien: [s.companies],
      anwesenheit: [s.attendanceOverview],
      umfragen: [s.polls],
      inventar: [s.inventory, s.inventoryLocations, s.inventoryIssues, s.inventoryMaterials, s.inventoryReservations],
      listen: [s.lists],
      arbeitsdienste: [s.workDutiesManage],
      einstellungen: [s.settings],
    },
    einstellungen: {
      bereiche: [s.features],
      rollen: [s.roles],
      zustand: [s.status],
      wartung: [s.maintenance],
      google: [s.settings],
      kalender: [s.settings],
      galerie: [s.settings],
      news: [s.settings],
    },
  };
  return pages[menu][id] ?? [];
}

/** Im Leerlauf vorab laden, was hinter den Einträgen eines Menüs steht (einmal je Anzeige des Menüs). */
export function usePrefetchMenu(menu: 'meins' | 'verwaltung' | 'einstellungen', ids: string[]): void {
  const list = ids.join(',');
  useEffect(() => {
    void prefetcher.idle(list.split(',').flatMap((id) => menuSources(menu, id)));
  }, [menu, list]);
}

/** Wer die Geburtstage anderer sieht: Bereich an und Recht view_birthdays (wie BirthdayService::canSee im Kern). */
export function birthdaysVisible(): boolean {
  return !!config?.features.birthdays && can('view_birthdays');
}

/** Anstehende Geburtstage: heute und die nächsten N Tage, wie ein Admin es einstellt (ältere Server: 7). */
export function upcomingBirthdayDays(): number {
  return config?.birthdays?.upcomingDays ?? 7;
}

/** Wer seinen eigenen Geburtstag einträgt: Bereich an, Mitglieder (wie BirthdayService::isMember im Kern). */
export function ownBirthday(): boolean {
  return !!config?.features.birthdays && can('member');
}

/** Termine aus Kalender oder öffentlicher Liste – oder (nur Geburtstage an) gar keine. */
export const hasEvents = (): boolean =>
  !!((config?.features.events && can('view_events')) || (config?.features.calendar && can('calendar')));

const SECTION_KEY = 'kompanie-members-section';

/** Zuletzt gewählter Abschnitt unter „Mitglieder“ (Liste, Ämter, Ehemalige). */
export function storedMembersSection(): string | null {
  try {
    return localStorage.getItem(SECTION_KEY);
  } catch {
    return null;
  }
}

export function storeMembersSection(section: string): void {
  try {
    localStorage.setItem(SECTION_KEY, section);
  } catch {
    // ohne Speicher: beim nächsten Öffnen wieder die Liste
  }
}

export type TabId =
  | 'termine'
  | 'news'
  | 'galerie'
  | 'kompanien'
  | 'sponsoren'
  | 'seiten'
  | 'dokumente'
  | 'mitglieder'
  | 'brett'
  | 'dienstgrade'
  | 'punktekatalog'
  | 'listen'
  | 'arbeitsdienste'
  | 'meins'
  | 'verwaltung';

/**
 * Was die Startseite eines Tabs beim Öffnen lädt, mit denselben Bedingungen wie die Ansicht. Ob die Person den Tab sehen
 * darf, prüft App.tsx (allowed). Die Verwaltung zeigt zuerst nur ihr Menü; ihre Daten (/admin/…) lädt die App nicht vorab.
 */
export function tabSources(tab: TabId | `seiten/${number}`): Source[] {
  const f = config?.features;
  // Eigene Seite als Punkt der Navigation (Issue #287)
  if (tab.startsWith('seiten/')) return [sources.page(Number(tab.slice(7)))];
  switch (tab) {
    case 'termine':
      // wie Termine.tsx: Termine und die Karte „Anstehende Geburtstage“
      return [...(hasEvents() ? [sources.termine] : []), ...(birthdaysVisible() ? [sources.upcomingBirthdays] : [])];
    case 'news':
      return [sources.news(1)];
    case 'galerie':
      return [sources.gallery];
    case 'kompanien':
      return [sources.companies];
    case 'sponsoren':
      return [sources.sponsors];
    case 'seiten':
      return [sources.pages];
    case 'dokumente':
      return [sources.documents];
    case 'mitglieder': {
      // wie Mitglieder.tsx ohne Unterseite: der zuletzt gewählte Abschnitt, sonst die Liste
      const stored = storedMembersSection();
      const list = !!f?.directory && can('view_directory');
      const former = !!f?.directory && can('view_former');
      const offices = !!f?.offices && can('view_offices');
      if (offices && (stored === 'aemter' || (!list && !(former && stored === 'ehemalige')))) return [sources.offices];
      if (former && (stored === 'ehemalige' || !list)) return [sources.directoryFormer];
      return list ? [sources.directory, sources.directoryCounts] : [];
    }
    case 'brett':
      // Das Brett lädt board.ts beim Start und bei jeder Rückkehr in die App.
      return [];
    case 'dienstgrade':
      // wie Dienstgrade.tsx: die Liste und /me für den eigenen Dienstgrad
      return [sources.ranks, ...(config?.user ? [sources.me] : [])];
    case 'punktekatalog':
      return [sources.catalog];
    case 'listen':
      return [sources.fillLists];
    case 'arbeitsdienste':
      return [sources.workDuties];
    case 'meins': {
      // wie Meins.tsx: Mitglieder sehen zuerst die Übersicht, alle anderen Angemeldeten ihr Konto (lädt nichts vorab)
      if (!isMember()) return [];
      return [
        sources.me,
        ...(ownBirthday() ? [sources.myBirthday] : []),
        sources.myJoinYear,
        ...(f?.offices && config?.user ? [sources.offices] : []),
      ];
    }
    case 'verwaltung':
      return [];
  }
  return [];
}

/**
 * Vorabladen (prefetch.ts, Issue #104): nicht in der Vorschau „App als Rolle ansehen“ (Issue #63) und nicht im
 * Wartungsmodus (Issue #42).
 */
export const prefetcher = createPrefetcher({
  blocked: () => !!previewRole() || !!config?.preview || !!config?.maintenance?.on,
  idleOk: () => idleNetworkOk(navigator as NetworkInfo),
  prefetch,
  inBackground,
  storedFirst,
});

/** Beim Antippen eines Albums so viele Vorschaubilder vorladen (die erste Bildschirmseite und etwas mehr). */
export const ALBUM_PRELOAD = 12;
const ALBUM_PRELOAD_PARALLEL = 3;

/** Bild laden; fertig, wenn es da ist oder nicht lädt. */
function loadImage(src: string): Promise<void> {
  return new Promise((resolve) => {
    const img = new Image();
    img.onload = img.onerror = () => resolve();
    img.src = src;
  });
}

/**
 * Album beim Antippen: seine Daten (wie prefetchOnTap) und danach die ersten ALBUM_PRELOAD Vorschaubilder, je
 * ALBUM_PRELOAD_PARALLEL gleichzeitig. Interne Bilder kommen über die App (Anmeldung und Recht werden je Bild geprüft)
 * und brauchen dafür jeweils einen Aufruf des Servers. Nur mit Service Worker: Er speichert sie und holt ein Bild, das
 * die Ansicht gleichzeitig anfragt, nur einmal (ohne ihn luden beide). Nicht offline, nicht im Datensparmodus.
 */
export function prefetchAlbumOnTap(id: number) {
  const s = sources.album(id);
  const start = () => {
    if (prefetcher.blocked()) return;
    // Wie prefetcher.tap, aber ohne Warteschlange: Das Versprechen gilt erst, wenn die Daten da sind (tap kehrt sofort
    // zurück, solange eine Anfrage im Leerlauf läuft).
    void prefetch(s.key, s.deps, () => inBackground(s.load), true).then(async () => {
      if (!navigator.serviceWorker?.controller || prefetcher.blocked() || !idleNetworkOk(navigator as NetworkInfo)) return;
      const k = cacheKey(s.key, s.deps);
      if (!dataCache.has(k)) return;
      const thumbs = dataCache
        .get<GalleryAlbum>(k)
        .photos.map((p) => p.thumb)
        .filter((t): t is string => !!t)
        .slice(0, ALBUM_PRELOAD);
      const next = async (): Promise<void> => {
        const src = thumbs.shift();
        if (src === undefined) return;
        await loadImage(src);
        return next();
      };
      await Promise.all(Array.from({ length: ALBUM_PRELOAD_PARALLEL }, next));
    });
  };
  return { onPointerDown: start, onFocus: start };
}

/** Handler für einen Eintrag, der eine Ansicht öffnet: beim Antippen (bzw. Fokus per Tastatur) ihre Daten laden. */
export function prefetchOnTap(...list: Source[]) {
  const start = () => void prefetcher.tap(list);
  return { onPointerDown: start, onFocus: start };
}
