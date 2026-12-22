import { useEffect, useRef, useState, type ReactNode } from 'react';
import { flatOrder, setupOrder, SETUP, sortByIds, startOrder } from './navigation';
import { can, config, type Feature } from './api';
import { boardSeesAll, canManagePolls } from './board';
import brand from './generated/brand';
import { goBack, navigate } from './router';
import { t } from './i18n';
import { Caps } from './ui';
import { useAdminCounts } from './adminCounts';
import { usePromotionsDue } from './promotionsDue';
import { tileCount, tileSoonCount, tileTitle } from './tileCount';
import { TileArrange, TileGrid } from './tiles';
import { menuSources, prefetchOnTap, usePrefetchMenu } from './viewData';

const sec = brand.labels.sections;
const canPoints = (): boolean => !!config?.features.points && can('manage_points');
const canPenalties = (): boolean => !!config?.features.penalties && can('manage_penalties');
const canRanks = (): boolean => !!config?.features.ranks && can('manage_ranks');
// Leserechte (Rechte in Lesen und Schreiben aufgeteilt): Mitgliederliste, Bericht und die Seiten zum Ansehen
const seePoints = (): boolean => !!config?.features.points && can('view_points');
const seePenalties = (): boolean => !!config?.features.penalties && can('view_penalties');
const seeRanks = (): boolean => !!config?.features.ranks && can('view_promotions');
const seeTitles = (): boolean => !!config?.features.titles && can('view_titles');
const seeAttendance = (): boolean => !!config?.features.attendance && can('view_attendance');
const canOffices = (): boolean => !!config?.features.offices && can('manage_offices');
const seeLists = (): boolean => !!config?.features.lists && can('view_lists');
const seeMail = (): boolean => !!config?.features.mail && can('view_mail');
const seeInventory = (): boolean => !!config?.features.inventory && can('view_inventory');
const canCompanies = (): boolean => !!config?.features.companies && can('manage_companies');
const canSponsors = (): boolean => !!config?.features.sponsors && can('manage_sponsors');
const canPages = (): boolean => !!config?.features.pages && can('manage_pages');
const canWebsite = (): boolean => !!config?.features.website && can('manage_website');
const canPassive = (): boolean => !!config?.features.passive && can('view_passive');

/**
 * Bericht als PDF: wer mindestens einen Bereich des Berichts verwalten darf (wie ReportService im Kern: Mitglieder mit
 * den Rechten der Mitgliederliste, dazu Passive, Ämter, Inventar). Termine und Kalender allein öffnen keine Verwaltung
 * (wer nur sie pflegt, hat dort sonst nichts); wer die Verwaltung hat, bekommt sie im Bericht dazu. Welche Bereiche
 * genau, sagt der Server.
 */
export function reportAllowed(): boolean {
  return memberListAllowed() || canPassive() || canOffices() || seeInventory() || can('view_jubilees');
}

/** Mitgliederliste: für alle, die Punkte, Strafen, Dienstgrade, Titel oder Anwesenheit der Mitglieder sehen, Mitglieder
 * anlegen, Ehemalige verwalten, Rollen vergeben oder die Kompanien der Mitglieder sehen (wie Capability::memberList im Kern). */
export function memberListAllowed(): boolean {
  return (
    seePoints() ||
    seePenalties() ||
    seeRanks() ||
    seeTitles() ||
    seeAttendance() ||
    (!!config?.features.companies && can('view_company_members')) ||
    can('view_personal') ||
    can('view_accounts') ||
    can('manage_former')
  );
}

type AdminTab = { id: string; label: string; on: boolean; route?: string; group?: string };

