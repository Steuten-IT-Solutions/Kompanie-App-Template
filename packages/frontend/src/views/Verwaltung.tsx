import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from 'react';
import {
  api,
  ApiError,
  can,
  config,
  inBackground,
  levelLabel,
  personFactor,
  roleInfo,
  roleLabels,
  type CatalogItem,
  type CreatedUser,
  type Level,
  type FormerMember,
  type MemberDetail,
  type MemberSummary,
  type OpenPenalty,
  type Penalty,
  type PointEntry,
} from '../api';
import brand from '../generated/brand';
import { formatDate, formatEuro, formatPoints, formatYearOrDate, parseEuroToCents, groupCounts as countLabels, todayYmd } from '../format';
import { usePageTitle } from '../pageTitle';
import { goBack, navigate, redirect as redirectTo, useEntryState } from '../router';
import { batchFrom, neighbors, prefetchOrder, usePrefetchChain, useSwipeDrag } from '../swipe';
import { AdminBack, AdminMenu, adminTabs, setupTabs } from '../adminNav';
import {
  AddressFields,
  Caps,
  DateRow,
  emptyName,
  EmailField,
  Empty,
  ErrorBox,
  FoldSection,
  Loading,
  MemberPicker,
  NameFields,
  PhoneField,
  rich,
  Sheet,
  StatCard,
  trimName,
  useAsync,
  RowOpen,
} from '../ui';
import { normalizeEmail } from '../email';
import { normalizePhone } from '../phone';
import { addressInput, EMPTY_ADDRESS } from '../address';
import { PersonalPanel } from '../personal';
import { cacheKey, dataCache, prefetch } from '../dataCache';
import { prefetchOnTap, sources } from '../viewData';
import { PersonName, PersonSkeleton } from '../skeleton';
import { memberPreview, type MemberPreview } from '../memberPreview';
import { createImageQueue } from '../imageQueue';
import Anwesenheit from './Anwesenheit';
import { newRequestId, type BookingKind, type PendingBooking } from '../bookingOutbox';
import { bookingOutbox, usePendingBookings } from '../bookingSync';
import { queuedMessage, shouldQueue } from '../offlineQueue';
import { askPersistentStorage } from '../offlineRejectedStore';
import { markSaved } from '../unsaved';
import { preloadBadge, RankBadge, rankName, RankStack } from '../RankBadge';
import { MemberRank, Promotions, RankList, ranksUsePoints } from './DienstgradeVerwalten';
import { installUrl } from '../install';
import { useDragSort, useSaveQueue } from '../dragSort';
import { PenaltyRow } from './Strafen';
import {
  AccountPanel,
  BulkNewMembers,
  confirmNewAdmin,
  Credentials,
  NewAccountExtraRoles,
  NewAccountRole,
  validExtraRoles,
} from './Konten';
import { TitleBadges } from '../TitleBadges';
import { MemberTitles, TitleList } from './TitelVerwalten';
import { OfficeAdmin } from './AemterVerwalten';
import { SponsorAdmin } from './SponsorenVerwalten';
import { PageAdmin } from './SeitenVerwalten';
import { WebsiteAdmin } from './WebseiteVerwalten';
import { PassiveAdmin, PassiveDetail } from './Passive';
import { PassiveImport } from './PassiveImport';
import { Bericht } from './Bericht';
import { CompanyAdmin, MemberCompanies } from './KompanienVerwalten';
import { ListAdmin } from './ListenVerwalten';
import { MailAdmin } from './EmailsVerwalten';
import { PersonOffices } from './Aemter';
import { MemberEquipment } from './Ausruestung';
import {
  browseOrder,
  defaultDir,
  dirLabel,
  listName,
  loadMemberOrder,
  MEMBER_SORT_LABELS,
  orderFor,
  saveMemberOrder,
  setBrowseOrder,
  type BrowseEntry,
  sortMembers,
  type MemberOrder,
  type MemberSort,
} from '../memberSort';
import {
  BirthdayFields,
  birthdayString,
  canEnterBirthdays,
  canSetBirthdays,
  emptyBirthday,
  formatBirthday,
  MemberBirthday,
  readBirthday,
} from '../birthdays';
import { joinText, MemberJoinYear } from '../joinYear';
import { hasOverrides, MemberRightsPanel } from './Rechte';
import { MemberAvatar, PhotoPicker, preloadAvatar, ZoomableAvatar, type PreparedPhoto } from '../memberPhoto';
import { FORMER_SORTS, FormerImport, FormerList, FormerPanel, NewFormer, REASON_OPTIONS } from './Ehemalige';
import { MemberImport } from './MitgliederImport';
import { startPersonPreview } from '../preview';
import { MemberAttendance } from '../memberAttendance';
import { AnfrageDetail, Anfragen } from './Anfragen';
import { Meldungen } from './Meldungen';
import { Aenderungen } from './Aenderungen';
import { newlyDue } from '../promotionCheck';
import { promotionsAllowed, refreshPromotions, setReached, useReached } from '../promotionsDue';
import { confirmAsk, promptAsk } from '../ask';
import { AdmissionNotice, Admissions, MemberAdmission } from './Aufnahmen';
import { Jubilees } from './Jubilaeen';
import { WorkDutyAdmin } from './ArbeitsdiensteVerwalten';
import { localeTag, t, tn } from '../i18n';

type Sub =
  | 'mitglieder'
  | 'ehemalige'
  | 'passive'
  | 'anfragen'
  | 'meldungen'
  | 'aenderungen'
  | 'bericht'
  | 'punkte'
  | 'strafe'
  | 'katalog'
  | 'dienstgrade'
  | 'befoerderungen'
  | 'aufnahmen'
  | 'jubilaeen'
  | 'titel'
  | 'aemter'
  | 'kompanien'
  | 'sponsoren'
  | 'seiten'
  | 'webseite'
  | 'anwesenheit'
  | 'listen'
  | 'arbeitsdienste'
  | 'mail';

const sec = brand.labels.sections;

/** Bereich an und das Recht dazu (Punkte bzw. Strafen vergeben sind getrennte Rechte). */
const canPoints = (): boolean => !!config?.features.points && can('manage_points');
const canPenalties = (): boolean => !!config?.features.penalties && can('manage_penalties');
const canRanks = (): boolean => !!config?.features.ranks && can('manage_ranks');
// Leserechte (Rechte in Lesen und Schreiben aufgeteilt): Punkte und Strafen der Mitglieder sehen, ohne zu buchen
const seePoints = (): boolean => !!config?.features.points && can('view_points');
const seePenalties = (): boolean => !!config?.features.penalties && can('view_penalties');

/** Hinweis nach dem Vergeben von Punkten: Diese Mitglieder haben neu die Schwelle für eine Beförderung erreicht. */
function ReachedNotice() {
  const reached = useReached();
  if (reached.length === 0) return null;
  return (
    <div className="card notice-card" role="status">
      <h3 className="section-title">
        {reached.length === 1 ? t('Neue Beförderungsschwelle erreicht') : t('Neue Beförderungsschwellen erreicht')}
      </h3>
      <ul className="notice-list">
        {reached.map((r) => (
          <li key={r.user_id}>
            <strong>{r.name}</strong>: {t('Schwelle für „{rank}“ erreicht', { rank: r.rank })}
          </li>
        ))}
      </ul>
      <div className="button-row">
        <button
          className="btn"
          type="button"
          onClick={() => {
            setReached([]);
            navigate('verwaltung/befoerderungen');
          }}
        >
          {t('Zu den Beförderungen')}
        </button>
        <button className="btn btn-secondary" type="button" onClick={() => setReached([])}>
          {t('Schließen')}
        </button>
      </div>
    </div>
  );
}

export default function Verwaltung({ path, onToast }: { path: string[]; onToast: (msg: string) => void }) {
  const [sub, arg] = [path[0] as Sub | 'mitglied' | 'neu' | 'neu-mehrere' | 'import' | 'einrichtungen' | undefined, path[1]];
  const preselect = arg && /^\d+$/.test(arg) ? [Number(arg)] : [];
  // Vorschlag aus einer Anwesenheitsliste: verwaltung/punkte/anwesenheit-<id> bzw. verwaltung/strafe/anwesenheit-<id>
  const fromList = arg && /^anwesenheit-\d+$/.test(arg) ? Number(arg.slice(12)) : null;

  const tabs = adminTabs();
  const subs = tabs.filter((t) => !t.route);
  // Ohne Unterseite die Startseite mit allen Bereichen; gibt es nur einen, öffnet er gleich.
  const only = tabs.length === 1 ? tabs[0] : null;
  const active: Sub | null = subs.some((t) => t.id === sub) ? (sub as Sub) : !sub && only && !only.route ? (only.id as Sub) : null;
  const redirect = !sub && only?.route ? only.route : null;
  usePageTitle(tabs.find((tab) => tab.id === active)?.label ?? '');
  useEffect(() => {
    if (redirect) redirectTo(redirect);
  }, [redirect]);
  if (redirect) return null;
  // „‹ Verwaltung“ auf der ersten Seite eines Bereichs; Unterseiten (Mitglied, Liste, Amt …) haben ihren eigenen Rückweg.
  // Die Liste aller offenen Strafen führt zurück zum Formular („‹ … eintragen“).
  const showBack = !!active && (!arg || ((active === 'punkte' || active === 'strafe') && fromList === null && arg !== 'offen'));
  // „Einrichtungen“: Sammelseite für Katalog, Dienstgrade, Titel und Ämter (adminNav.tsx)
  const setup = !active && sub === 'einrichtungen' && setupTabs().length > 0;

  return (
    <div>
      {(showBack || setup) && <AdminBack from={active ?? undefined} />}
      <ReachedNotice />
      <AdmissionNotice />
      {setup ? (
        <AdminMenu group="einrichtungen" />
      ) : sub === 'mitglied' && arg ? (
        <MemberDetailView base="mitglied" id={Number(arg)} page={path[2]} onToast={onToast} />
      ) : active === 'ehemalige' && arg && /^\d+$/.test(arg) ? (
        <MemberDetailView base="ehemalige" id={Number(arg)} page={path[2]} onToast={onToast} />
      ) : sub === 'neu' && can('create_users') ? (
        <NewMember />
      ) : sub === 'neu-mehrere' && can('create_users') ? (
        <BulkNewMembers canPoints={canPoints()} />
      ) : sub === 'import' && can('create_users') ? (
        <ImportPage />
      ) : active === 'ehemalige' && arg === 'neu' ? (
        <NewFormer />
      ) : active === 'ehemalige' && arg === 'import' ? (
        <FormerImport onToast={onToast} />
      ) : active === 'ehemalige' ? (
        <FormerList />
      ) : active === 'passive' && arg === 'import' && can('manage_passive') ? (
        <PassiveImport onToast={onToast} />
      ) : active === 'passive' && arg && /^\d+$/.test(arg) ? (
        <PassiveDetail key="passive-card" id={Number(arg)} onToast={onToast} />
      ) : active === 'passive' ? (
        <PassiveAdmin onToast={onToast} />
      ) : active === 'anfragen' && arg && /^\d+$/.test(arg) ? (
        <AnfrageDetail key="registration-card" id={Number(arg)} onToast={onToast} />
      ) : active === 'anfragen' ? (
        <Anfragen />
      ) : active === 'meldungen' ? (
        <Meldungen onToast={onToast} />
      ) : active === 'aenderungen' ? (
        <Aenderungen onToast={onToast} />
      ) : active === 'bericht' ? (
        <Bericht onToast={onToast} />
      ) : (active === 'punkte' || active === 'strafe') && fromList !== null ? (
        <FromAttendance key={path.join('/')} listId={fromList} kind={active} onToast={onToast} />
      ) : active === 'punkte' ? (
        <GivePoints key={path.join('/')} preselect={preselect} onToast={onToast} />
      ) : active === 'strafe' && arg === 'offen' ? (
        <OpenPenalties onToast={onToast} />
      ) : active === 'strafe' ? (
        <GivePenalty key={path.join('/')} preselect={preselect} onToast={onToast} />
      ) : active === 'katalog' ? (
        <Catalog onToast={onToast} />
      ) : active === 'dienstgrade' ? (
        <RankList onToast={onToast} />
      ) : active === 'befoerderungen' ? (
        <Promotions />
      ) : active === 'aufnahmen' ? (
        <Admissions />
      ) : active === 'jubilaeen' ? (
        <Jubilees onToast={onToast} />
      ) : active === 'titel' ? (
        <TitleList onToast={onToast} />
      ) : active === 'aemter' ? (
        <OfficeAdmin path={path.slice(1)} onToast={onToast} />
      ) : active === 'kompanien' ? (
        <CompanyAdmin onToast={onToast} />
      ) : active === 'sponsoren' ? (
        <SponsorAdmin onToast={onToast} />
      ) : active === 'seiten' ? (
        <PageAdmin onToast={onToast} />
      ) : active === 'webseite' ? (
        <WebsiteAdmin onToast={onToast} />
      ) : active === 'anwesenheit' ? (
        <Anwesenheit key={arg ?? ''} id={arg && /^\d+$/.test(arg) ? Number(arg) : undefined} onToast={onToast} />
      ) : active === 'listen' ? (
        <ListAdmin path={path.slice(1)} onToast={onToast} />
      ) : active === 'arbeitsdienste' ? (
        <WorkDutyAdmin path={path.slice(1)} onToast={onToast} />
      ) : active === 'mail' ? (
        <MailAdmin path={path.slice(1)} onToast={onToast} />
      ) : active === 'mitglieder' ? (
        <Members />
      ) : (
        <AdminMenu />
      )}
    </div>
  );
}

/* ------------------------------------------------------------------ */

/** Verwaltung → Mitglied anlegen → Aus Datei importieren (auch Anwärter und Ehemalige). */
function ImportPage() {
  return (
    <div>
      <button type="button" className="btn btn-link back" onClick={() => goBack('verwaltung/neu')}>
        ‹ {t('Einzeln anlegen')}
      </button>
      <h2 className="member-name">{t('Mitglieder importieren')}</h2>
      <MemberImport onDone={() => navigate('verwaltung/mitglieder')} />
    </div>
  );
}

/**
 * Sortierungen der Mitgliederliste: nach Punkten nur, wer sie sieht; nach Eintritt alle (ohne view_accounts zählt der
 * Eintritt, den die Person auf ihrer Seite zeigt, wie unter „Intern“); nach Austritt nur bei den Ehemaligen.
 */
const memberSorts = (): MemberSort[] =>
  (Object.keys(MEMBER_SORT_LABELS) as MemberSort[]).filter((s) => s !== 'left' && (s !== 'points' || seePoints()));

/** Rolle als Titel in der Liste, solange die Person noch als Mitglied aufzunehmen ist (Häkchen an der Rolle, z. B. Anwärter). */
const admitRole = (level: Level) => {
  const r = roleInfo(level);
  return r?.promotable ? r.label : undefined;
};

function Members() {
  // Rollen sehen und danach filtern (auch Gäste): wer Konten sieht
  const canPromote = can('view_accounts');
  // Suche und Filter: beim Zurückkommen aus einem Mitglied wie verlassen (die Stelle in der Liste merkt router.ts);
  // wer die Liste neu öffnet, fängt wieder oben an.
  const [showGuests, setShowGuests] = useEntryState('members-guests', false);
  // Filter und Sortierung zunächst eingeklappt
  const [filtersOpen, setFiltersOpen] = useEntryState('members-filters', false);
  // Filter nach Rolle: Grundrolle oder Zusatzrolle (Issue #66). Gäste lassen sich auch ohne Häkchen wählen.
  const [role, setRole] = useEntryState<Level>('members-role', '');
  const loadGuests = showGuests || (canPromote && role === 'guest');
  // Rollen nur mit dem Kalender (z. B. Anwärter) immer: Sie stehen in der Liste und zählen im Zähler oben mit.
  const { data, error, loading, reload } = useAsync(() => api.members(loadGuests, true), [loadGuests], 'members');
  // Filter nach Titel (nur, wer Titel sieht)
  const [title, setTitle] = useEntryState<number | null>('members-title', null);
  const [query, setQuery] = useEntryState('members-query', '');
  const [stored, setStored] = useState<MemberOrder>(loadMemberOrder);
  const sortOptions = memberSorts();
  const order = orderFor(stored, sortOptions);
  const changeOrder = (next: MemberOrder) => {
    setStored(next);
    saveMemberOrder(next);
  };
  // Gemerkter Titel, den niemand mehr trägt: nicht still weiterfiltern.
  const activeTitle = title !== null && (data ?? []).some((m) => (m.titles ?? []).some((t) => t.id === title)) ? title : null;
  // Hinweis am eingeklappten Bereich, damit ein gesetzter Filter nicht übersehen wird (die Sortierung zählt nicht).
  const filtersActive = role !== '' || activeTitle !== null || showGuests;
  const list = useMemo(
    () =>
      sortMembers(
        (data ?? []).filter(
          (m) =>
            m.name.toLowerCase().includes(query.trim().toLowerCase()) &&
            (role === '' || m.level === role || (m.extra_roles ?? []).includes(role)) &&
            (activeTitle === null || (m.titles ?? []).some((t) => t.id === activeTitle)),
        ),
        order,
      ),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [data, query, role, activeTitle, order.sort, order.dir],
  );
  // Rollen, die in der Liste vorkommen, dazu (wer Rollen vergibt) Gäste
  const present = new Set((data ?? []).flatMap((m) => [m.level, ...(m.extra_roles ?? [])]));
  if (canPromote) present.add('guest');
  const roleOptions = (config?.roles ?? []).filter((r) => present.has(r.key));
  // Zähler je Gruppe wie in der Anwesenheit: alle mit Rolle (ohne Gäste), unabhängig von Suche und Filter.
  // In umgekehrter Reihenfolge der Rollen (Einstellungen → Rollen, von unten nach oben).
  const groupCounts = useMemo(() => {
    const n = new Map<Level, number>();
    for (const m of data ?? []) if (m.group) n.set(m.group, (n.get(m.group) ?? 0) + 1);
    return countLabels(config?.roles ?? [], n);
  }, [data]);
  // Fotos nur, wenn es welche gibt: sonst bliebe die Liste wie bisher, ohne Spalte nur mit Anfangsbuchstaben.
  const withPhotos = (data ?? []).some((m) => m.photo_url);
  // Titel, die in der Liste vorkommen, alphabetisch
  const titleOptions = [...new Map((data ?? []).flatMap((m) => m.titles ?? []).map((t) => [t.id, t])).values()].sort((a, b) =>
    a.title.localeCompare(b.title, 'de'),
  );

  function open(id: number) {
    setBrowseOrder('mitglied', list);
    navigate(`verwaltung/mitglied/${id}`);
  }

  if (loading && !data) return <Loading shape="people" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;

  return (
    <div>
      {groupCounts.length > 0 && (
        <p className="member-counts small muted" role="status">
          {groupCounts.join(' · ')}
        </p>
      )}
      {can('create_users') && (
        <div className="button-row add-member">
          <button className="btn" onClick={() => navigate('verwaltung/neu')}>
            + {t('Mitglied anlegen')}
          </button>
        </div>
      )}
      <input
        className="search"
        type="search"
        placeholder={t('Mitglied suchen …')}
        value={query}
        onChange={(e) => setQuery(e.target.value)}
        aria-label={t('Mitglied suchen')}
      />
      <button
        type="button"
        className="member-filters-toggle"
        aria-expanded={filtersOpen}
        aria-controls="member-filters"
        onClick={() => setFiltersOpen(!filtersOpen)}
      >
        {t('Filter und Sortierung')}
        {filtersActive && <span className="badge badge-role">{t('aktiv')}</span>}
        <span className="member-filters-arrow" aria-hidden="true">
          ›
        </span>
      </button>
      <div id="member-filters" className="member-filters" hidden={!filtersOpen}>
        {canPromote && roleOptions.length > 1 && (
          <select className="role-filter" value={role} onChange={(e) => setRole(e.target.value)} aria-label={t('Nach Rolle filtern')}>
            <option value="">{t('Alle Rollen')}</option>
            {roleOptions.map((r) => (
              <option key={r.key} value={r.key}>
                {r.label}
              </option>
            ))}
          </select>
        )}
        {titleOptions.length > 0 && (
          <select
            className="role-filter"
            value={activeTitle ?? ''}
            onChange={(e) => setTitle(e.target.value === '' ? null : Number(e.target.value))}
            aria-label={t('Nach {titles} filtern', { titles: sec.titles })}
          >
            <option value="">{t('Alle {titles}', { titles: sec.titles })}</option>
            {titleOptions.map((t) => (
              <option key={t.id} value={t.id}>
                {t.title}
              </option>
            ))}
          </select>
        )}
        <div className="field-row member-sort">
          {/* Kein umschließendes <label>: dessen Text enthielte sonst alle Optionen. */}
          <div className="field">
            <span id="member-sort-label">{t('Sortierung')}</span>
            <select
              aria-labelledby="member-sort-label"
              value={order.sort}
              // Neue Sortierung beginnt in ihrer üblichen Richtung (Namen A → Z, Eintritt früheste, Punkte die meisten zuerst).
              onChange={(e) => {
                const sort = e.target.value as MemberSort;
                changeOrder({ sort, dir: defaultDir(sort) });
              }}
            >
              {sortOptions.map((s) => (
                <option key={s} value={s}>
                  {s === 'points' ? sec.points : MEMBER_SORT_LABELS[s]}
                </option>
              ))}
            </select>
          </div>
          <div className="field member-sort-dir">
            <span id="member-sort-dir-label">{t('Reihenfolge')}</span>
            <button
              type="button"
              className="btn btn-secondary"
              aria-labelledby="member-sort-dir-label member-sort-dir-value"
              title={t('Reihenfolge umkehren')}
              onClick={() => changeOrder({ ...order, dir: order.dir === 'asc' ? 'desc' : 'asc' })}
            >
              <span id="member-sort-dir-value">{dirLabel(order.sort, order.dir)}</span>
            </button>
          </div>
        </div>
        {canPromote && (
          <label className="toggle">
            <input type="checkbox" checked={showGuests} onChange={(e) => setShowGuests(e.target.checked)} />
            {t('Auch Gast-Konten anzeigen (um ihnen eine Rolle zu geben)')}
          </label>
        )}
      </div>
      <ul className="card-list">
        {list.map((m) => (
          <li key={m.id} className="card row clickable member-row" onClick={() => open(m.id)} {...prefetchOnTap(sources.member(m.id))}>
            {withPhotos && <MemberAvatar url={m.photo_url} name={m.name} size="medium" />}
            <div className="row-main">
              <div className="row-title">
                <RowOpen>{listName(m, order.sort)}</RowOpen> <TitleBadges titles={m.titles} role={admitRole(m.level)} />
                {m.no_access && <span className="badge badge-no-access">{t('ohne Zugang')}</span>}
              </div>
              <div className="row-sub">
                {/* Eintritt und Punkte nur, wenn danach sortiert ist, damit die Reihenfolge nachvollziehbar ist. */}
                {order.sort === 'joined' && m.joined_on && t('Eintritt {date}', { date: formatYearOrDate(m.joined_on) })}
                {order.sort === 'joined' && m.joined_on && (m.open_cents ?? 0) > 0 && ' · '}
                {order.sort === 'points' && seePoints() && `${(m.points ?? 0).toLocaleString(localeTag())} ${sec.points}`}
                {order.sort === 'points' && seePoints() && (m.open_cents ?? 0) > 0 && ' · '}
                {(m.open_cents ?? 0) > 0 && <span className="neg">{t('{amount} offen', { amount: formatEuro(m.open_cents ?? 0) })}</span>}
              </div>
            </div>
            {/* Dienstgrad rechts, gegenüber dem Foto: Abzeichen, darunter die Bezeichnung. Ohne Dienstgrad bleibt die
                Spalte leer, damit der Text in allen Zeilen gleich mittig steht. */}
            {m.rank_title !== undefined && (
              <div className="member-row-rank">
                {m.rank_title && <RankStack url={m.rank_badge_url} title={rankName(m.rank_id, m.rank_title)} />}
              </div>
            )}
            <span className="chevron" aria-hidden="true">
              ›
            </span>
          </li>
        ))}
        {list.length === 0 && <Empty>{t('Niemand gefunden.')}</Empty>}
      </ul>
    </div>
  );
}

/* ------------------------------------------------------------------ */

/**
 * Reihenfolge zum Blättern auf der Seite einer Person: die der Liste, aus der sie geöffnet wurde. Sonst (Link, Neustart
 * der App, aus einem anderen Bereich) die ganze Liste ohne Suche und Filter in der gemerkten Sortierung, wie sie beim
 * Öffnen der Liste erscheint.
 */