/** Bereiche der Verwaltung (Knöpfe auf ihrer Startseite, die mit group unter „Einrichtungen“); Schwarzes Brett, Umfragen, Inventar und Einstellungen sind eigene Seiten (route), stehen aber hier mit. */
export function adminTabs(): AdminTab[] {
  const points = canPoints();
  const tabs = (
    [
      { id: 'mitglieder', label: t('Mitglieder'), on: memberListAllowed() },
      { id: 'ehemalige', label: t('Ehemalige'), on: can('manage_former') },
      { id: 'passive', label: t('Passive'), on: canPassive() },
      // Anfragen auf einen Zugang (Issue #314): auch nach dem Ausschalten, solange welche warten; Zahl der offenen im Kreis
      {
        id: 'anfragen',
        label: t('Anfragen'),
        on: can('view_accounts') && (!!config?.registration || (config?.pendingRegistrations ?? 0) > 0),
      },
      // Fehlermeldungen aus der App: Zahl der offenen im Kreis
      { id: 'meldungen', label: t('Fehlermeldungen'), on: can('view_reports') },
      // Änderungsprotokoll: wer wann was angelegt, geändert oder gelöscht hat
      { id: 'aenderungen', label: t('Änderungen'), on: can('view_changes') },
      // Bericht als PDF: Daten mehrerer Bereiche für einen Zeitraum
      { id: 'bericht', label: t('Bericht'), on: reportAllowed() },
      { id: 'punkte', label: `${sec.points} +`, on: points },
      { id: 'strafe', label: `${sec.penalties} +`, on: canPenalties() },
      { id: 'katalog', label: sec.catalog, on: points, group: SETUP },
      { id: 'dienstgrade', label: sec.ranks, on: canRanks(), group: SETUP },
      { id: 'befoerderungen', label: t('Beförderungen'), on: seeRanks() && !!config?.features.points },
      // Aufnahmen: Anwärter, die die Voraussetzung erfüllen (Zahl im Kreis); der Server schickt die Zahl nur, wenn es passt
      { id: 'aufnahmen', label: t('Aufnahmen'), on: can('view_accounts') && config?.admissionsDue != null },
      // Jubiläen (Issue #574): offene Jubiläen im laufenden Jahr im Kreis
      { id: 'jubilaeen', label: t('Jubiläen'), on: can('view_jubilees') },
      { id: 'titel', label: sec.titles, on: seeTitles(), group: SETUP },
      { id: 'aemter', label: sec.offices, on: canOffices(), group: SETUP },
      { id: 'kompanien', label: sec.companies, on: canCompanies(), group: SETUP },
      { id: 'sponsoren', label: sec.sponsors, on: canSponsors(), group: SETUP },
      { id: 'seiten', label: sec.pages, on: canPages(), group: SETUP },
      { id: 'webseite', label: t('Webseite'), on: canWebsite(), group: SETUP },
      { id: 'anwesenheit', label: sec.attendance, on: seeAttendance() },
      { id: 'brett', label: sec.board, on: boardSeesAll(), route: 'brett' },
      { id: 'umfragen', label: sec.polls, on: canManagePolls(), route: 'umfragen/verwalten' },
      { id: 'inventar', label: sec.inventory, on: seeInventory(), route: 'inventar' },
      { id: 'listen', label: sec.lists, on: seeLists() },
      // Arbeitsdienste: anlegen, einteilen, Absagen und Erscheinen (sehen mit view_work_duties)
      { id: 'arbeitsdienste', label: t('Arbeitsdienste'), on: !!config?.features.work_duties && can('view_work_duties') },
      { id: 'mail', label: sec.mail, on: seeMail() },
      { id: 'einstellungen', label: t('Einstellungen'), on: can('manage_settings'), route: 'einstellungen' },
    ] as AdminTab[]
  ).filter((t) => t.on);
  // Reihenfolge aus Einstellungen → Navigation (Abschnitt „Verwaltung“); ohne sie die Folge oben.
  return sortByIds(tabs, flatOrder(config?.admin_order));
}

/**
 * Für Einstellungen → Navigation (Abschnitt „Verwaltung“): Name jeder Kachel und ob ihr Bereich an ist, unabhängig von
 * den Rechten der Person, die gerade einstellt (die Reihenfolge gilt für alle).
 */