function useBrowseOrder(list: 'mitglied' | 'ehemalige', id: number): BrowseEntry[] {
  const stored = browseOrder(list, id);
  const former = list === 'ehemalige';
  // Nur laden, wenn nötig; Schlüssel wie bei den Listen, daher meist ohne Wartezeit aus dem Speicher.
  const { data } = useAsync<Array<MemberSummary | FormerMember> | null>(
    () => (stored ? Promise.resolve(null) : former ? api.formerMembers() : api.members(false, true)),
    former ? [] : [false],
    former ? 'former-members' : 'members',
  );
  return useMemo(
    () =>
      stored ??
      sortMembers(data ?? [], orderFor(loadMemberOrder(), former ? FORMER_SORTS : memberSorts())).map(({ id, name }) => ({ id, name })),
    [stored, data, former],
  );
}

/** Dienstgrad dieser Person lässt sich ändern (Abzeichen antippen). */
function rankEditable(m: MemberDetail): boolean {
  return !!m.rank && (m.member || !!m.rank.rank);
}

/**
 * Zeile unter Abzeichen und Foto: Rolle(n) bzw. ehemalig. Die Rolle nur für die, die Konten sehen (Issue #349, view_accounts);
 * sonst bleiben „Ehemalig“ und „Ohne Zugang“.
 */
function roleLine(m: MemberDetail): string {
  if (!can('view_accounts')) return [m.former ? t('Ehemalig') : '', m.no_access ? t('Ohne Zugang') : ''].filter(Boolean).join(' · ');
  const role = m.former
    ? t('Ehemalig (zuvor {role})', { role: levelLabel(m.former.previous_level) })
    : (m.extra_roles ?? []).length > 0
      ? t('Rollen: {roles}', { roles: roleLabels(m) })
      : t('Rolle: {role}', { role: levelLabel(m.level) });
  return role + (m.no_access ? ` · ${t('ohne Zugang')}` : '') + (hasOverrides(m.rights) ? ` · ${t('mit Ausnahmen bei den Rechten')}` : '');
}

/**
 * Person aus den Listen im Speicher (Mitglieder mit und ohne Gäste, Ehemalige; zuerst die Liste, aus der geblättert
 * wird): Kopf ihrer Seite, solange ihre eigenen Daten noch laden.
 */
function previewFromLists(id: number, former: boolean): MemberPreview | null {
  const members = [cacheKey('members', [false]), cacheKey('members', [true])];
  const formers = [cacheKey('former-members', [])];
  const keys = former ? [...formers, ...members] : [...members, ...formers];
  return memberPreview(
    keys.map((k) => (dataCache.has(k) ? dataCache.get<Array<MemberSummary | FormerMember>>(k) : null)),
    id,
  );
}

/** Rollenzeile aus der Liste (ohne den Hinweis auf Ausnahmen bei den Rechten, den kennt erst die Seite). */
function previewRoleLine(p: MemberPreview): string {
  if (!can('view_accounts')) return p.previous_level ? t('Ehemalig') : '';
  if (p.previous_level) return t('Ehemalig (zuvor {role})', { role: levelLabel(p.previous_level) });
  if (!p.level) return '';
  return p.extra_roles.length > 0
    ? t('Rollen: {roles}', { roles: roleLabels({ level: p.level, extra_roles: p.extra_roles }) })
    : t('Rolle: {role}', { role: levelLabel(p.level) });
}

/**
 * Kopf der Seite aus der Liste (Abzeichen, Foto, Rolle, Kacheln), solange die eigenen Daten laden. Die Kacheln öffnen
 * mit `onOpen` schon ihr Fenster (es erscheint, sobald die Daten da sind); ohne (Vorschau beim Wischen) nichts. Ohne Abzeichen und Foto in der Liste der runde Platzhalter wie im Gerüst, denn die Seite
 * kann dort noch „Kein Dienstgrad“ oder das Feld fürs Foto zeigen.
 */
function MemberPreviewHead({ p, onOpen }: { p: MemberPreview; onOpen?: (sheet: 'punkte' | 'strafen') => void }) {
  const open = (sheet: 'punkte' | 'strafen') => () => onOpen?.(sheet);
  const role = previewRoleLine(p);
  return (
    <>
      <div className="member-rank-line">
        {p.rank_title && (
          <span className="member-rank-badge">
            <RankBadge url={p.rank_badge_url} title={rankName(p.rank_id, p.rank_title)} size="large" />
            <span>{rankName(p.rank_id, p.rank_title)}</span>
          </span>
        )}
        {p.photo_url ? (
          <span className="member-photo-open">
            <MemberAvatar url={p.photo_url} name={p.name} size="large" />
          </span>
        ) : (
          !p.rank_title && <span className="skeleton-box" style={{ width: 96, height: 96, borderRadius: '50%' }} />
        )}
      </div>
      {(role || can('view_accounts')) && (
        <p className="muted small member-level">{role || <span className="skeleton-text" style={{ width: '16ch' }} />}</p>
      )}
      {(seePoints() || seePenalties()) && (
        <div className="stats member-stats">
          {seePoints() && (
            <StatCard label={sec.points} value={(p.points ?? 0).toLocaleString(localeTag())} tone="good" onClick={open('punkte')} />
          )}
          {seePenalties() && (
            <StatCard
              label={t('Offen')}
              value={formatEuro(p.open_cents ?? 0)}
              tone={(p.open_cents ?? 0) > 0 ? 'warn' : 'good'}
              onClick={open('strafen')}
            />
          )}
        </div>
      )}
    </>
  );
}

/** Fotos und Abzeichen der vorgeladenen Personen (siehe MemberDetailView). */
const personImages = createImageQueue();

/** Personen je Anfrage beim Vorladen (der Server nimmt bis zu 25). */
const MEMBER_BATCH = 12;

/**
 * Daten von `id` laden und die übrigen aus `batch` gleich mit (eine Anfrage, GET /members/details): Diese legt die
 * Funktion selbst im Speicher ab (wie prefetch: nur, wenn seitdem nichts geändert wurde und noch nichts da ist). Klappt
 * der Sammelabruf nicht (z. B. kurz nach einem Update noch ein älterer Server), still nur diese eine Person.
 */
async function loadMemberBatch(id: number, batch: number[]): Promise<MemberDetail> {
  if (batch.length < 2) return api.member(id);
  const since = dataCache.generation();
  let list: MemberDetail[];
  try {
    list = await inBackground(() => api.memberDetails(batch));
  } catch {
    return api.member(id);
  }
  for (const d of list) {
    const key = cacheKey('member', [d.id]);
    if (d.id !== id && !dataCache.has(key)) dataCache.set(key, d, since);
  }
  return list.find((d) => d.id === id) ?? api.member(id);
}

/**
 * Nachbar beim Wischen: oberer Teil seiner Seite (Navigation, Name, Abzeichen, Foto, Rolle, Kacheln) aus den
 * vorgeladenen Daten, so wie er gleich erscheint. Nur zum Ansehen: inert und aria-hidden, und eigene Klasse für den
 * Namen, damit ihn niemand mit der echten Seite verwechselt. Sind die Daten noch nicht da, der Name aus der Liste und
 * Platzhalter wie im Gerüst.
 */
function MemberPeek({
  id,
  name,
  former,
  side,
  position,
  total,
}: {
  id: number;
  name?: string;
  former: boolean;
  side: 'prev' | 'next';
  position: number;
  total: number;
}) {
  const key = cacheKey('member', [id]);
  const m = dataCache.has(key) ? dataCache.get<MemberDetail>(key) : null;
  const preview = m ? null : previewFromLists(id, former);
  const rankOn = !!m && rankEditable(m);
  const avatar = !!m && (!!m.photo_url || !!m.photo_editable);
  const none = () => {};
  return (
    <div className={`member-peek member-peek-${side}`} aria-hidden="true" ref={(el) => el?.setAttribute('inert', '')}>
      <div className="member-nav">
        <button type="button" className="btn btn-link back">
          ‹ {(m ? m.former : former) ? t('Ehemalige') : t('Alle Mitglieder')}
        </button>
        <span className="member-step">
          <button type="button" className="btn btn-link" disabled={position === 1}>
            ‹
          </button>
          <span className="muted small">
            {position} / {total}
          </span>
          <button type="button" className="btn btn-link" disabled={position === total}>
            ›
          </button>
        </span>
      </div>
      {m ? (
        <>
          <h2 className={`member-peek-name member-name-centered${m.rank_title || rankOn || avatar ? ' with-rank' : ''}`}>{m.name}</h2>
          {(m.rank_title || rankOn || avatar) && (
            <div className="member-rank-line">
              {(m.rank_title || rankOn) && (
                <span className={`member-rank-badge${rankOn ? ' member-rank-open' : ''}`}>
                  {m.rank_title ? (
                    <>
                      <RankBadge url={m.rank_badge_url} title={rankName(m.rank_id, m.rank_title)} size="large" />
                      <span>{rankName(m.rank_id, m.rank_title)}</span>
                    </>
                  ) : (
                    <>
                      <span className="rank-badge-none">+</span>
                      <span>{t('Kein {rank}', { rank: brand.labels.rank })}</span>
                    </>
                  )}
                </span>
              )}
              {avatar && (
                <span className="member-photo-open">
                  <MemberAvatar url={m.photo_url} name={m.name} size="large" />
                </span>
              )}
            </div>
          )}
          {roleLine(m) && <p className="muted small member-level">{roleLine(m)}</p>}
          {(seePoints() || seePenalties()) && (
            <div className="stats member-stats">
              {seePoints() && (
                <StatCard label={sec.points} value={(m.points ?? 0).toLocaleString(localeTag())} tone="good" onClick={none} />
              )}
              {seePenalties() && (
                <StatCard
                  label={t('Offen')}
                  value={formatEuro(m.open_cents ?? 0)}
                  tone={(m.open_cents ?? 0) > 0 ? 'warn' : 'good'}
                  onClick={none}
                />
              )}
            </div>
          )}
        </>
      ) : preview ? (
        <>
          <h2 className="member-peek-name member-name-centered with-rank">{preview.name}</h2>
          <MemberPreviewHead p={preview} />
        </>
      ) : (
        <>
          <h2 className="member-peek-name member-name-centered with-rank">
            <PersonName name={name} />
          </h2>
          <PersonSkeleton status={false} />
        </>
      )}
    </div>
  );
}

/** Fenster auf der Seite eines Mitglieds; stehen in der Adresse (verwaltung/mitglied/<id>/<fenster>), damit „Zurück“ sie schließt. */
type MemberSheet = 'punkte' | 'strafen' | 'dienstgrad' | 'titel' | 'kompanien' | 'geburtstag' | 'eintritt' | 'austritt' | 'anwesenheit';
const MEMBER_SHEETS: MemberSheet[] = [
  'punkte',
  'strafen',
  'dienstgrad',
  'titel',
  'kompanien',
  'geburtstag',
  'eintritt',
  'austritt',
  'anwesenheit',
];
/** Fenster in der App geöffnet (eigener Verlaufseintrag): Schließen geht dann zurück, sonst (Link) ersetzt es die Adresse. */
let sheetOpenedHere = false;

/**
 * Mitglied in der Verwaltung, alles auf einer Seite: Name, Dienstgradabzeichen und Foto, Rolle, Kacheln für Punkte,
 * Offen und Titel, Eintritt und Austritt, Anwesenheit, Ämter, persönliche Angaben mit dem Geburtstag (ohne view_personal steht er bei
 * Eintritt und Austritt), ganz unten „Konto und Rolle“ zum Aufklappen. Bearbeitet
 * wird durch Antippen: Es öffnet sich ein Fenster (verwaltung/mitglied/<id>/<fenster>; ältere Links auf die früheren
 * Unterseiten öffnen so das passende Fenster). Ehemalige haben dieselbe Seite unter verwaltung/ehemalige/<id>; steht
 * eine Person unter der falschen Adresse (alter Link, gerade als ehemalig eingetragen oder wieder aufgenommen), leitet
 * die Seite um.
 */
function MemberDetailView({
  base,
  id,
  page,
  onToast,
}: {
  base: 'mitglied' | 'ehemalige';
  id: number;
  page?: string;
  onToast: (msg: string) => void;
}) {
  const s = sources.member(id);
  const { data, error, loading, reload } = useAsync(s.load, s.deps, s.key);
  const [busy, setBusy] = useState(false);
  // Erst nach dem Laden entscheiden: Daten aus dem Speicher könnten veraltet sein.
  const target = !loading && data?.id === id ? (data.former ? 'ehemalige' : 'mitglied') : base;
  useEffect(() => {
    if (target !== base) redirectTo(`verwaltung/${target}/${id}${page ? `/${page}` : ''}`);
  }, [target, base, id, page]);
  // Wischen blättert durch die Liste, aus der das Mitglied geöffnet wurde, im Kreis (nach dem letzten das erste). Ohne
  // Verlaufseintrag, damit „Zurück“ nicht durch jedes Mitglied führt.
  const order = useBrowseOrder(base, id);
  const ids = useMemo(() => order.map((e) => e.id), [order]);
  const nameOf = (other: number | null) => order.find((e) => e.id === other)?.name;
  const { prev, next, index } = neighbors(ids, id, true);
  const show = (other: number | null) => other !== null && redirectTo(`verwaltung/${base}/${other}`);
  // Karussell: Die Karte folgt dem Finger, daneben stehen die Nachbarn; beim Loslassen gleitet sie hinüber.
  const root = useRef<HTMLDivElement>(null);
  const track = useRef<HTMLDivElement>(null);
  const swipe = useSwipeDrag(root, track, {
    canPrev: prev !== null,
    canNext: next !== null,
    onCommit: (step) => show(step === 1 ? next : prev),
  });
  // Alle Personen der Reihenfolge vorladen (Daten, Foto, Abzeichen), nacheinander von hier nach außen: Nach dem Wechsel
  // steht ihre Seite sofort, ohne Gerüst. Fotos und Abzeichen laden in einer eigenen Schlange (personImages), damit die
  // Daten der weiter entfernten Personen nicht auf sie warten. Erst nach den eigenen Daten und erneut nach jedem Laden, denn eigene
  // Änderungen leeren den Speicher. Steht ein direkter Nachbar bereit, neu zeichnen (seine Vorschau beim Wischen).
  const [, setPrefetched] = useState(0);
  const queue = useMemo(() => prefetchOrder(ids, index, true), [ids, index]);
  usePrefetchChain(
    ids,
    index,
    async (n: number) => {
      const src = sources.member(n);
      const key = cacheKey(src.key, src.deps);
      // Nicht einzeln: n mit den nächsten noch fehlenden Personen der Reihenfolge in einer Anfrage.
      const batch = dataCache.has(key) ? [n] : batchFrom(queue, n, (o) => dataCache.has(cacheKey('member', [o])), MEMBER_BATCH);
      await prefetch(src.key, src.deps, () => loadMemberBatch(n, batch));
      if (!dataCache.has(key)) return;
      const other = dataCache.get<MemberDetail>(key);
      const near = n === prev || n === next;
      if (near) setPrefetched((t) => t + 1);
      // Bilder neben den Daten her: Die Kette wartet nur auf die der direkten Nachbarn (ihre Vorschau beim Wischen).
      const images = personImages.add(
        `${other.photo_url ?? ''}|${other.rank_badge_url ?? ''}`,
        () => Promise.all([preloadAvatar(other.photo_url), preloadBadge(other.rank_badge_url)]),
        near,
      );
      if (near) await images;
    },
    data,
    true,
  );
  const here = `verwaltung/${base}/${id}`;
  const sheet = MEMBER_SHEETS.find((s) => s === page) ?? null;
  // Fenster zu (auch mit der Zurück-Taste des Browsers): Ein später über einen Link geöffnetes ist nicht von hier.
  useEffect(() => {
    if (!sheet) sheetOpenedHere = false;
  }, [sheet]);
  // Aus „Beförderungen“ (Link, nicht hier geöffnet): im Dienstgrad-Fenster den nächsten Dienstgrad vorschlagen.
  const rankFocus = sheet === 'dienstgrad' && !sheetOpenedHere;
  const openSheet = (s: MemberSheet) => {
    sheetOpenedHere = true;
    navigate(`${here}/${s}`);
  };
  const closeSheet = useCallback(() => {
    if (sheetOpenedHere) {
      sheetOpenedHere = false;
      window.history.back();
    } else {
      redirectTo(here);
    }
  }, [here]);
  // Konto und Rolle aufgeklappt, wenn ein älterer Link auf die Unterseite zeigt; hinscrollen erst, wenn es offen ist.
  const [accountOpen, setAccountOpen] = useState(false);
  const [accountScroll, setAccountScroll] = useState(0);
  useEffect(() => {
    if (page === 'konto' && data) {
      setAccountOpen(true);
      setAccountScroll((n) => n + 1);
    }
  }, [page, data !== null]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    if (accountScroll > 0) document.getElementById('member-account')?.scrollIntoView({ block: 'start' });
  }, [accountScroll]);

  async function run(action: () => Promise<unknown>, msg: string) {
    setBusy(true);
    try {
      await action();
      onToast(msg);
      reload();
    } catch (e) {
      onToast((e as Error).message);
    } finally {
      setBusy(false);
    }
  }

  // Rahmen der Seite mit Wischen, Nachbarn, Navigation und Namen; steht auch, solange die Daten laden (Name aus der
  // Liste). Die Überschrift bleibt dabei dasselbe Element: Beginnt eine Geste darauf, bevor die Daten da sind, liefe sie
  // sonst ins Leere (der Browser schickt die weiteren Touch-Ereignisse an das entfernte Element).
  const frame = (former: boolean, heading: ReactNode, body: ReactNode) => (
    <div className="member-detail" ref={root}>
      <div className={`member-track${swipe.peeking ? ' peeking' : ''}`} ref={track}>
        {swipe.peeking && prev !== null && (
          <MemberPeek
            id={prev}
            name={nameOf(prev)}
            former={base === 'ehemalige'}
            side="prev"
            position={index === 0 ? order.length : index}
            total={order.length}
          />
        )}
        {swipe.peeking && next !== null && (
          <MemberPeek
            id={next}
            name={nameOf(next)}
            former={base === 'ehemalige'}
            side="next"
            position={index + 2 > order.length ? 1 : index + 2}
            total={order.length}
          />
        )}
        <div className="member-nav">
          {former ? (
            <button className="btn btn-link back" onClick={() => goBack('verwaltung/ehemalige')}>
              ‹ {t('Ehemalige')}
            </button>
          ) : (
            <button className="btn btn-link back" onClick={() => goBack('verwaltung/mitglieder')}>
              ‹ {t('Alle Mitglieder')}
            </button>
          )}
          {index >= 0 && order.length > 1 && (
            <span className="member-step">
              <button
                className="btn btn-link"
                disabled={prev === null}
                onClick={() => swipe.slide(-1)}
                aria-label={t('Vorheriges Mitglied')}
              >
                ‹
              </button>
              <span className="muted small">
                {index + 1} / {order.length}
              </span>
              <button className="btn btn-link" disabled={next === null} onClick={() => swipe.slide(1)} aria-label={t('Nächstes Mitglied')}>
                ›
              </button>
            </span>
          )}
        </div>
        {heading}
        {body}
      </div>
    </div>
  );

  if (loading && !data) {
    // Steht die Person in einer Liste im Speicher, ihr Kopf schon aus der Liste; der Rest der Seite kommt mit den Daten.
    const preview = previewFromLists(id, base === 'ehemalige');
    return frame(
      base === 'ehemalige',
      <h2 className="member-name member-name-centered with-rank">{preview ? preview.name : <PersonName name={nameOf(id)} />}</h2>,
      preview ? (
        <>
          <MemberPreviewHead p={preview} onOpen={openSheet} />
          <div role="status" data-loading="">
            <span className="visually-hidden">{t('Lädt …')}</span>
          </div>
        </>
      ) : (
        <PersonSkeleton />
      ),
    );
  }
  if (error) return frame(base === 'ehemalige', null, <ErrorBox message={error} onRetry={reload} />);
  if (target !== base) return null;
  const m = data!;

  const self = m.id === config?.user?.id;
  const rankOn = rankEditable(m);
  const titlesOn = !!m.titles && (m.member || m.titles.length > 0);
  // Kompanien (Issue #280): kommen nur mit Bereich und view_company_members mit; ändern mit manage_companies.
  const companiesOn = !!m.companies && (m.member || m.companies.length > 0);
  // Ämter (Issue #112): Konten in Amtszeiten sieht, wer Ämter pflegt, sonst nur bei öffentlicher Mitgliederliste.
  const officesOn = !!config?.features.offices && (!!config.features.directory || can('manage_offices'));
  const birthdayOn = m.birthday !== undefined && (m.member || m.birthday !== null || canSetBirthdays());
  // Der Geburtstag steht bei den persönlichen Angaben, soweit es sie gibt (view_personal), sonst bei Eintritt und Austritt.
  const birthdayPersonal = birthdayOn && !!m.personal;
  // Eintritt aktiver Mitglieder (ohne view_accounts nur, soweit die Person ihn zeigt; ändern mit create_users); Ehemalige haben ihren Eintritt bei den Angaben zum Ausscheiden, Gäste keinen.
  const joinOn = m.join_year !== undefined && !m.former && m.level !== 'guest';
  // Als ehemalig eintragen bzw. die Angaben ändern; m.former fehlt bei älteren Servern (dann nicht).
  const formerEditable = can('manage_former') && !self && m.former !== undefined && (m.former !== null || m.level !== 'guest');
  const avatar = !!m.photo_url || !!m.photo_editable;
  // Anwesenheit (manage_attendance): Gäste stehen in keiner Liste, bei ihnen nur mit älteren Einträgen.
  const attendanceOn = !!m.attendance && (m.level !== 'guest' || m.attendance.entries.length > 0);
  const rankBadge = m.rank_title ? (
    <>
      <RankBadge url={m.rank_badge_url} title={rankName(m.rank_id, m.rank_title)} size="large" />
      <span>{rankName(m.rank_id, m.rank_title)}</span>
    </>
  ) : (
    <>
      <span className="rank-badge-none" aria-hidden="true">
        +
      </span>
      <span>{t('Kein {rank}', { rank: brand.labels.rank })}</span>
    </>
  );
  const formerPanel = (editing: boolean) => (
    <FormerPanel
      id={m.id}
      name={m.name}
      former={m.former ?? null}
      joinedOn={m.join_year ? (m.join_year.date ?? String(m.join_year.year)) : null}
      openCents={m.open_cents}
      editing={editing}
      onChanged={reload}
      onCancel={editing ? closeSheet : undefined}
      onToast={onToast}
    />
  );

  return frame(
    !!m.former,
    <h2 className={`member-name member-name-centered${m.rank_title || rankOn || avatar ? ' with-rank' : ''}`}>{m.name}</h2>,
    <>
      {(m.rank_title || rankOn || avatar) && (
        <div className="member-rank-line">
          {/* Abzeichen mit dem Dienstgrad darunter (Antippen: befördern oder degradieren), rechts daneben das Foto
              (Antippen: vergrößern, ersetzen oder entfernen) */}
          {rankOn ? (
            <button type="button" className="member-rank-badge member-rank-open" onClick={() => openSheet('dienstgrad')}>
              {rankBadge}
            </button>
          ) : (
            m.rank_title && <span className="member-rank-badge">{rankBadge}</span>
          )}
          {avatar && (
            <ZoomableAvatar
              url={m.photo_url}
              name={m.name}
              edit={m.photo_editable ? { id: m.id, onChanged: reload, onToast } : undefined}
            />
          )}
        </div>
      )}
      {roleLine(m) && <p className="muted small member-level">{roleLine(m)}</p>}

      {/* Am Computer zwei Spalten (styles.css „Breite Ansicht“): links Kacheln, Titel, Kompanien und Daten, rechts
          Anwesenheit, Ämter, persönliche Angaben und Konto. Auf dem Handy untereinander (display: contents). */}
      <div className="member-columns">
        <div className="member-col">
          {(seePoints() || seePenalties()) && (
            <div className="stats member-stats">
              {seePoints() && (
                <StatCard
                  label={sec.points}
                  value={(m.points ?? 0).toLocaleString(localeTag())}
                  tone="good"
                  onClick={() => openSheet('punkte')}
                />
              )}
              {seePenalties() && (
                <StatCard
                  label={t('Offen')}
                  value={formatEuro(m.open_cents ?? 0)}
                  tone={(m.open_cents ?? 0) > 0 ? 'warn' : 'good'}
                  onClick={() => openSheet('strafen')}
                />
              )}
            </div>
          )}

          {titlesOn && (
            <button type="button" className="card member-tile member-titles-tile" onClick={() => openSheet('titel')}>
              <span className="member-tile-label">{sec.titles}</span>
              <span className="member-tile-value">
                {(m.titles ?? []).length > 0 ? <TitleBadges titles={m.titles} /> : <span className="muted">{t('Keine')}</span>}
              </span>
              <span className="chevron" aria-hidden="true">
                ›
              </span>
            </button>
          )}

          {companiesOn && (
            <button type="button" className="card member-tile member-companies-tile" onClick={() => openSheet('kompanien')}>
              <span className="member-tile-label">{sec.companies}</span>
              <span className="member-tile-value">
                {(m.companies ?? []).length > 0 ? (
                  (m.companies ?? []).map((c) => c.short_name || c.name).join(', ')
                ) : (
                  <span className="muted">{t('Keine')}</span>
                )}
              </span>
              <span className="chevron" aria-hidden="true">
                ›
              </span>
            </button>
          )}

          {((birthdayOn && !birthdayPersonal) || joinOn || !!m.former || formerEditable) && (
            <ul className="card member-dates">
              {birthdayOn && !birthdayPersonal && (
                <DateRow label={t('Geburtstag')} onOpen={() => openSheet('geburtstag')}>
                  {m.birthday ? formatBirthday(m.birthday) : null}
                </DateRow>
              )}
              {joinOn && (
                <DateRow label={t('Eintritt')} onOpen={can('create_users') ? () => openSheet('eintritt') : undefined}>
                  {m.join_year ? joinText(m.join_year) : null}
                </DateRow>
              )}
              {m.former && (
                <DateRow label={t('Eintritt')} onOpen={formerEditable ? () => openSheet('austritt') : undefined}>
                  {[m.former.founder && t('Gründungsmitglied'), m.former.joined_on && formatYearOrDate(m.former.joined_on)]
                    .filter(Boolean)
                    .join(' · ') || null}
                </DateRow>
              )}
              {(m.former || formerEditable) && (
                <DateRow label={t('Austritt')} onOpen={formerEditable ? () => openSheet('austritt') : undefined}>
                  {m.former
                    ? `${REASON_OPTIONS[m.former.reason]}${m.former.left_on ? ` ${formatYearOrDate(m.former.left_on)}` : ''}`
                    : null}
                </DateRow>
              )}
            </ul>
          )}
        </div>
        <div className="member-col">
          {attendanceOn && m.attendance && (
            <MemberAttendance
              key={m.id}
              data={m.attendance}
              open={sheet === 'anwesenheit'}
              onOpen={() => openSheet('anwesenheit')}
              onClose={closeSheet}
            />
          )}

          {officesOn && (
            <section className="member-offices">
              <h3 className="section-title">{sec.offices}</h3>
              <PersonOffices
                userId={m.id}
                empty={t('Keine {offices} eingetragen.', { offices: sec.offices })}
                to={(other) => `verwaltung/mitglied/${other}`}
                // Eintritt wie in den Angaben oben: ohne view_accounts nur, soweit die Person ihn zeigt (prüft der Server)
                joined={m.former ? m.former.joined_on : joinOn && m.join_year ? (m.join_year.date ?? String(m.join_year.year)) : null}
              />
            </section>
          )}

          {/* Ausrüstung aus dem Inventar (Issue #575), nur lesen; ausgeben und zurücknehmen im Inventar */}
          {config?.features.inventory && can('view_inventory') && <MemberEquipment key={m.id} userId={m.id} />}

          {m.personal && (
            <PersonalPanel
              id={m.id}
              personal={m.personal}
              self={self}
              birthday={
                birthdayPersonal
                  ? { text: m.birthday ? formatBirthday(m.birthday) : null, onOpen: () => openSheet('geburtstag') }
                  : undefined
              }
              onChanged={reload}
              onToast={onToast}
            />
          )}

          <FoldSection
            id="member-account"
            className="member-account"
            title={t('Konto und Rolle')}
            open={accountOpen}
            onToggle={() => setAccountOpen((o) => !o)}
          >
            {/* Ehemalige: Rolle, Rechte und Passwort erst nach „Wieder aufnehmen“ */}
            {!m.former && (
              <RoleControl id={m.id} level={m.level} extra={m.extra_roles ?? []} member={m.member} onChanged={reload} onToast={onToast} />
            )}
            {m.rights && (
              <MemberRightsPanel
                key={`${roleLabels(m)}:${JSON.stringify(m.rights)}`}
                id={m.id}
                name={m.name}
                roles={roleLabels(m)}
                plural={(m.extra_roles ?? []).length > 0}
                rights={m.rights}
                onChanged={reload}
                onToast={onToast}
              />
            )}
            {/* Aufnahme mit „Anwärter seit“ und Stand der Voraussetzung; ältere Server ohne admission: nur der Knopf */}
            {m.admission !== undefined
              ? m.admission && (
                  <MemberAdmission key={JSON.stringify(m.admission)} admission={m.admission} onChanged={reload} onToast={onToast} />
                )
              : roleInfo(m.level)?.promotable &&
                can('create_users') && (
                  <button
                    className="btn btn-block promote-candidate"
                    disabled={busy}
                    onClick={async () =>
                      (await confirmAsk(t('{name} als {role} aufnehmen?', { name: m.name, role: levelLabel('member') }))) &&
                      run(() => api.promote(m.id), t('{name} ist jetzt {role}', { name: m.name, role: levelLabel('member') }))
                    }
                  >
                    {t('Als {role} aufnehmen', { role: levelLabel('member') })}
                  </button>
                )}
            {/* Vorschau mit den Rechten dieser Person (alle Rollen zusammen); nur Admins, nicht für Admins selbst. */}
            {config?.user?.level === 'admin' && !self && m.level !== 'admin' && (
              <button type="button" className="btn btn-secondary btn-block member-preview-start" onClick={() => startPersonPreview(m.id)}>
                {t('App als {name} ansehen', { name: m.name })}
              </button>
            )}
            {!m.former && <ResetPassword id={m.id} name={m.name} level={m.level} noAccess={!!m.no_access} onToast={onToast} />}
            {m.second_factor && m.id !== config?.user?.id && <ResetSecondFactor id={m.id} name={m.name} onToast={onToast} />}
            {/* Gäste gehören nicht zur Kompanie. */}
            {formerEditable && formerPanel(false)}
            {/* Das eigene Konto ohne Löschen; E-Mail auch unter Meins → Konto. */}
            {can('view_accounts') && (
              <AccountPanel
                id={m.id}
                level={m.level}
                former={!!m.former}
                self={self}
                readOnly={!can('create_users')}
                onChanged={reload}
                onToast={onToast}
              />
            )}
          </FoldSection>
        </div>
      </div>

      {sheet === 'punkte' && seePoints() && (
        <Sheet title={sec.points} onClose={closeSheet} routed>
          {m.member && canPoints() && <GivePoints preselect={[m.id]} fixed onToast={onToast} onDone={reload} />}
          <h3 className="section-title">{t('Einträge')}</h3>
          <PointEntries entries={m.point_list} busy={busy} run={run} editable={canPoints()} />
        </Sheet>
      )}

      {sheet === 'strafen' && seePenalties() && (
        <Sheet title={sec.penalties} onClose={closeSheet} routed>
          {m.member && canPenalties() && <GivePenalty preselect={[m.id]} fixed onToast={onToast} onDone={reload} />}
          <h3 className="section-title">{t('Einträge')}</h3>
          <PenaltyEntries entries={m.penalties} busy={busy} run={run} editable={canPenalties()} />
        </Sheet>
      )}

      {sheet === 'dienstgrad' && rankOn && m.rank && (
        <Sheet title={brand.labels.rank} onClose={closeSheet} routed>
          <MemberRank
            id={m.id}
            member={m.member}
            status={m.rank}
            history={m.rank_history ?? []}
            onChanged={reload}
            onToast={onToast}
            focus={rankFocus}
            readOnly={!canRanks()}
          />
        </Sheet>
      )}

      {sheet === 'titel' && titlesOn && m.titles && (
        <Sheet title={sec.titles} onClose={closeSheet} routed>
          <MemberTitles
            key={`${m.id}:${m.titles.map((t) => t.id).join(',')}`}
            id={m.id}
            member={m.member}
            titles={m.titles}
            onChanged={reload}
            onToast={onToast}
            readOnly={!can('manage_titles')}
          />
        </Sheet>
      )}

      {sheet === 'kompanien' && companiesOn && m.companies && (
        <Sheet title={sec.companies} onClose={closeSheet} routed>
          <MemberCompanies
            key={`${m.id}:${m.companies.map((c) => c.id).join(',')}`}
            id={m.id}
            member={m.member}
            companies={m.companies}
            onChanged={reload}
            onToast={onToast}
            readOnly={!can('manage_companies')}
          />
        </Sheet>
      )}
      {sheet === 'geburtstag' && birthdayOn && m.birthday !== undefined && (
        <Sheet title={t('Geburtstag')} onClose={closeSheet} routed>
          <MemberBirthday key={JSON.stringify(m.birthday)} id={m.id} birthday={m.birthday} onChanged={reload} onToast={onToast} />
        </Sheet>
      )}

      {sheet === 'eintritt' && joinOn && can('create_users') && m.join_year !== undefined && (
        <Sheet title={t('Eintritt')} onClose={closeSheet} routed>
          <MemberJoinYear key={JSON.stringify(m.join_year)} id={m.id} joinYear={m.join_year} onChanged={reload} onToast={onToast} />
        </Sheet>
      )}

      {sheet === 'austritt' && formerEditable && (
        <Sheet title={t('Austritt')} onClose={closeSheet} routed>
          {formerPanel(true)}
        </Sheet>
      )}
    </>,
  );
}