export function adminTileCatalog(): Record<string, { label: string; on: boolean }> {
  const f = config?.features;
  const on = (...keys: Feature[]) => keys.every((k) => !!f?.[k]);
  return {
    mitglieder: { label: t('Mitglieder'), on: true },
    ehemalige: { label: t('Ehemalige'), on: true },
    passive: { label: t('Passive'), on: on('passive') },
    anfragen: { label: t('Anfragen'), on: !!config?.registration || (config?.pendingRegistrations ?? 0) > 0 },
    meldungen: { label: t('Fehlermeldungen'), on: true },
    aenderungen: { label: t('Änderungen'), on: true },
    bericht: { label: t('Bericht'), on: true },
    punkte: { label: `${sec.points} +`, on: on('points') },
    strafe: { label: `${sec.penalties} +`, on: on('penalties') },
    befoerderungen: { label: t('Beförderungen'), on: on('ranks', 'points') },
    aufnahmen: { label: t('Aufnahmen'), on: on('attendance') },
    jubilaeen: { label: t('Jubiläen'), on: true },
    anwesenheit: { label: sec.attendance, on: on('attendance') },
    brett: { label: sec.board, on: on('board') },
    umfragen: { label: sec.polls, on: on('polls') },
    inventar: { label: sec.inventory, on: on('inventory') },
    listen: { label: sec.lists, on: on('lists') },
    arbeitsdienste: { label: t('Arbeitsdienste'), on: on('work_duties') },
    mail: { label: sec.mail, on: on('mail') },
    [SETUP]: { label: t('Einrichtungen'), on: true },
    einstellungen: { label: t('Einstellungen'), on: true },
    katalog: { label: sec.catalog, on: on('points') },
    dienstgrade: { label: sec.ranks, on: on('ranks') },
    titel: { label: sec.titles, on: on('titles') },
    aemter: { label: sec.offices, on: on('offices') },
    kompanien: { label: sec.companies, on: on('companies') },
    sponsoren: { label: sec.sponsors, on: on('sponsors') },
    seiten: { label: sec.pages, on: on('pages') },
    webseite: { label: t('Webseite'), on: on('website') },
  };
}

/** Bereiche unter „Einrichtungen“; der Sammelknopf erscheint erst ab zweien, ein einzelner steht direkt auf der Startseite. */
export function setupTabs(): AdminTab[] {
  const tabs = sortByIds(
    adminTabs().filter((t) => t.group === SETUP),
    setupOrder(config?.admin_order),
  );
  return tabs.length > 1 ? tabs : [];
}

/** Knöpfe der Startseite der Verwaltung: „Einrichtungen“ statt ihrer Bereiche, ganz unten vor den Einstellungen. */
function startTabs(): AdminTab[] {
  const setup = setupTabs();
  const tabs = adminTabs().filter((t) => !setup.some((s) => s.id === t.id));
  // Nur Bereiche der Einrichtungen: keine Seite mit einem einzigen Knopf, sie stehen gleich auf der Startseite.
  if (setup.length === 0 || tabs.length === 0) return adminTabs();
  // „Einrichtungen“ steht, wo die Reihenfolge es sagt (Standard: vor den Einstellungen).
  const entry: AdminTab = { id: SETUP, label: t('Einrichtungen'), on: true, route: `verwaltung/${SETUP}` };
  return sortByIds([...tabs, entry], startOrder(config?.admin_order));
}

export type MenuItem = { id: string; label: string; onSelect: () => void };

/**
 * Aufklappmenü (Burger-Menü): Der Knopf zeigt den aktuellen Eintrag, ein Tipp klappt die Liste aller Einträge auf.
 * Schließt bei Auswahl, Escape oder Tipp daneben. Für „Meins“ und für die Seiten eines Mitglieds.
 */
export function MenuNav({
  label,
  items,
  active,
  className = '',
}: {
  label: string;
  items: MenuItem[];
  active: string;
  className?: string;
}) {
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLElement>(null);
  const listId = `menu-${label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`;
  useEffect(() => {
    if (!open) return;
    const onDown = (e: PointerEvent) => !ref.current?.contains(e.target as Node) && setOpen(false);
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && setOpen(false);
    document.addEventListener('pointerdown', onDown);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('pointerdown', onDown);
      document.removeEventListener('keydown', onKey);
    };
  }, [open]);
  if (items.length < 2) return null;
  const current = items.find((t) => t.id === active) ?? items[0];
  return (
    <nav className={`admin-menu ${className}`.trim()} aria-label={label} ref={ref}>
      <button type="button" className="admin-menu-toggle" aria-expanded={open} aria-controls={listId} onClick={() => setOpen((o) => !o)}>
        <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true">
          <path d="M3 6h18v2H3zm0 5h18v2H3zm0 5h18v2H3z" fill="currentColor" />
        </svg>
        <span className="admin-menu-current">
          <Caps text={current.label} />
        </span>
        <span className="admin-menu-chevron" aria-hidden="true">
          {open ? '▴' : '▾'}
        </span>
      </button>
      {open && (
        <ul id={listId} className="card admin-menu-list">
          {items.map((t) => (
            <li key={t.id}>
              <button
                type="button"
                className={t.id === current.id ? 'active' : ''}
                aria-current={t.id === current.id ? 'page' : undefined}
                onClick={() => {
                  setOpen(false);
                  t.onSelect();
                }}
              >
                <Caps text={t.label} />
              </button>
            </li>
          ))}
        </ul>
      )}
    </nav>
  );
}