type Run = (action: () => Promise<unknown>, msg: string) => Promise<void>;

/** Punkte einer Person mit „Stornieren“. */
/** Punkte einer Person; „Stornieren“ nur mit dem Schreibrecht (editable). */
function PointEntries({ entries, busy, run, editable }: { entries: PointEntry[]; busy: boolean; run: Run; editable: boolean }) {
  if (entries.length === 0) return <Empty>{t('Keine Einträge.')}</Empty>;
  return (
    <ul className="card-list">
      {entries.map((p) => (
        <li key={p.id} className="card row">
          <div className="row-main">
            <div className="row-title">{p.reason}</div>
            <div className="row-sub">
              {formatDate(p.date)}
              {p.created_by_name && ` · ${t('von {name}', { name: p.created_by_name })}`}
            </div>
            {editable && (
              <div className="row-actions">
                <button
                  className="btn btn-small btn-danger"
                  disabled={busy}
                  onClick={async () =>
                    (await confirmAsk(
                      t('Eintrag „{reason}“ ({value}) wirklich stornieren?', { reason: p.reason, value: formatPoints(p.points) }),
                    )) && run(() => api.deletePoints(p.id), t('Storniert'))
                  }
                >
                  {t('Stornieren')}
                </button>
              </div>
            )}
          </div>
          <div className={`row-value ${p.points < 0 ? 'neg' : 'pos'}`}>{formatPoints(p.points)}</div>
        </li>
      ))}
    </ul>
  );
}

/** Strafen einer Person mit „Bezahlt“ bzw. „Doch offen“ und „Stornieren“. */
function PenaltyEntries({ entries, busy, run, editable }: { entries: Penalty[]; busy: boolean; run: Run; editable: boolean }) {
  if (entries.length === 0) return <Empty>{t('Keine Einträge.')}</Empty>;
  return (
    <ul className="card-list">
      {entries.map((p) => (
        <PenaltyRow
          key={p.id}
          p={p}
          actions={
            editable && (
              <>
                {p.status === 'open' ? (
                  <button
                    className="btn btn-small"
                    disabled={busy}
                    onClick={() => run(() => api.setPenaltyStatus(p.id, 'paid'), t('Als bezahlt markiert'))}
                  >
                    {t('Bezahlt')}
                  </button>
                ) : (
                  <button
                    className="btn btn-small btn-secondary"
                    disabled={busy}
                    onClick={() => run(() => api.setPenaltyStatus(p.id, 'open'), t('Wieder auf offen gesetzt'))}
                  >
                    {t('Doch offen')}
                  </button>
                )}
                <button
                  className="btn btn-small btn-danger"
                  disabled={busy}
                  onClick={async () =>
                    (await confirmAsk(
                      t('Eintrag „{reason}“ ({value}) wirklich stornieren?', { reason: p.reason, value: formatEuro(p.amount_cents) }),
                    )) && run(() => api.deletePenalty(p.id), t('Storniert'))
                  }
                >
                  {t('Stornieren')}
                </button>
              </>
            )
          }
        />
      ))}
    </ul>
  );
}

/**
 * Wer Rollen vergeben darf, legt hier die Grundrolle und die Zusatzrollen fest (Issue #66): genau eine Grundrolle,
 * dazu beliebig viele eigene Rollen zum Ankreuzen; die Rechte sind die aller Rollen zusammen. Zusatzrollen gibt es nur
 * zu einer Grundrolle mit „Gehört zur Kompanie“ und nicht für Admins.
 */
function RoleControl({
  id,
  level,
  extra,
  member,
  onChanged,
  onToast,
}: {
  id: number;
  level: Level;
  extra: Level[];
  member: boolean;
  onChanged: () => void;
  onToast: (msg: string) => void;
}) {
  const [busy, setBusy] = useState(false);
  // Angekreuzte Zusatzrollen gleich zeigen, nicht erst nach dem Neuladen; bei einem Fehler wieder der Stand des Servers.
  const [checked, setChecked] = useState<Level[]>(extra);
  const saved = extra.join(',');
  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(() => setChecked(extra), [saved]);
  // Admins ernennen geht nur in der eigenständigen Version; bei WordPress im WP-Backend.
  const adminsHere = config?.variant === 'standalone';
  const readOnly = (
    <>
      <p className="muted small member-level">
        {extra.length > 0 ? t('Grundrolle: {role}', { role: levelLabel(level) }) : t('Rolle: {role}', { role: levelLabel(level) })}
        {level === 'admin' && !adminsHere && ` ${t('(wird im WordPress-Backend verwaltet)')}`}
      </p>
      {extra.length > 0 && (
        <p className="muted small member-level">{t('Zusatzrollen: {roles}', { roles: extra.map(levelLabel).join(', ') })}</p>
      )}
    </>
  );
  // Ohne das Recht steht die Rolle nirgends auf der Seite (Issue #349); wer Konten nur sieht, sieht sie ohne Ändern.
  if (!can('view_accounts')) return null;
  if (!can('promote_users') || (level === 'admin' && !adminsHere) || id === config?.user?.id) {
    return readOnly;
  }
  async function save(action: () => Promise<unknown>, msg: string) {
    setBusy(true);
    try {
      await action();
      onToast(msg);
      onChanged();
    } catch (e) {
      setChecked(extra);
      onToast((e as Error).message);
    } finally {
      setBusy(false);
    }
  }
  async function change(next: Level) {
    if (next === level) return;
    if (
      next === 'admin' &&
      !(await confirmAsk(t('Wirklich zum {role} machen? Admins dürfen alles, auch Einstellungen ändern.', { role: levelLabel('admin') })))
    ) {
      return;
    }
    void save(() => api.setRole(id, next), t('Grundrolle geändert: {role}', { role: levelLabel(next) }));
  }
  function toggle(key: Level, on: boolean) {
    // In der Reihenfolge der Rollen speichern, wie der Server sie zurückgibt.
    const next = (config?.roles ?? []).map((r) => r.key).filter((k) => (k === key ? on : checked.includes(k)));
    setChecked(next);
    void save(
      () => api.setExtraRoles(id, next),
      on ? t('Zusatzrolle vergeben: {role}', { role: levelLabel(key) }) : t('Zusatzrolle entfernt: {role}', { role: levelLabel(key) }),
    );
  }
  // Rollen der Installation (Einstellungen → Rollen); Admin nur, wo Admins in der App ernannt werden.
  const levels: Level[] = (config?.roles ?? []).map((r) => r.key).filter((k) => k !== 'admin' || adminsHere);
  // Zusatzrollen: nur eigene Rollen, nicht die Grundrolle selbst.
  const extras = (config?.roles ?? []).filter((r) => r.extra && r.key !== level);
  return (
    <>
      <label className="field role-control">
        <span className="field-label">{t('Grundrolle')}</span>
        <select value={level} disabled={busy} onChange={(e) => change(e.target.value)}>
          {!levels.includes(level) && (
            <option value={level} disabled>
              {t('Unbekannte Rolle – bitte wählen')}
            </option>
          )}
          {levels.map((l) => (
            <option key={l} value={l}>
              {levelLabel(l)}
            </option>
          ))}
        </select>
      </label>
      {member && level !== 'admin' && extras.length > 0 && (
        <fieldset className="field role-control extra-roles">
          <legend className="field-label">{t('Zusatzrollen')}</legend>
          <p className="muted small">{t('Die Person hat die Rechte aller ihrer Rollen zusammen.')}</p>
          {extras.map((r) => (
            <label key={r.key} className="toggle">
              <input type="checkbox" checked={checked.includes(r.key)} disabled={busy} onChange={(e) => toggle(r.key, e.target.checked)} />
              {r.label}
            </label>
          ))}
        </fieldset>
      )}
      {!member && extra.length === 0 && level !== 'admin' && level !== 'guest' && (
        <p className="muted small">{t('Zusatzrollen gibt es nur zu einer Grundrolle, die zur Kompanie gehört.')}</p>
      )}
    </>
  );
}

/**
 * Admins erzeugen ein neues Startpasswort, z. B. wenn jemand sein Passwort vergessen hat. Bei einem Mitglied ohne Zugang
 * heißt das „Zugang einrichten“: Danach hat es Benutzername und Startpasswort.
 */
function ResetPassword({
  id,
  name,
  level,
  noAccess,
  onToast,
}: {
  id: number;
  name: string;
  level: Level;
  noAccess: boolean;
  onToast: (msg: string) => void;
}) {
  const [password, setPassword] = useState<string | null>(null);
  const [created, setCreated] = useState<CreatedUser | null>(null);
  const [busy, setBusy] = useState(false);
  if (!can('create_users') || id === config?.user?.id || level === 'guest') return null;
  async function reset() {
    if (
      !(await confirmAsk(
        noAccess
          ? t('Zugang für {name} einrichten? Die App erzeugt ein Startpasswort, das du der Person weitergibst.', { name })
          : t('Neues Startpasswort für {name} erzeugen? Das bisherige Passwort gilt danach nicht mehr, alle Geräte werden abgemeldet.', {
              name,
            }),
      ))
    ) {
      return;
    }
    setBusy(true);
    try {
      const res = await api.resetPassword(id);
      if (noAccess) {
        setCreated({ id, name, username: res.username ?? '', email: '', level, password: res.password });
      } else {
        setPassword(res.password);
      }
    } catch (e) {
      onToast((e as Error).message);
    } finally {
      setBusy(false);
    }
  }
  if (created) return <Credentials people={[created]} />;
  if (noAccess) {
    return (
      <div className="no-access-panel">
        <p className="muted small">
          {rich(
            t(
              '{name} hat noch keinen Zugang. Stellt die Person eine Anfrage, kannst du sie unter {requests} mit diesem Mitglied verbinden.',
              {
                name,
              },
            ),
            { requests: <strong>{t('Anfragen')}</strong> },
          )}
        </p>
        <button className="btn btn-secondary btn-block set-up-access" disabled={busy} onClick={reset}>
          {busy ? t('Richtet ein …') : t('Zugang einrichten')}
        </button>
      </div>
    );
  }
  if (password) {
    return (
      <div className="card created">
        <p className="muted small">
          {rich(t('Neues Startpasswort – wird {only} angezeigt. Bitte persönlich weitergeben.'), {
            only: <strong>{t('nur jetzt')}</strong>,
          })}
        </p>
        <p className="credentials-password" data-testid="reset-password">
          {password}
        </p>
        <p className="small">
          {rich(t('App noch nicht installiert? Anleitung: {url}'), { url: <span className="credentials-url">{installUrl()}</span> })}
        </p>
      </div>
    );
  }
  return (
    <button className="btn btn-link small reset-password" disabled={busy} onClick={reset}>
      {t('Passwort vergessen? Neues Startpasswort erzeugen')}
    </button>
  );
}

/** Zweiten Faktor einer anderen Person zurücksetzen, z. B. nach dem Verlust des Handys (nur Admins). */
function ResetSecondFactor({ id, name, onToast }: { id: number; name: string; onToast: (msg: string) => void }) {
  const [state, setState] = useState<'idle' | 'busy' | 'done'>('idle');
  if (state === 'done') return null;
  async function reset() {
    const question = t('Zweiten Faktor von {name} zurücksetzen? Danach reicht zum Anmelden wieder das Passwort.', { name });
    if (!(await confirmAsk(question, { okLabel: t('Zurücksetzen') }))) return;
    setState('busy');
    try {
      await api.resetSecondFactor(id);
      setState('done');
      onToast(t('Zweiter Faktor zurückgesetzt'));
    } catch (e) {
      setState('idle');
      onToast((e as Error).message);
    }
  }
  return (
    <button className="btn btn-link small" disabled={state === 'busy'} onClick={reset}>
      {t('Handy verloren? Zweiten Faktor zurücksetzen')}
    </button>
  );
}

/* ------------------------------------------------------------------ */