/** Symbole der Verwaltung und von „Intern“ (24 × 24, Linien in Textfarbe). */
const ADMIN_ICONS: Record<string, ReactNode> = {
  uebersicht: (
    <>
      <rect x="3" y="5" width="18" height="14" rx="2" />
      <circle cx="8.5" cy="10.5" r="2" />
      <path d="M5.5 16c.3-1.7 1.4-2.6 3-2.6s2.7.9 3 2.6M14.5 10h4M14.5 14h4" />
    </>
  ),
  konto: (
    <>
      <circle cx="12" cy="12" r="9" />
      <circle cx="12" cy="10" r="3" />
      <path d="M6.3 18.8c.8-2.6 2.9-4 5.7-4s4.9 1.4 5.7 4" />
    </>
  ),
  // Termine, News und Galerie: als Knopf in einem Untermenü der Navigation (Einstellungen → Navigation, Issue #277)
  termine: (
    <>
      <rect x="3" y="5" width="18" height="16" rx="2" />
      <path d="M3 10h18M8 3v4M16 3v4" />
    </>
  ),
  news: (
    <>
      <path d="M4 5h12v14a2 2 0 0 0 2 2H6a2 2 0 0 1-2-2z" />
      <path d="M16 9h3a1 1 0 0 1 1 1v9a2 2 0 0 1-4 0M7 9h6M7 13h6M7 17h4" />
    </>
  ),
  galerie: (
    <>
      <rect x="3" y="5" width="18" height="14" rx="2" />
      <circle cx="8.5" cy="10" r="1.5" />
      <path d="M21 16l-5-5-8 8" />
    </>
  ),
  // Kompanien: Schild, als Bereich in einem Untermenü und als Knopf der Verwaltung
  kompanien: (
    <>
      <path d="M12 3 5 5.5V11c0 4.6 3 8.6 7 10 4-1.4 7-5.4 7-10V5.5z" />
      <path d="M12 3v18" />
    </>
  ),
  // Sponsoren: als Bereich in einem Untermenü und als Knopf der Verwaltung
  sponsoren: (
    <path d="M12 20.5l-1.3-1.2C5.9 15 3 12.2 3 8.8 3 6.1 5.1 4 7.7 4c1.6 0 3.2.8 4.3 2 1.1-1.2 2.7-2 4.3-2C18.9 4 21 6.1 21 8.8c0 3.4-2.9 6.2-7.7 10.5z" />
  ),
  // Eigene Seiten: Blatt mit Zeilen, als Bereich in einem Untermenü und als Knopf der Verwaltung
  seiten: (
    <>
      <path d="M6 3h9l4 4v14H6z" />
      <path d="M9 11h7M9 14.5h7M9 18h4" />
    </>
  ),
  // Webseite: Globus
  webseite: (
    <>
      <circle cx="12" cy="12" r="9" />
      <path d="M3 12h18M12 3c2.5 2.6 3.8 5.6 3.8 9s-1.3 6.4-3.8 9c-2.5-2.6-3.8-5.6-3.8-9S9.5 5.6 12 3z" />
    </>
  ),
  mitglieder: (
    <>
      <circle cx="9" cy="8" r="3.5" />
      <path d="M2.5 20c0-3.6 2.9-6 6.5-6s6.5 2.4 6.5 6" />
      <circle cx="17" cy="9" r="2.5" />
      <path d="M16.5 14.1c2.9.3 5 2.4 5 5.4" />
    </>
  ),
  ehemalige: (
    <>
      <circle cx="12" cy="8" r="3.5" />
      <path d="M5.5 20c0-3.6 2.9-6 6.5-6s6.5 2.4 6.5 6" />
      <path d="M18 3.5a3 3 0 0 1 0 4" />
    </>
  ),
  // Passive: Person mit Herz (gehört dazu, ohne aktiv mitzumachen)
  passive: (
    <>
      <circle cx="10" cy="8" r="3.5" />
      <path d="M3.5 20c0-3.6 2.9-6 6.5-6 1.2 0 2.3.3 3.2.8" />
      <path d="M18 20.5s-3.5-2.1-3.5-4.4a1.8 1.8 0 0 1 3.5-.6 1.8 1.8 0 0 1 3.5.6c0 2.3-3.5 4.4-3.5 4.4z" />
    </>
  ),
  // Anfragen auf einen Zugang: Person mit Plus (wartet auf Aufnahme)
  anfragen: (
    <>
      <circle cx="10" cy="8" r="3.5" />
      <path d="M3.5 20c0-3.6 2.9-6 6.5-6 1.6 0 3 .5 4.1 1.3" />
      <path d="M18.5 14v6M15.5 17h6" />
    </>
  ),
  // Fehlermeldungen: Sprechblase mit Ausrufezeichen
  meldungen: (
    <>
      <path d="M4 5h16v11H9l-5 4z" />
      <path d="M12 8v4M12 14.5h.01" />
    </>
  ),
  // Änderungen: Uhr mit Pfeil zurück (Verlauf)
  aenderungen: (
    <>
      <path d="M3.5 12a8.5 8.5 0 1 0 2.5-6" />
      <path d="M3 3.5V8h4.5" />
      <path d="M12 7.5V12l3 2" />
    </>
  ),
  // Bericht: Blatt mit Eselsohr und Balken (Zahlen eines Zeitraums)
  bericht: (
    <>
      <path d="M6 3h8.5L19 7.5V21H6z" />
      <path d="M14 3v5h5" />
      <path d="M9.5 17.5v-3M12.5 17.5v-6M15.5 17.5v-4.5" />
    </>
  ),
  punkte: <path d="M12 3l2.6 5.6 6.1.6-4.6 4.1 1.3 6L12 16.3l-5.4 3 1.3-6-4.6-4.1 6.1-.6z" />,
  strafe: (
    <>
      <rect x="3" y="6" width="18" height="13" rx="2" />
      <path d="M3 10h18M16 14.5h2" />
    </>
  ),
  katalog: <path d="M9 6h11M9 12h11M9 18h11M4.5 6h.01M4.5 12h.01M4.5 18h.01" />,
  punktekatalog: <path d="M9 6h11M9 12h11M9 18h11M4.5 6h.01M4.5 12h.01M4.5 18h.01" />,
  dienstgrade: <path d="M5 11l7-5 7 5M5 17l7-5 7 5" />,
  befoerderungen: (
    <>
      <circle cx="12" cy="12" r="9" />
      <path d="M12 16.5v-9M8 11l4-4 4 4" />
    </>
  ),
  aufnahmen: (
    <>
      <circle cx="10" cy="8" r="4" />
      <path d="M3 20c0-3.9 3.1-7 7-7 1.4 0 2.7.4 3.8 1.1M15 18l2 2 4-4.5" />
    </>
  ),
  // Jubiläen: Medaille am Band
  jubilaeen: (
    <>
      <circle cx="12" cy="9" r="6" />
      <path d="M8.5 13.5 7 21l5-2.5 5 2.5-1.5-7.5" />
    </>
  ),
  titel: (
    <>
      <circle cx="12" cy="15" r="5" />
      <path d="M8 3l2.5 7.5M16 3l-2.5 7.5M8 3h8" />
    </>
  ),
  aemter: (
    <>
      <rect x="3" y="7" width="18" height="13" rx="2" />
      <path d="M9 7V5a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2M3 13h18" />
    </>
  ),
  anwesenheit: (
    <>
      <rect x="5" y="4" width="14" height="17" rx="2" />
      <path d="M9 4V3h6v1M9 13l2 2 4-4" />
    </>
  ),
  dokumente: (
    <>
      <path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z" />
      <path d="M14 3v5h5M9 13h6M9 17h6" />
    </>
  ),
  listen: (
    <>
      <rect x="4" y="3" width="16" height="18" rx="2" />
      <path d="M8 8h8M8 12h8M8 16h5" />
    </>
  ),
  // Arbeitsdienste: Schaufel (auch die Kachel unter Intern)
  arbeitsdienste: (
    <>
      <path d="M14.5 3.5l6 6M17.5 6.5L9 15" />
      <path d="M9 15l-3.5-.5L3 17l4 4 2.5-2.5L9 15z" />
    </>
  ),
  brett: (
    <>
      <rect x="3" y="4" width="18" height="15" rx="2" />
      <path d="M7 9h10M7 13h6M12 4V2" />
    </>
  ),
  mail: (
    <>
      <rect x="3" y="5" width="18" height="14" rx="2" />
      <path d="M3.5 6.5l8.5 6.5 8.5-6.5" />
    </>
  ),
  einrichtungen: <path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3.5 17.5a2.1 2.1 0 0 0 3 3l5.8-5.8a4 4 0 0 0 5.4-5.4l-2.6 2.6-2.4-.6-.6-2.4z" />,
  umfragen: <path d="M5 20v-9M12 20V5M19 20v-6M3 20h18" />,
  inventar: <path d="M3 7.5L12 3l9 4.5v9L12 21l-9-4.5zM3 7.5l9 4.5 9-4.5M12 12v9" />,
  einstellungen: (
    <>
      <path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12" />
      <circle cx="16" cy="6" r="2" />
      <circle cx="10" cy="12" r="2" />
      <circle cx="18" cy="18" r="2" />
    </>
  ),
};