function NewMember() {
  const [name, setName] = useState(emptyName());
  const [level, setLevel] = useState<Level>('member');
  const [extraRoles, setExtraRoles] = useState<Level[]>([]);
  // Übernahme bestehender Mitglieder: Anfangspunkte (mit Punkte verwalten) und Dienstgrad (mit Dienstgrade verwalten).
  const [initialPoints, setInitialPoints] = useState('');
  const [initialDate, setInitialDate] = useState(todayYmd());
  const [rankId, setRankId] = useState('');
  const ranks = useAsync(() => (canRanks() ? api.ranks() : Promise.resolve([])), [], 'new-member-ranks');
  const extras = level === 'member';
  const pointsNum = Number(initialPoints || 0);
  const rankOptions = (ranks.data ?? []).filter((r) => !ranksUsePoints() || r.min_points === null || r.min_points <= pointsNum);
  const [username, setUsername] = useState('');
  const [email, setEmail] = useState('');
  const [phone, setPhone] = useState('');
  const [address, setAddress] = useState(EMPTY_ADDRESS);
  const [birthday, setBirthday] = useState(emptyBirthday());
  const [photo, setPhoto] = useState<PreparedPhoto | null>(null);
  // Ohne Zugang: z. B. für Chroniken und Ämter, wenn die Person sich (noch) nicht anmeldet.
  const [noAccess, setNoAccess] = useState(false);
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [created, setCreated] = useState<CreatedUser | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setFormError(null);
    if (!name.first_name.trim()) return setFormError(t('Bitte einen Vornamen angeben.'));
    const bday = canEnterBirthdays() ? readBirthday(birthday) : null;
    if (typeof bday === 'string') return setFormError(bday);
    if (!(await confirmNewAdmin(level))) return;
    setBusy(true);
    try {
      setCreated(
        await api.createUser({
          ...trimName(name),
          ...(username.trim() && !noAccess ? { username: username.trim() } : {}),
          ...(normalizeEmail(email) ? { email: normalizeEmail(email) } : {}),
          ...(normalizePhone(phone) ? { phone: normalizePhone(phone) } : {}),
          ...(addressInput(address) ? { address: addressInput(address) } : {}),
          level,
          ...(validExtraRoles(level, extraRoles).length > 0 ? { extra_roles: validExtraRoles(level, extraRoles) } : {}),
          ...(extras && canPoints() && pointsNum > 0 ? { initial_points: pointsNum, initial_points_date: initialDate } : {}),
          ...(extras && canRanks() && rankOptions.some((r) => String(r.id) === rankId) ? { rank_id: Number(rankId) } : {}),
          ...(bday ? { birthday: birthdayString(bday) } : {}),
          ...(photo ? { photo: photo.file } : {}),
          ...(noAccess ? { no_access: true } : {}),
        }),
      );
    } catch (err) {
      setFormError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  if (created) {
    return (
      <div>
        <h2 className="member-name no-print">{t('{name} ist angelegt', { name: created.name })}</h2>
        {created.no_access ? (
          <div className="card created no-access-created">
            {created.warning && (
              <p className="form-error" role="alert">
                {created.warning}
              </p>
            )}
            <p>
              {t(
                'Ohne Zugang: {name} meldet sich noch nicht an, steht aber wie jedes Mitglied in der Mitgliederliste und lässt sich z. B. bei {offices} auswählen.',
                { name: created.name, offices: sec.offices },
              )}
            </p>
            <p className="muted small">
              {rich(
                t(
                  'Einen Zugang bekommt {name} später beim Mitglied mit {setUp} oder beim Freigeben einer Anfrage unter {requests} mit {link}.',
                  { name: created.name },
                ),
                {
                  setUp: <strong>{t('Zugang einrichten')}</strong>,
                  requests: <strong>{t('Anfragen')}</strong>,
                  link: <strong>{t('Mit diesem Mitglied verbinden')}</strong>,
                },
              )}
            </p>
            <button className="btn btn-block" onClick={() => goBack('verwaltung/mitglieder')}>
              ‹ {t('Zur Mitgliederliste')}
            </button>
          </div>
        ) : (
          <Credentials people={[created]} onDone={() => navigate('verwaltung/mitglieder')} />
        )}
        <button
          className="btn btn-secondary btn-block no-print"
          onClick={() => {
            setCreated(null);
            setName(emptyName());
            setUsername('');
            setEmail('');
            setPhone('');
            setAddress(EMPTY_ADDRESS);
            setInitialPoints('');
            setRankId('');
            setBirthday(emptyBirthday());
            setPhoto(null);
            setNoAccess(false);
          }}
        >
          {t('Weiteres Mitglied')}
        </button>
      </div>
    );
  }
  // Erst mit den Dienstgraden zeigen: Sonst taucht das Feld dafür später auf und schiebt den Rest des Formulars nach unten.
  if (canRanks() && ranks.loading && !ranks.data) return <Loading shape="form" />;

  return (
    <form className="form" onSubmit={submit}>
      <button type="button" className="btn btn-link back" onClick={() => goBack('verwaltung/mitglieder')}>
        ‹ {t('Alle Mitglieder')}
      </button>
      <button type="button" className="btn btn-secondary btn-block bulk-link" onClick={() => navigate('verwaltung/neu-mehrere')}>
        {t('Mehrere auf einmal anlegen')}
      </button>
      <button type="button" className="btn btn-secondary btn-block bulk-link" onClick={() => navigate('verwaltung/import')}>
        {t('Aus Datei importieren (Excel oder CSV)')}
      </button>
      <NameFields value={name} onChange={setName} />
      <label className="toggle no-access-toggle">
        <input type="checkbox" checked={noAccess} onChange={(e) => setNoAccess(e.target.checked)} />
        {t('Ohne Zugang (meldet sich noch nicht an)')}
      </label>
      {!noAccess && (
        <label className="field">
          <span>{t('Benutzername (optional)')}</span>
          <input
            type="text"
            autoComplete="off"
            autoCapitalize="none"
            placeholder={t('wird sonst aus dem Namen gebildet')}
            value={username}
            onChange={(e) => setUsername(e.target.value)}
          />
        </label>
      )}
      <EmailField value={email} onChange={setEmail} />
      <PhoneField value={phone} onChange={setPhone} />
      <AddressFields value={address} onChange={setAddress} />
      <NewAccountRole label={t('Rolle')} value={level} onChange={setLevel} />
      <NewAccountExtraRoles base={level} value={validExtraRoles(level, extraRoles)} onChange={setExtraRoles} />
      {extras && canPoints() && (
        <>
          <label className="field">
            <span>
              <Caps text={sec.points} /> {t('(Anfangsbestand, optional)')}
            </span>
            <input type="number" inputMode="numeric" min={0} value={initialPoints} onChange={(e) => setInitialPoints(e.target.value)} />
          </label>
          <label className="field">
            <span>{t('Stand vom')}</span>
            <input type="date" value={initialDate} onChange={(e) => setInitialDate(e.target.value)} />
          </label>
        </>
      )}
      {extras && canRanks() && (ranks.data ?? []).length > 0 && (
        <label className="field">
          <span>
            <Caps text={brand.labels.rank} /> {t('(optional)')}
          </span>
          <select value={rankOptions.some((r) => String(r.id) === rankId) ? rankId : ''} onChange={(e) => setRankId(e.target.value)}>
            <option value="">{t('Kein {rank}', { rank: brand.labels.rank })}</option>
            {rankOptions.map((r) => (
              <option key={r.id} value={r.id}>
                {rankName(r.id, r.title)}
              </option>
            ))}
          </select>
        </label>
      )}
      {extras && (canPoints() || canRanks()) && (
        <p className="muted small">
          {t('Für die Übernahme bestehender Mitglieder: aktuellen Stand an {points} und {rank} eintragen.', {
            points: sec.points,
            rank: brand.labels.rank,
          })}
        </p>
      )}
      {canEnterBirthdays() && (
        <fieldset className="fieldset new-member-birthday">
          <legend>{t('Geburtstag (optional)')}</legend>
          <BirthdayFields value={birthday} onChange={setBirthday} />
        </fieldset>
      )}
      <fieldset className="fieldset new-member-photo">
        <legend>{t('Foto (optional)')}</legend>
        <PhotoPicker name={`${name.first_name} ${name.last_name}`.trim()} value={photo} onChange={setPhoto} onError={setFormError} />
      </fieldset>
      <p className="muted small">
        {noAccess ? t('Ohne Zugang gibt es kein Startpasswort.') : t('Das neue Konto bekommt ein zufälliges Startpasswort.')}
        {!can('promote_users') && ` ${t('Andere Rollen vergibt danach, wer Rollen vergeben darf.')}`}
      </p>
      {formError && (
        <p className="form-error" role="alert">
          {formError}
        </p>
      )}
      <button className="btn btn-block" type="submit" disabled={busy}>
        {busy ? t('Legt an …') : t('Mitglied anlegen')}
      </button>
    </form>
  );
}

/* ------------------------------------------------------------------ */

function useMembersAndCatalog() {
  return useAsync(sources.membersAndCatalog.load, sources.membersAndCatalog.deps, sources.membersAndCatalog.key);
}

/** Aus einer Anwesenheitsliste: Liste laden, dann das Formular mit den Anwesenden bzw. Fehlenden. */
function FromAttendance({ listId, kind, onToast }: { listId: number; kind: 'punkte' | 'strafe'; onToast: (msg: string) => void }) {
  const s = sources.attendance(listId);
  const { data, error, loading, reload } = useAsync(s.load, s.deps, s.key);
  if (loading && !data) return <Loading shape="detail" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const list = data!;
  const back = () => goBack(`verwaltung/anwesenheit/${list.id}`);
  const ids = list.people
    .filter((p) => p.member && (kind === 'punkte' ? p.status === 'present' && !p.booked : p.status === 'absent'))
    .map((p) => p.id);
  return (
    <div>
      <button className="btn btn-link back" onClick={back}>
        ‹ {list.title}
      </button>
      <p className="muted small">
        {kind === 'punkte'
          ? t('Vorschlag: alle Anwesenden, die für „{title}“ noch keine {points} haben.', { title: list.title, points: sec.points })
          : t(
              'Vorschlag: alle, die bei „{title}“ gefehlt haben. Anders als bei {points} merkt sich die Liste nicht, wer schon einen Eintrag hat.',
              { title: list.title, points: sec.points },
            )}
      </p>
      {kind === 'punkte' ? (
        <GivePoints preselect={ids} attendance={list} onToast={onToast} onDone={back} />
      ) : (
        <GivePenalty preselect={ids} attendance={list} onToast={onToast} onDone={back} />
      )}
    </div>
  );
}

const OFFLINE_BOOKED = t('Keine Verbindung – auf dem Gerät gespeichert. Die App bucht es, sobald du wieder online bist.');

/** Meldung nach dem Vormerken einer Buchung */
function bookedLater(err: ApiError): string {
  return err.status === 0 ? OFFLINE_BOOKED : queuedMessage(err);
}

/**
 * Buchen; scheitert das aus einem Grund, den ein späterer Versuch behebt (keine Verbindung, Server gestört, Sitzung
 * abgelaufen; shouldQueue), stattdessen in die Warteschlange (bookingSync.ts) mit derselben Kennung, damit eine
 * Buchung, deren Antwort nur unterwegs verloren ging, nicht doppelt ankommt. `{ queued }`: vorgemerkt, mit Meldung.
 */
async function bookOrQueue<T>(
  kind: BookingKind,
  body: PendingBooking['body'],
  label: string,
  send: () => Promise<T>,
): Promise<T | { queued: string }> {
  try {
    return await send();
  } catch (err) {
    if (!(err instanceof ApiError) || !shouldQueue(err) || !bookingOutbox.add({ kind, body, label, at: Date.now() })) throw err;
    askPersistentStorage();
    // Vorgemerkt gilt wie gespeichert: keine Rückfrage beim Verlassen des Formulars (unsaved.ts).
    markSaved();
    return { queued: bookedLater(err) };
  }
}

/** Hinweis im Formular, solange offline gebuchte Einträge noch nicht beim Server sind. */
function PendingBookings({ kind }: { kind: BookingKind }) {
  const count = usePendingBookings(kind);
  if (count === 0) return null;
  return (
    <p className="muted small pending-bookings" role="status">
      {tn(
        '{count} Buchung noch nicht übertragen – die App sendet sie, sobald die Verbindung wieder klappt.',
        '{count} Buchungen noch nicht übertragen – die App sendet sie, sobald die Verbindung wieder klappt.',
        count,
      )}
    </p>
  );
}

function GivePoints({
  preselect,
  attendance,
  fixed = false,
  onToast,
  onDone,
}: {
  preselect: number[];
  attendance?: { id: number; title: string; date: string };
  /** Auf der Seite eines Mitglieds: nur für die vorgewählte Person, ohne Auswahl; danach ist das Formular wieder leer. */
  fixed?: boolean;
  onToast: (msg: string) => void;
  onDone?: () => void;
}) {
  const { data, error, loading, reload } = useMembersAndCatalog();
  const [selected, setSelected] = useState<number[]>(preselect);
  const [catalogId, setCatalogId] = useState<string>('');
  const [points, setPoints] = useState('');
  const [reason, setReason] = useState(attendance?.title ?? '');
  const [date, setDate] = useState(attendance?.date ?? todayYmd());
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [applyFactor, setApplyFactor] = useState(true);

  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const [members, catalog] = data as [MemberSummary[], CatalogItem[]];
  // Punktefaktor der Rollen (z. B. 0,5 für junge Mitglieder; bei Zusatzrollen der kleinste): gilt beim Buchen, lässt
  // sich übergehen.
  const factorOf = (id: number): number => {
    const m = members.find((x) => x.id === id);
    return m ? personFactor(m) : 1;
  };
  const withFactor = selected.filter((id) => factorOf(id) !== 1);
  const factorNote = (m: MemberSummary) => {
    const f = personFactor(m);
    return f !== 1 ? `×${f.toLocaleString(localeTag())}` : null;
  };

  function chooseCatalog(id: string) {
    setCatalogId(id);
    const item = catalog.find((c) => String(c.id) === id);
    if (item) {
      setPoints(String(item.points));
      setReason(attendance ? `${item.title}: ${attendance.title}` : item.title);
    }
  }

  async function submit(e: FormEvent) {
    e.preventDefault();
    setFormError(null);
    const n = Number(points);
    if (selected.length === 0) return setFormError(t('Bitte mindestens ein Mitglied auswählen.'));
    if (!Number.isInteger(n) || n === 0) return setFormError(t('Bitte eine ganze Punktzahl ungleich 0 angeben.'));
    if (!reason.trim()) return setFormError(t('Bitte einen Grund angeben.'));
    setBusy(true);
    setReached([]);
    try {
      // Stand vor der Buchung, um danach neu erreichte Beförderungsschwellen zu erkennen (nur wer Beförderungen sehen darf).
      const before = promotionsAllowed() ? await api.promotions().catch(() => null) : null;
      const body = {
        user_ids: selected,
        points: n,
        reason: reason.trim(),
        date,
        apply_factor: applyFactor,
        ...(catalogId ? { catalog_id: Number(catalogId) } : {}),
        ...(attendance ? { attendance_id: attendance.id } : {}),
        request_id: newRequestId(),
      };
      const rows = await bookOrQueue('points', body, `${formatPoints(n)} ${sec.points}: ${body.reason}`, () => api.givePoints(body));
      if ('queued' in rows) {
        onToast(rows.queued);
      } else {
        // Aus einer Anwesenheitsliste bucht der Server nur für, wer noch keine Punkte für sie hat.
        onToast(
          tn('{value} {points} an {count} Mitglied vergeben', '{value} {points} an {count} Mitglieder vergeben', rows.length, {
            value: formatPoints(n),
            points: sec.points,
          }),
        );
        const after = before && (await refreshPromotions());
        if (before && after) setReached(newlyDue(before, after));
      }
      if (fixed) {
        setCatalogId('');
        setPoints('');
        setReason('');
      } else {
        setSelected([]);
      }
      onDone?.();
    } catch (err) {
      setFormError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="form" onSubmit={submit}>
      <PendingBookings kind="points" />
      <label className="field">
        <span>{t('Vorlage aus dem Katalog')}</span>
        <select value={catalogId} onChange={(e) => chooseCatalog(e.target.value)}>
          <option value="">{t('– freie Eingabe –')}</option>
          {catalog.map((c) => (
            <option key={c.id} value={c.id}>
              {c.title} ({formatPoints(c.points)})
            </option>
          ))}
        </select>
      </label>
      <div className="field-row">
        <label className="field">
          <span>
            <Caps text={sec.points} />
          </span>
          <input type="number" inputMode="numeric" step="1" value={points} onChange={(e) => setPoints(e.target.value)} required />
        </label>
        <label className="field">
          <span>{t('Datum')}</span>
          <input type="date" value={date} onChange={(e) => setDate(e.target.value)} required />
        </label>
      </div>
      <label className="field">
        <span>{t('Grund')}</span>
        <input type="text" maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} required />
      </label>
      {!fixed && (
        <div className="field">
          <span>{t('Mitglieder')}</span>
          <MemberPicker members={members} selected={selected} onChange={setSelected} note={factorNote} />
        </div>
      )}
      {withFactor.length > 0 && (
        <label className="toggle">
          <input type="checkbox" checked={applyFactor} onChange={(e) => setApplyFactor(e.target.checked)} />
          <span>
            {t('{points}faktor der Rolle anwenden', { points: sec.points })}
            <span className="small muted feature-desc">
              {fixed
                ? t('Die Rolle hat einen anderen Faktor als 1')
                : tn(
                    'Ein ausgewähltes Mitglied hat einen anderen Faktor als 1',
                    '{count} ausgewählte Mitglieder haben einen anderen Faktor als 1',
                    withFactor.length,
                  )}
              {Number(points) && applyFactor
                ? t(', z. B. ×{factor} → {result} {points}', {
                    factor: factorOf(withFactor[0]).toLocaleString(localeTag()),
                    result: (Number(points) * factorOf(withFactor[0])).toLocaleString(localeTag()),
                    points: sec.points,
                  })
                : ''}
              .
            </span>
          </span>
        </label>
      )}
      {formError && (
        <p className="form-error" role="alert">
          {formError}
        </p>
      )}
      <button className="btn btn-block" type="submit" disabled={busy}>
        {busy ? t('Speichert …') : t('{points} vergeben', { points: sec.points })}
      </button>
    </form>
  );
}

function GivePenalty({
  preselect,
  attendance,
  fixed = false,
  onToast,
  onDone,
}: {
  preselect: number[];
  attendance?: { title: string; date: string };
  /** Auf der Seite eines Mitglieds: nur für die vorgewählte Person, ohne Auswahl und ohne Summe aller offenen Beträge. */
  fixed?: boolean;
  onToast: (msg: string) => void;
  onDone?: () => void;
}) {
  const { data, error, loading, reload } = useAsync(
    () => (fixed ? Promise.resolve([]) : api.members()),
    [],
    fixed ? undefined : 'penalty-members',
  );
  // Summe aller offenen Strafen (Mitglieder und Anwärter, ohne Gast-Konten): gleichzeitig mit der Auswahl geladen und
  // gemerkt, damit die Karte zusammen mit dem Formular erscheint. Beim Eintragen aus einer Anwesenheitsliste nicht.
  const noTotal = !!attendance || fixed;
  const total = useAsync(() => (noTotal ? Promise.resolve(null) : api.members(false, true)), [], noTotal ? undefined : 'penalty-total');
  const [selected, setSelected] = useState<number[]>(preselect);
  const [amount, setAmount] = useState('');
  const [reason, setReason] = useState(attendance ? t('Gefehlt: {title}', { title: attendance.title }) : '');
  const [date, setDate] = useState(attendance?.date ?? todayYmd());
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  if ((loading && !data) || (total.loading && !total.data && !noTotal)) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const totalOpen = total.data?.filter((m) => m.level !== 'guest').reduce((s, m) => s + (m.open_cents ?? 0), 0);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setFormError(null);
    const cents = parseEuroToCents(amount);
    if (selected.length === 0) return setFormError(t('Bitte mindestens ein Mitglied auswählen.'));
    if (cents === null || cents <= 0) return setFormError(t('Bitte einen gültigen Betrag angeben, z. B. 2,50.'));
    if (cents > 100000) return setFormError(t('Ein einzelner Eintrag darf höchstens 1.000 € betragen.'));
    if (!reason.trim()) return setFormError(t('Bitte einen Grund angeben.'));
    setBusy(true);
    try {
      const body = { user_ids: selected, amount_cents: cents, reason: reason.trim(), date, request_id: newRequestId() };
      const rows = await bookOrQueue('penalty', body, `${formatEuro(cents)}: ${body.reason}`, () => api.givePenalty(body));
      onToast(
        'queued' in rows
          ? rows.queued
          : tn('{amount} an {count} Mitglied eingetragen', '{amount} an {count} Mitglieder eingetragen', selected.length, {
              amount: formatEuro(cents),
            }),
      );
      if (!fixed) setSelected([]);
      setAmount('');
      setReason('');
      total.reload();
      onDone?.();
    } catch (err) {
      setFormError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="form" onSubmit={submit}>
      <PendingBookings kind="penalty" />
      {!noTotal && totalOpen !== undefined && (
        <StatCard
          label={t('Offen gesamt: {penalties}', { penalties: sec.penalties })}
          value={formatEuro(totalOpen)}
          tone={totalOpen > 0 ? 'warn' : 'good'}
          onClick={totalOpen > 0 ? () => navigate('verwaltung/strafe/offen') : undefined}
          action={t('Alle offenen ansehen')}
        />
      )}
      <div className="field-row">
        <label className="field">
          <span>{t('Betrag in €')}</span>
          <input type="text" inputMode="decimal" placeholder="2,50" value={amount} onChange={(e) => setAmount(e.target.value)} required />
        </label>
        <label className="field">
          <span>{t('Datum')}</span>
          <input type="date" value={date} onChange={(e) => setDate(e.target.value)} required />
        </label>
      </div>
      <label className="field">
        <span>{t('Grund')}</span>
        <input
          type="text"
          maxLength={255}
          placeholder={t('z. B. Zu spät gekommen')}
          value={reason}
          onChange={(e) => setReason(e.target.value)}
          required
        />
      </label>
      {!fixed && (
        <div className="field">
          <span>{t('Mitglieder')}</span>
          <MemberPicker members={data ?? []} selected={selected} onChange={setSelected} />
        </div>
      )}
      {formError && (
        <p className="form-error" role="alert">
          {formError}
        </p>
      )}
      <button className="btn btn-warn btn-block" type="submit" disabled={busy}>
        {busy ? t('Speichert …') : t('Eintragen')}
      </button>
    </form>
  );
}

/**
 * Alle offenen Strafen (hinter der Karte „Offen gesamt“), nach Personen gruppiert. Wie die Karte nur Mitglieder und
 * Anwärter, ohne Gast-Konten, damit die Summen übereinstimmen.
 */
function OpenPenalties({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload } = useAsync(() => Promise.all([api.openPenalties(), api.members(false, true)]));
  const [busy, setBusy] = useState(false);

  if (loading && !data) return <Loading shape="detail" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const [penalties, members] = data!;
  const names = new Map(members.filter((m) => m.level !== 'guest').map((m) => [m.id, m.name]));
  const groups = new Map<number, OpenPenalty[]>();
  for (const p of penalties) {
    if (names.has(p.user_id)) groups.set(p.user_id, [...(groups.get(p.user_id) ?? []), p]);
  }
  const people = [...groups.entries()].sort(([a], [b]) => (names.get(a) ?? '').localeCompare(names.get(b) ?? '', 'de'));
  const sum = (list: OpenPenalty[]) => list.reduce((s, p) => s + p.amount_cents, 0);
  const total = people.reduce((s, [, list]) => s + sum(list), 0);

  async function paid(p: OpenPenalty) {
    setBusy(true);
    try {
      await api.setPenaltyStatus(p.id, 'paid');
      onToast(t('Als bezahlt markiert'));
      reload();
    } catch (e) {
      onToast((e as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div>
      <button className="btn btn-link back" onClick={() => goBack('verwaltung/strafe')}>
        ‹ {t('{penalties} eintragen', { penalties: sec.penalties })}
      </button>
      <StatCard
        label={t('Offen gesamt: {penalties}', { penalties: sec.penalties })}
        value={formatEuro(total)}
        tone={total > 0 ? 'warn' : 'good'}
      />
      {people.length === 0 ? (
        <Empty>{t('Keine offenen Einträge.')}</Empty>
      ) : (
        people.map(([id, list]) => (
          <section key={id} className="open-penalties">
            <h3 className="open-penalties-head">
              <button className="btn btn-link" onClick={() => navigate(`verwaltung/mitglied/${id}/strafen`)}>
                {names.get(id)}
              </button>
              <span className="neg">{formatEuro(sum(list))}</span>
            </h3>
            <ul className="card-list">
              {list.map((p) => (
                <PenaltyRow
                  key={p.id}
                  p={p}
                  actions={
                    <button className="btn btn-small" disabled={busy} onClick={() => paid(p)}>
                      {t('Bezahlt')}
                    </button>
                  }
                />
              ))}
            </ul>
          </section>
        ))
      )}
    </div>
  );
}

/* ------------------------------------------------------------------ */

function Catalog({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(sources.catalogAll.load, sources.catalogAll.deps, sources.catalogAll.key);
  const [title, setTitle] = useState('');
  const [points, setPoints] = useState('');
  const [busy, setBusy] = useState(false);

  // Reihenfolge per Ziehen am Griff (Issue #176), wie bei den Titeln; gilt auch für die Vorlagen beim Punkte vergeben.
  const saveOrder = useSaveQueue();
  function reorder(next: CatalogItem[]) {
    // Gleich in der neuen Reihenfolge zeigen, damit der Eintrag nach dem Loslassen nicht zurückspringt
    setData(next);
    saveOrder(
      () => api.reorderCatalog(next.map((c) => c.id)),
      setData,
      (e) => {
        onToast(e.message);
        reload();
      },
    );
  }
  const sort = useDragSort(data ?? [], reorder);

  async function run(action: () => Promise<unknown>, msg: string) {
    setBusy(true);
    try {
      await action();
      onToast(msg);
      reload();
      return true;
    } catch (e) {
      onToast((e as Error).message);
      return false;
    } finally {
      setBusy(false);
    }
  }

  async function add(e: FormEvent) {
    e.preventDefault();
    const n = Number(points);
    if (!title.trim() || !Number.isInteger(n)) {
      onToast(t('Bitte Titel und ganze Punktzahl angeben.'));
      return;
    }
    if (await run(() => api.createCatalogItem(title.trim(), n), t('Vorlage angelegt'))) {
      setTitle('');
      setPoints('');
    }
  }

  if (loading && !data) return <Loading shape="form" />;
  if (error) return <ErrorBox message={error} onRetry={reload} />;

  return (
    <div>
      <form className="form card" onSubmit={add}>
        <div className="field-row">
          <label className="field grow">
            <span>{t('Neue Vorlage')}</span>
            <input type="text" placeholder={t('z. B. Teilnahme am Sommerfest')} value={title} onChange={(e) => setTitle(e.target.value)} />
          </label>
          <label className="field narrow">
            <span>
              <Caps text={sec.points} />
            </span>
            <input type="number" inputMode="numeric" step="1" value={points} onChange={(e) => setPoints(e.target.value)} />
          </label>
        </div>
        <button className="btn btn-block" type="submit" disabled={busy}>
          {t('Hinzufügen')}
        </button>
      </form>
      {(data ?? []).length > 1 && (
        <p className="muted small">{t('Die Reihenfolge gilt auch für die Vorlagen beim Vergeben; zum Ändern am Griff links ziehen.')}</p>
      )}
      <ul className="card-list">
        {(data ?? []).map((c, i, list) => (
          <li key={c.id} {...sort.itemProps(i, `card row ${c.active ? '' : 'inactive'}`)}>
            {list.length > 1 && sort.handle(i, c.title)}
            <div className="row-main">
              <div className="catalog-row-top">
                <div>
                  <div className="row-title">{c.title}</div>
                  <div className="row-sub">{c.active ? t('aktiv') : t('deaktiviert')}</div>
                </div>
                <div className="row-value pos">{formatPoints(c.points)}</div>
              </div>
              <div className="row-actions catalog-row-actions">
                <button
                  className="btn btn-small btn-secondary"
                  disabled={busy}
                  onClick={async () => {
                    const next = await promptAsk(t('{points} für „{title}“', { points: sec.points, title: c.title }), String(c.points));
                    if (next === null) return;
                    const n = Number(next);
                    if (!Number.isInteger(n)) return onToast(t('Bitte eine ganze Zahl angeben.'));
                    void run(() => api.updateCatalogItem(c.id, { points: n }), t('Gespeichert'));
                  }}
                >
                  {t('Wert ändern')}
                </button>
                <button
                  className="btn btn-small btn-secondary"
                  disabled={busy}
                  onClick={() =>
                    run(() => api.updateCatalogItem(c.id, { active: !c.active }), c.active ? t('Deaktiviert') : t('Aktiviert'))
                  }
                >
                  {c.active ? t('Deaktivieren') : t('Aktivieren')}
                </button>
              </div>
            </div>
          </li>
        ))}
        {(data ?? []).length === 0 && <Empty>{t('Noch keine Vorlagen. Lege oben die erste an.')}</Empty>}
      </ul>
    </div>
  );
}