export function AdminIcon({ id }: { id: string }) {
  return (
    <svg
      viewBox="0 0 24 24"
      width="30"
      height="30"
      aria-hidden="true"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.8"
      strokeLinecap="round"
      strokeLinejoin="round"
    >
      {ADMIN_ICONS[id]}
    </svg>
  );
}

/** Startseite der Verwaltung: je Bereich ein Knopf mit Symbol; mit group die Bereiche unter „Einrichtungen“. */
export function AdminMenu({ group }: { group?: string }) {
  const promotion = usePromotionsDue();
  useAdminCounts(!group);
  const counts = {
    promotions: promotion.due,
    promotionsSoon: promotion.soon,
    registrations: config?.pendingRegistrations,
    reports: config?.openReports,
    admissions: config?.admissionsDue,
    admissionsSoon: config?.admissionsSoon,
    jubilees: config?.jubileesDue,
  };
  // Daten der Bereiche hinter den Knöpfen im Leerlauf vorab laden (auch die unter „Einrichtungen“), beim Antippen sofort.
  usePrefetchMenu(
    'verwaltung',
    (group ? setupTabs() : adminTabs()).map((t) => t.id),
  );
  return (
    <nav aria-label={group ? t('Einrichtungen') : t('Verwaltung')}>
      <TileArrange pages={[group ? 'einrichtungen' : 'verwaltung']}>
        <TileGrid
          page={group ? 'einrichtungen' : 'verwaltung'}
          className="admin-tiles"
          tiles={(group ? setupTabs() : startTabs()).map((t) => {
            const badge = tileCount(t.id, counts);
            const soon = tileSoonCount(t.id, counts);
            return {
              id: t.id,
              label: t.label,
              node: (
                <button
                  type="button"
                  className="card admin-tile"
                  title={tileTitle(badge, soon)}
                  onClick={() => navigate(t.route ?? `verwaltung/${t.id}`)}
                  {...prefetchOnTap(...menuSources('verwaltung', t.id))}
                >
                  <AdminIcon id={t.id} />
                  <span className="tile-label">
                    <Caps text={t.label} />
                  </span>
                  {(badge || soon) && (
                    // Zahl im Kreis an der Ecke: was dort gerade ansteht (rot), daneben was bald ansteht (Akzentfarbe);
                    // erklärt im title.
                    <span className="count-badges" aria-hidden="true">
                      {soon && <span className="count-badge count-badge-soon">{soon.text}</span>}
                      {badge && <span className="count-badge">{badge.text}</span>}
                    </span>
                  )}
                </button>
              ),
            };
          })}
        />
      </TileArrange>
    </nav>
  );
}

/** Zurück zur Startseite der Verwaltung (aus einem Bereich unter „Einrichtungen“ dorthin); nur, wenn es dort mehr als einen
 * Bereich gibt. */
export function AdminBack({ from }: { from?: string } = {}) {
  if (adminTabs().length < 2) return null;
  if (from && setupTabs().some((t) => t.id === from) && startTabs().some((t) => t.id === SETUP))
    return (
      <button type="button" className="btn btn-link back" onClick={() => goBack(`verwaltung/${SETUP}`)}>
        ‹ {t('Einrichtungen')}
      </button>
    );
  return (
    <button type="button" className="btn btn-link back" onClick={() => goBack('verwaltung')}>
      ‹ {t('Verwaltung')}
    </button>
  );
}
