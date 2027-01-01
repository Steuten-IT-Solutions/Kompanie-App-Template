// Zugriff auf die API der Kompanie-App (siehe api/openapi.yaml), unabhängig davon,
// ob sie von WordPress oder der eigenständigen Version kommt.

import type { NewerChanges } from './changelogFocus';
import type { Address } from './address';
import { readBase64 } from './backupFile';
import { dataCache } from './dataCache';
import { LOCALE_HEADER, SOURCE_LOCALE, locale, t, type Locale } from './i18n';
import { PREVIEW_HEADER, previewRole, stopPreview } from './preview';
import brand from './generated/brand';
import { noteError } from './lastError';
import { rememberRoute } from './share';
import { markSaved } from './unsaved';
import { noteResponse } from './connection';
import type { AdminOrder, NavigationSetting, NavNames, NavStart } from './navigation';
import type { TileLayouts, TilePlace } from './tileGrid';
import { nameIn, setNameTranslations, type NameKind, type NameTranslations } from './names';
import { presetRoleLabel } from './brandLocale';
import { CsrfToken, type FetchResult } from './csrfToken';
import type {
  Office,
  OfficeGroup,
  OfficeGroupTerm,
  OfficeGroupTermInput,
  OfficeImportResult,
  OfficeTerm,
  OfficeTermInput,
  OfficesOverview,
  Title,
  TitleRef,
} from './api/aemter';
import type { RegistrationForm, RegistrationInput, RegistrationList, RegistrationSettings, RegistrationStatus } from './api/anfragen';
import type {
  AttendanceCounts,
  AttendanceDetail,
  AttendanceEvent,
  AttendanceGroup,
  AttendanceInput,
  AttendanceStatus,
  AttendanceSummary,
  MyAttendance,
} from './api/anwesenheit';
import type {
  AppConfig,
  Capability,
  Feature,
  FeatureInfo,
  Level,
  MaintenanceInfo,
  MaintenanceState,
  NavigationAdmin,
  WebsiteInput,
  WebsiteSettings,
} from './api/app';
import type { WorkDuty, WorkDutyEvent, WorkDutyInput, WorkDutyStatus } from './api/arbeitsdienste';
import type { PushAdmin, PushDevice, PushStatus, PushSubscriptionInfo, PushType } from './api/benachrichtigungen';
import type {
  AdminStatus,
  BackupDriveStatus,
  BackupEncryptionStatus,
  BackupServerStatus,
  ErrorLogEntry,
  FormerRetention,
  RequestLogState,
  RequestLogSummary,
  SiteLink,
  Branding,
  BrandingInput,
  BrandingPresets,
  UpdateStatus,
  UpdateUploadInfo,
} from './api/betrieb';
import type {
  Attachment,
  BoardAudience,
  BoardAudiences,
  BoardEnded,
  BoardHistory,
  BoardInput,
  BoardItem,
  BoardMailInfo,
  BoardMessage,
  BoardReaders,
  RichImage,
  RichImageLimits,
  Signature,
} from './api/brett';
import type { Promotion, Rank, RankHistoryEntry, RankStatus } from './api/dienstgrade';
import type { DocCategory, DocumentInfo, DocumentMeta, DocumentText, DocumentsResponse, EncodedFile } from './api/dokumente';
import type { AdminSettings, AdminSettingsInput } from './api/einstellungen';
import type {
  FailedPhoto,
  GalleryAdminAlbum,
  GalleryAdminAlbumDetail,
  GalleryAlbum,
  GalleryReview,
  GallerySubmission,
  GallerySubmissionsOwn,
  GalleryYear,
} from './api/galerie';
import type {
  InventoryInput,
  InventoryIssue,
  InventoryItem,
  InventoryLogEntry,
  InventoryMaterial,
  InventoryReservation,
  InventoryReservationInput,
} from './api/inventar';
import type { Company, CompanyInput, CompanyRef, Sponsor } from './api/kompanien';
import type { AiAccess, Device, OAuthRequest, SecondFactorSetup } from './api/konto';
import type { FillList, FillListSummary, ListSyncResult, PrintList, PrintListInput, PrintListSummary } from './api/listen';
import type {
  MailDetail,
  MailField,
  MailGroup,
  MailGroupInput,
  MailListItem,
  MailOptions,
  MailPreference,
  MailPreview,
  MailSelection,
  MailSettings,
} from './api/mails';
import type { MyReport, ReportForm, ReportInput, ReviewReport } from './api/meldungen';
import type {
  AccountProfile,
  Birthday,
  BirthdayEntry,
  BirthdayInput,
  BirthdaySettings,
  BulkResult,
  CreatedFormer,
  CreatedUser,
  DirectoryEntry,
  DirectoryFormerEntry,
  FormerImportResult,
  FormerInfo,
  FormerInput,
  FormerMember,
  FormerOfficesPreview,
  JoinYear,
  JubileeList,
  MemberDetail,
  MemberImportResult,
  MemberRights,
  MemberSummary,
  NewPerson,
  OfficeLinkSuggestion,
  OwnAccount,
  PersonName,
  PersonalInfo,
} from './api/mitglieder';
import type { NewsInput, NewsItem } from './api/news';
import type {
  PassiveImportInput,
  PassiveImportResult,
  PassiveInput,
  PassiveList,
  PassiveMember,
  PassivePayment,
  PassiveSettings,
} from './api/passive';
import type { ActivityEntry, ActivityOverview, ChangeLog, ChangeLogSettings, Report, ReportSectionChoice } from './api/protokoll';
import type { CatalogItem, Me, OpenPenalty, Penalty, PointEntry } from './api/punkte';
import type { Admission, RoleAdmin, RoleInfo, RoleInput } from './api/rollen';
import type { PageDetail, PageInput, PageSummary } from './api/seiten';
import type { CalendarEvent, CalendarFeed, EventInput, EventResponseOverview, PublicEvent, ResponseStatus } from './api/termine';
import type { ContentKind, TitleTranslations, TranslationOverview } from './api/uebersetzungen';
import type { Poll, PollInput } from './api/umfragen';

// Typen je Bereich; importiert wird weiter aus ./api
export type * from './api/aemter';
export type * from './api/anfragen';
export type * from './api/anwesenheit';
export type * from './api/app';
export type * from './api/arbeitsdienste';
export type * from './api/benachrichtigungen';
export type * from './api/betrieb';
export type * from './api/brett';
export type * from './api/dienstgrade';
export type * from './api/dokumente';
export type * from './api/einstellungen';
export type * from './api/galerie';
export type * from './api/inventar';
export type * from './api/kompanien';
export type * from './api/konto';
export type * from './api/listen';
export type * from './api/mails';
export type * from './api/meldungen';
export type * from './api/mitglieder';
export type * from './api/news';
export type * from './api/passive';
export type * from './api/protokoll';
export type * from './api/punkte';
export type * from './api/rollen';
export type * from './api/seiten';
export type * from './api/termine';
export type * from './api/uebersetzungen';
export type * from './api/umfragen';

declare global {
  interface Window {
    KOMPANIE_CONFIG?: AppConfig;
  }
}

export const config: AppConfig | undefined = window.KOMPANIE_CONFIG;

// Namen in der Sprache der App (Plan „Mehrsprachigkeit“): Die Seite bringt /config so mit, wie der Server sie beim Laden
// kannte; die Sprache am Gerät kennt er nicht. Rollen daher hier: eingetragener Name, sonst übersetzte Vorgabe.
setNameTranslations(config?.name_translations);
for (const r of config?.roles ?? []) r.label = nameIn('role', r.key, presetRoleLabel(r.key, r.label));

export const CONFIG_CHANGED = 'kompanie-config-changed';

/**
 * Übernimmt geänderte Bereiche in die geladene Konfiguration (wie /config: an und eingerichtet)
 * und sagt der App, dass sie Tabs und Ansichten neu bestimmen soll.
 */
export function applyFeatures(list: FeatureInfo[]): void {
  if (!config) return;
  for (const f of list) config.features[f.key] = f.enabled && f.configured !== false;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Übernimmt den Vorlauf der anstehenden Geburtstage in die geladene Konfiguration (nach dem Speichern). */
export function applyBirthdayUpcomingDays(days: number): void {
  if (!config) return;
  config.birthdays = { upcomingDays: days };
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Übernimmt die gespeicherte Navigation in die geladene Konfiguration und baut die Tab-Leiste neu. */
export function applyNavigation(next: Pick<NavigationAdmin, 'navigation' | 'guest_navigation' | 'intern_order' | 'admin_order'>): void {
  if (!config) return;
  config.navigation = next.navigation;
  config.navigation_guest = next.guest_navigation ?? null;
  config.navigation_intern_order = next.intern_order;
  config.admin_order = next.admin_order;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Zahl der offenen Anfragen auf einen Zugang (Issue #314) nach dem Freigeben oder Ablehnen: Zähler in der Verwaltung. */
export function applyPendingRegistrations(count: number): void {
  if (!config || config.pendingRegistrations == null || config.pendingRegistrations === count) return;
  config.pendingRegistrations = count;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/**
 * Zahl der Anwärter, die die Voraussetzung für die Aufnahme erfüllen, und (soon) derer kurz davor (Kachel „Aufnahmen“).
 * Ohne soon bleibt die zweite Zahl, wie sie ist.
 */
export function applyAdmissionsDue(count: number, soon?: number): void {
  if (!config || config.admissionsDue == null) return;
  const nextSoon = soon ?? config.admissionsSoon;
  if (config.admissionsDue === count && config.admissionsSoon === nextSoon) return;
  config.admissionsDue = count;
  if (nextSoon != null) config.admissionsSoon = nextSoon;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Listen zum Ausfüllen nach einem Eintrag neu zählen (Kachel „Listen“): offen ist, was die Übersicht so meldet. */
export function applyListsToFill(lists: number, open: number): void {
  const now = config?.listsToFill;
  if (!config || now == null || (now.lists === lists && now.open === open)) return;
  config.listsToFill = { lists, open };
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Eigene kommende Arbeitsdienste neu zählen (Kachel „Arbeitsdienste“ unter Intern), z. B. nach dem Melden. */
export function applyWorkDuties(duties: WorkDuty[]): void {
  const mine = duties.filter((d) => d.mine && !d.mine.cancelled && !d.past).length;
  if (!config || config.workDuties == null || config.workDuties.mine === mine) return;
  config.workDuties = { mine };
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Zahl der offenen Jubiläen im laufenden Jahr (Kachel „Jubiläen“) nach dem Abhaken oder Ändern der Stufen. */
export function applyJubileesDue(count: number): void {
  if (!config || config.jubileesDue == null || config.jubileesDue === count) return;
  config.jubileesDue = count;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Zahl der offenen Fehlermeldungen nach dem Schließen oder Weiterleiten: Zähler in der Verwaltung. */
export function applyOpenReports(count: number): void {
  if (!config || config.openReports == null || config.openReports === count) return;
  config.openReports = count;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Übernimmt den Haken „Einreichen erlauben“ der Galerie in die geladene Konfiguration (nach dem Speichern). */
export function applyGallerySubmissions(enabled: boolean): void {
  if (!config || config.gallerySubmissions === enabled) return;
  config.gallerySubmissions = enabled;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Darf, wer submit_gallery hat, gerade einreichen? Ältere Server kennen den Haken nicht (dann ja). */
export function gallerySubmissionsOpen(): boolean {
  return config?.gallerySubmissions !== false;
}

/** Übernimmt den Schalter „Zu- und Absagen“ des Kalenders in die geladene Konfiguration (nach dem Speichern). */
export function applyEventResponses(enabled: boolean): void {
  if (!config || config.eventResponses === enabled) return;
  config.eventResponses = enabled;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Sind Zu- und Absagen bei Terminen eingeschaltet? Ältere Server kennen den Schalter nicht (dann ja). */
export function eventResponsesOn(): boolean {
  return config?.eventResponses !== false;
}

/** Eingerichtete Terminarten (Einstellungen → Kalender); leer bei älteren Servern. */
export function eventKinds(): string[] {
  return config?.eventKinds ?? [];
}

/** Terminarten, die nicht als Schild neben dem Titel des Termins stehen; leer bei älteren Servern (dann alle). */
export function eventKindsHidden(): string[] {
  return config?.eventKindsHidden ?? [];
}

/** Steht diese Art als Schild neben dem Titel des Termins? */
export function eventKindTag(kind: string | null | undefined): boolean {
  return !!kind && !eventKindsHidden().includes(kind);
}

/** Übernimmt die Terminarten (und die ohne Schild) in die geladene Konfiguration (nach dem Speichern). */
export function applyEventKinds(kinds: string[], hidden?: string[]): void {
  if (!config) return;
  config.eventKinds = kinds;
  if (hidden !== undefined) config.eventKindsHidden = hidden;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Übernimmt die Einstellung „Zugang beantragen“ in die geladene Konfiguration (nach dem Speichern). */
export function applyRegistration(enabled: boolean): void {
  if (!config) return;
  config.registration = enabled;
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Übernimmt den Wartungsmodus in die geladene Konfiguration (nach dem Schalten oder einer 503 `maintenance`). */
export function applyMaintenance(m: MaintenanceInfo): void {
  if (!config) return;
  config.maintenance = { on: m.on, reason: m.reason, since: m.since };
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

export const roleInfo = (level: Level): RoleInfo | undefined => config?.roles?.find((r) => r.key === level);

/**
 * Rollen, die der angemeldete Benutzer neuen Konten geben darf (create_roles vom Server: Mitglied, die Rollen für neue
 * Konten und, wer Rollen vergeben darf, die Rollen, die er vergeben dürfte), in der Reihenfolge der Rollen. Ältere
 * Server ohne create_roles: Mitglied und die freigegebenen eigenen Rollen.
 */
export const newAccountRoles = (): RoleInfo[] => {
  const allowed = config?.user?.create_roles;
  return (config?.roles ?? []).filter((r) => (allowed ? allowed.includes(r.key) : r.key === 'member' || r.new_accounts));
};

/** Zusatzrollen, die der angemeldete Benutzer neuen Konten mit der Grundrolle base geben darf (leer: keine Auswahl). */
export const newAccountExtraRoles = (base: Level): RoleInfo[] => {
  const allowed = config?.user?.create_extra_roles ?? [];
  if (!roleInfo(base)?.company) return [];
  return (config?.roles ?? []).filter((r) => r.extra && r.key !== base && allowed.includes(r.key));
};

/** Rollen, die neue Konten über die Freigabe in Einstellungen → Rollen bekommen können (Mitglied und „für neue Konten“). */
export const registrationRoles = (): RoleInfo[] => (config?.roles ?? []).filter((r) => r.key === 'member' || r.new_accounts);

export const levelLabel = (level: Level): string =>
  roleInfo(level)?.label ?? (brand.labels.roles as Record<string, string | undefined>)[level] ?? level;

/** Überschrift für die Neuigkeiten: Standardbezeichnung „News“ ausgeschrieben, eigene Bezeichnungen unverändert. */
export const newsTitle = (): string => (brand.labels.sections.news === 'News' ? t('Neuigkeiten') : brand.labels.sections.news);

/** Punktefaktor der Rolle (1 ohne Angabe). */
export const roleFactor = (level: Level): number => roleInfo(level)?.points_factor ?? 1;

/** Punktefaktor einer Person: der kleinste ihrer Rollen, Grundrolle und Zusatzrollen (wie der Server, Issue #66). */
export const personFactor = (p: { level: Level; extra_roles?: Level[] }): number =>
  Math.min(roleFactor(p.level), ...(p.extra_roles ?? []).map(roleFactor));

/** Alle Rollen einer Person zum Anzeigen: Grundrolle, dahinter die Zusatzrollen. */
export const roleLabels = (p: { level: Level; extra_roles?: Level[] }): string =>
  [p.level, ...(p.extra_roles ?? [])].map(levelLabel).join(', ');

/** Nach dem Schalten von Bereichen: Standardrollen können dazugekommen oder weggefallen sein. */
export async function refreshRoles(): Promise<RoleAdmin[] | null> {
  try {
    const list = await api.roles();
    applyRoles(list);
    return list;
  } catch {
    return null; // z. B. offline; beim nächsten Laden stimmt es wieder
  }
}

/** Übernimmt geänderte Rollen in die geladene Konfiguration (Bezeichnungen überall in der App). */
export function applyRoles(list: RoleAdmin[]): void {
  if (!config) return;
  config.roles = list.map(({ key, label, points_factor, system, new_accounts, promotable, capabilities }) => ({
    key,
    label,
    points_factor,
    extra: !system,
    company: key !== 'admin' && capabilities.includes('member'),
    new_accounts,
    promotable,
  }));
  // Admins dürfen beim Anlegen jede Rolle vergeben (Admin nur in der eigenständigen Version): neue Rollen gleich mit.
  if (config.user?.level === 'admin' && config.user.create_roles) {
    config.user.create_roles = list.map((r) => r.key).filter((k) => k !== 'admin' || config?.variant === 'standalone');
    config.user.create_extra_roles = list.filter((r) => !r.system).map((r) => r.key);
  }
  window.dispatchEvent(new Event(CONFIG_CHANGED));
}

/** Darf der angemeldete Benutzer das? Ohne Anmeldung gelten die Rechte der Rolle Gast (guestCapabilities). */
export const can = (cap: Capability): boolean =>
  !!(config?.user ? config.user.capabilities.includes(cap) : (config?.guestCapabilities ?? FORMER_PUBLIC).includes(cap));

/** Was ohne Anmeldung zu sehen war, bevor es sich einstellen ließ (wie Roles::PUBLIC_DEFAULTS im Kern). */
const FORMER_PUBLIC: Capability[] = ['view_events', 'view_news', 'view_gallery', 'view_directory', 'view_offices', 'view_former'];

export const isMember = (): boolean => can('member');

/** In der App änderbar? Ältere Server liefern kein editable: dann nur Alben der App bzw. hochgeladene Bilder. */
export function albumEditable(a: { source?: 'app' | 'drive'; editable?: boolean }): boolean {
  return a.editable ?? a.source === 'app';
}

export function photoEditable(p: { upload?: boolean; editable?: boolean }): boolean {
  return p.editable ?? !!p.upload;
}

/** Datei als { name, data (Base64) } für die API (beide Adapter nehmen nur JSON an). */
export async function encodeFile(file: File): Promise<EncodedFile> {
  return { name: file.name, data: await readBase64(file) };
}
export const ATTENDANCE_LABELS: Record<AttendanceStatus, string> = {
  present: t('anwesend'),
  excused: t('entschuldigt'),
  absent: t('fehlt'),
};

/** „3 anwesend · 1 entschuldigt · 0 fehlt“, mit open zusätzlich „· 5 ohne Auswahl“ */
export const countsText = (c: AttendanceCounts, open?: number): string =>
  (['present', 'excused', 'absent'] as AttendanceStatus[])
    .map((s) => t('{count} {status}', { count: c[s], status: ATTENDANCE_LABELS[s] }))
    .concat(open === undefined ? [] : [t('{count} ohne Auswahl', { count: open })])
    .join(' · ');

export class ApiError extends Error {
  constructor(
    message: string,
    public status: number,
    public code = '',
  ) {
    super(message);
  }
}

/** CSRF-Token und sein Erneuern (csrfToken.ts): vorab, wenn es abgelaufen ist; nach einer Ablehnung gemeinsam. */
const csrfState = new CsrfToken({
  initial: { token: config?.csrf.token ?? '', expiresAt: config?.csrf.expiresAt ?? null },
  fetchToken: fetchCsrfToken,
  // Gesteuert vom Service Worker: Er holt beim Start die aktuelle App-Seite und meldet ihre Tokens (pageUpdate.ts).
  pageExpected: () => typeof navigator !== 'undefined' && !!navigator.serviceWorker?.controller,
  online: () => typeof navigator === 'undefined' || navigator.onLine !== false,
});

async function fetchCsrfToken(): Promise<FetchResult> {
  let res: Response;
  try {
    res = await fetch(config!.csrf.refreshUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
  } catch {
    return { ok: false, offline: true };
  }
  const data = await res.json().catch(() => null);
  if (!res.ok || typeof data?.token !== 'string' || data.token === '') return { ok: false, offline: false };
  return { ok: true, state: { token: data.token, expiresAt: typeof data.expiresAt === 'number' ? data.expiresAt : null } };
}

/**
 * Tokens aus der aktuellen App-Seite übernehmen (pageUpdate.ts): Der Service Worker zeigt beim Start die gespeicherte
 * Seite, deren CSRF-Token und Adresse zum Abmelden (WordPress: mit Token) veraltet sein können.
 */
export function takeTokens(csrf: AppConfig['csrf'], auth: AppConfig['auth']): void {
  if (!config || !csrf?.token) return;
  config.csrf = csrf;
  config.auth = auth;
  csrfState.take({ token: csrf.token, expiresAt: csrf.expiresAt ?? null });
}

/** Zur Anmeldung: Weiterleitung (WordPress) oder Anmeldeformular in der App. */
export function toLogin(): void {
  // Nach der Anmeldung zurück auf diese Seite (z. B. aus einem geteilten Link), siehe main.tsx.
  rememberRoute(window.location.hash);
  if (config?.auth.mode === 'redirect' && config.auth.loginUrl) {
    window.location.href = config.auth.loginUrl;
  } else {
    window.location.hash = '/anmelden';
  }
}

function sessionExpired(): never {
  toLogin();
  throw new ApiError(t('Sitzung abgelaufen – bitte neu anmelden.'), 401, 'not_logged_in');
}

/** Holt ein neues CSRF-Token (nur mit dem Sitzungs-Cookie). quiet: ohne Weiterleitung zur Anmeldung. */
export async function refreshCsrf(quiet = false, fresh = false): Promise<void> {
  const res = await csrfState.refresh(fresh);
  if (res.ok) return;
  if (res.offline) throw new ApiError(t('Keine Verbindung. Bitte später erneut versuchen.'), 0);
  if (quiet) throw new ApiError(t('Sitzung abgelaufen.'), 401, 'not_logged_in');
  sessionExpired();
}

function url(path: string, query?: Record<string, string>): string {
  const base = config!.apiBase.replace(/\/$/, '');
  let u = base + path;
  if (query) {
    const qs = new URLSearchParams(query).toString();
    if (qs) u += (u.includes('?') ? '&' : '?') + qs;
  }
  return u;
}

const CSRF_ERRORS = ['csrf_invalid', 'rest_cookie_invalid_nonce'];

/** Zähler für inBackground: Anfragen, die beginnen, solange er über 0 steht, laufen still. */
let background = 0;

/**
 * Vorabladen (Issue #104): Die Anfragen, die `start` sofort beginnt, laufen still im Hintergrund – ohne Weiterleitung
 * zur Anmeldung (abgelaufene Sitzung, CSRF) und ohne Eintrag unter „Fehler melden“. Öffnet die Person die Ansicht,
 * fragt diese selbst und meldet, was dann noch schiefgeht. Gilt nur für Anfragen, die `start` vor dem ersten await stellt.
 */
export function inBackground<T>(start: () => Promise<T>): Promise<T> {
  background++;
  try {
    return start();
  } finally {
    background--;
  }
}
/** Meldung, wenn eine Änderung ohne Verbindung nicht beim Server ankam. */
export const OFFLINE_NOT_SAVED = t('Keine Verbindung – nicht gespeichert. Deine Eingaben stehen noch hier; bitte später erneut speichern.');
/** Meldung, wenn der Server in der Zeit (WRITE_TIMEOUT_MS) nicht geantwortet hat; ob die Änderung ankam, ist offen. */
export const NO_ANSWER = t(
  'Keine Antwort vom Server. Ob es gespeichert ist, ist nicht sicher; bitte später nachsehen oder erneut speichern.',
);
/**
 * So lange wartet die App bei Änderungen, die sie vormerken und gefahrlos noch einmal senden kann (Zu- und Absagen,
 * Anwesenheit, Punkte und Strafen mit request_id), auf die Antwort. Danach gilt die Anfrage als gescheitert (Status 0,
 * Code `timeout`) und wird vorgemerkt, statt dass „Speichert …“ bei schlechtem Netz ohne Ende stehen bleibt.
 */
export const WRITE_TIMEOUT_MS = 20000;

/** Header für den Service Worker (public/sw.js): Antwort darf zuerst aus seinem Speicher kommen. */
const STALE_OK_HEADER = 'X-Kompanie-Stale-Ok';
/**
 * Header für den Service Worker: Vorabladen im Leerlauf. Hat er eine gültige gespeicherte Antwort, gibt er nur sie zurück
 * und fragt nicht im Hintergrund nach; zum Server geht nur, was auf dem Gerät noch fehlt. Das spart beim Start der App
 * die meisten Anfragen; die Ansicht fragt beim Öffnen ohnehin selbst nach.
 */
const PREFETCH_HEADER = 'X-Kompanie-Prefetch';

/** Zähler für storedFirst: Anfragen, die beginnen, solange er über 0 steht, tragen PREFETCH_HEADER. */
let storedFirstCount = 0;

/**
 * Vorabladen im Leerlauf: Die Anfragen, die `start` sofort beginnt (vor dem ersten await), nimmt der Service Worker aus
 * seinem Speicher, wenn er eine gültige Antwort hat, und fragt dann nicht beim Server nach.
 */
export function storedFirst<T>(start: () => Promise<T>): Promise<T> {
  storedFirstCount++;
  try {
    return start();
  } finally {
    storedFirstCount--;
  }
}
const USER_HEADER = 'X-Kompanie-User';

async function requestFull<T>(
  method: string,
  path: string,
  body?: unknown,
  query?: Record<string, string>,
  retry = true,
  /** 401 nur melden, nicht zur Anmeldung weiterleiten (z. B. beim Abmelden) */
  quiet = false,
  /** im Hintergrund (inBackground): wie quiet, dazu ohne Eintrag unter „Fehler melden“ */
  silent = background > 0,
  /** > 0: nach so vielen ms abbrechen (nur für Änderungen, die sich gefahrlos wiederholen lassen, WRITE_TIMEOUT_MS) */
  timeoutMs = 0,
): Promise<{ data: T; headers: Headers }> {
  quiet ||= silent;
  if (!config) {
    throw new ApiError(t('Die App muss über ihre Adresse auf der Webseite geöffnet werden.'), 0);
  }
  let res: Response;
  // Service Worker (Issue #108): gespeicherte Antwort sofort, die aus dem Netz kommt im Hintergrund nach. Was vor der
  // letzten eigenen Änderung gespeichert wurde, holt er zuerst aus dem Netz (public/sw.js). Nicht /config: Damit prüft
  // die App den aktuellen Stand (z. B. „Erneut versuchen“ auf der Wartungsseite).
  const staleOk = method === 'GET' && !previewRole() && path !== '/config';
  // Vor dem ersten await festhalten: storedFirst zählt nur Anfragen, die sofort beginnen.
  const prefetch = staleOk && storedFirstCount > 0;
  // Abgelaufenes Token (gespeicherte App-Seite): kurz auf ein neues warten, statt abgelehnt zu werden (csrfToken.ts).
  await csrfState.ready();
  const sentToken = csrfState.token();
  const abort = timeoutMs > 0 && typeof AbortController !== 'undefined' ? new AbortController() : null;
  const timer = abort ? setTimeout(() => abort.abort(), timeoutMs) : null;
  try {
    res = await fetch(url(path, query), {
      method,
      ...(abort ? { signal: abort.signal } : {}),
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        // Für wen die Antwort gilt: Nur dieselbe Person bekommt sie später sofort aus dem Speicher.
        // Mit Sprache, wenn nicht Deutsch: Gespeicherte Antworten (Meldungen) gelten dann nur für dieselbe Sprache.
        ...(method === 'GET' ? { [USER_HEADER]: String(config.user?.id ?? 0) + (locale() === SOURCE_LOCALE ? '' : `:${locale()}`) } : {}),
        [LOCALE_HEADER]: locale(),
        ...(staleOk ? { [STALE_OK_HEADER]: '1' } : {}),
        ...(prefetch ? { [PREFETCH_HEADER]: '1' } : {}),
        ...(sentToken ? { [config.csrf.header]: sentToken } : {}),
        ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
        // Vorschau (Issue #63): bei jeder Anfrage, der Server wendet dann die Rechte der Rolle an.
        ...(previewRole() ? { [PREVIEW_HEADER]: previewRole()! } : {}),
      },
      body: body !== undefined ? JSON.stringify(body) : undefined,
    });
  } catch {
    if (abort?.signal.aborted) {
      if (!silent) noteError('Keine Antwort vom Server');
      throw new ApiError(NO_ANSWER, 0, 'timeout');
    }
    if (!path.startsWith('/reports') && !silent) noteError('Keine Verbindung zum Server');
    // Bei Änderungen sagen, dass nichts gespeichert ist (Offline-Prüfung): Die Eingaben stehen noch in der Ansicht.
    throw new ApiError(method === 'GET' ? t('Keine Verbindung. Bitte später erneut versuchen.') : OFFLINE_NOT_SAVED, 0);
  } finally {
    if (timer) clearTimeout(timer);
  }
  // Gespeicherte Version statt einer Antwort aus dem Netz (schlechte Verbindung): Hinweis oben (connection.ts).
  if (method === 'GET') noteResponse(res.headers);
  // Eigene Änderung (auch eine abgelehnte könnte etwas geändert haben): zwischengespeicherte Daten verwerfen.
  // Ausnahmen ohne Änderung an den angezeigten Daten: die Abfrage des Push-Status beim Start und Vorschauen ({preview: true},
  // z. B. die Frist für Ehemalige vor dem Speichern).
  // Ebenso „gelesen“ am Brett (Issue #576): läuft beim Lesen im Hintergrund.
  const readOnly = path.endsWith('/push/status') || path === '/board/read' || (body as { preview?: unknown } | undefined)?.preview === true;
  if (method !== 'GET' && !readOnly) dataCache.clear();

  const data = await res.json().catch(() => null);

  if (res.status === 403 && retry && CSRF_ERRORS.includes(data?.code)) {
    // Hat eine andere Anfrage das Token inzwischen erneuert, gleich damit noch einmal; sonst gemeinsam ein neues holen.
    if (csrfState.token() === sentToken) await refreshCsrf(quiet);
    return requestFull<T>(method, path, body, query, false, quiet, silent, timeoutMs);
  }
  if (res.status === 401 && config.user && !quiet) {
    sessionExpired();
  }
  // Wartungsmodus wurde eingeschaltet, während die App offen ist: Wartungsseite zeigen.
  if (res.status === 503 && data?.code === 'maintenance') {
    applyMaintenance({ on: true, reason: String(data.reason ?? ''), since: config.maintenance?.since ?? 0 });
  }
  // Angekommen: Eingaben in Formularen gelten als gespeichert (unsaved.ts).
  if (res.ok && method !== 'GET' && !readOnly && !silent) markSaved();
  if (!res.ok) {
    const message: string = data?.message ?? t('Fehler {status}', { status: res.status });
    // Für „Fehler melden“ (Issue #64); Fehler des Formulars selbst nicht.
    if (!path.startsWith('/reports') && !silent) noteError(`${message} (HTTP ${res.status}${data?.code ? `, ${data.code}` : ''})`);
    throw new ApiError(message, res.status, data?.code ?? '');
  }
  return { data: data as T, headers: res.headers };
}

/**
 * Vorschau „App als Rolle ansehen“ (Issue #63) vor dem Start der App: Ist in diesem Tab eine gewählt, die Konfiguration
 * mit den Rechten der Rolle holen und übernehmen (die mit der Seite gelieferte ist die des Admins). Bestätigt der Server
 * sie nicht (kein Admin mehr, Rolle gelöscht, offline), endet die Vorschau; zurück kommt dann ein Hinweis.
 */
export async function preparePreview(): Promise<string | null> {
  if (!previewRole() || !config) return null;
  try {
    const next = await request<AppConfig>('GET', '/config');
    if (!next.preview) {
      stopPreview();
      return t('Die Vorschau wurde beendet.');
    }
    // Bereiche im selben Objekt ändern: Teile der App halten es fest (z. B. App.tsx).
    const { features, ...rest } = next;
    Object.assign(config.features, features);
    Object.assign(config, rest);
    return null;
  } catch {
    stopPreview();
    return t('Die Vorschau braucht eine Internetverbindung und wurde beendet.');
  }
}

/**
 * POST an die API als fertige Anfrage für das Hochladen im Hintergrund (uploadQueue.ts): gleiche Kopfzeilen wie
 * requestFull, der Inhalt (JSON) in Teilen, damit große Dateien nicht noch einmal als eine Zeichenkette entstehen.
 * query: zusätzliche Parameter in der Adresse (der Server beachtet sie nicht; der Service Worker erkennt daran, zu
 * welcher Datei die Antwort gehört, denn eigene Kopfzeilen behält der Browser dort nicht).
 */
export async function backgroundRequest(path: string, body: BlobPart[], query: Record<string, string> = {}): Promise<Request> {
  if (!config) throw new ApiError(t('Die App muss über ihre Adresse auf der Webseite geöffnet werden.'), 0);
  await csrfState.ready();
  const token = csrfState.token();
  return new Request(url(path, query), {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      [LOCALE_HEADER]: locale(),
      ...(token ? { [config.csrf.header]: token } : {}),
    },
    body: new Blob(body, { type: 'application/json' }),
  });
}

/** Was der Service Worker braucht, um nach dem Hochladen im Hintergrund selbst noch Anfragen zu schicken. */
export function backgroundApi(): { apiBase: string; csrfHeader: string; csrfToken: string; refreshUrl: string; locale: string } | null {
  if (!config) return null;
  return {
    apiBase: new URL(config.apiBase, location.href).href,
    csrfHeader: config.csrf.header,
    csrfToken: csrfState.token() ?? '',
    refreshUrl: new URL(config.csrf.refreshUrl, location.href).href,
    locale: locale(),
  };
}

async function request<T>(method: string, path: string, body?: unknown, query?: Record<string, string>): Promise<T> {
  return (await requestFull<T>(method, path, body, query)).data;
}

/** Änderung, die die App bei einem Fehler vormerkt und später gefahrlos noch einmal sendet: mit Zeitlimit. */
async function requestRepeatable<T>(method: string, path: string, body?: unknown): Promise<T> {
  return (await requestFull<T>(method, path, body, undefined, true, false, background > 0, WRITE_TIMEOUT_MS)).data;
}

export const api = {
  me: () => request<Me>('GET', '/me'),
  myPoints: () => request<PointEntry[]>('GET', '/me/points'),
  myPenalties: () => request<Penalty[]>('GET', '/me/penalties'),
  calendar: () => request<CalendarEvent[]>('GET', '/calendar'),
  /** decidedAt: wann offline getippt (ISO 8601); dann gilt die Antwort auch nach dem Ende der Frist */
  /** guests: Zahl der Begleitpersonen; ohne bleibt die bisherige */
  respondEvent: (id: string, status: ResponseStatus, note: string, decidedAt?: string, guests?: number) =>
    requestRepeatable<CalendarEvent>('PUT', `/calendar/${encodeURIComponent(id)}/response`, {
      status,
      note,
      ...(decidedAt ? { decided_at: decidedAt } : {}),
      ...(guests !== undefined ? { guests } : {}),
    }),
  /** Begleitung erlauben und Plätze begrenzen (null: unbegrenzt), Issue #573 */
  setEventPlaces: (id: string, guests: boolean, capacity: number | null) =>
    request<CalendarEvent>('PUT', `/calendar/${encodeURIComponent(id)}/places`, { guests: guests ? '1' : '0', capacity }),
  withdrawResponse: (id: string, decidedAt?: string) =>
    requestRepeatable<CalendarEvent>(
      'DELETE',
      `/calendar/${encodeURIComponent(id)}/response`,
      decidedAt ? { decided_at: decidedAt } : undefined,
    ),
  eventResponses: (id: string) => request<EventResponseOverview>('GET', `/calendar/${encodeURIComponent(id)}/responses`),
  setKindsOfEvent: (id: string, kinds: string[]) =>
    request<{ id: string; kind: string | null; kinds?: string[] }>('PUT', `/calendar/${encodeURIComponent(id)}/kind`, { kinds }),
  respondFor: (id: string, userId: number, status: ResponseStatus | null) =>
    request<{ user_id: number; status: ResponseStatus | null; note: string }>(
      'PUT',
      `/calendar/${encodeURIComponent(id)}/responses/${userId}`,
      { status },
    ),

  /** code: Einmalcode, wenn der Server mit second_factor_required antwortet */
  login: (username: string, password: string, remember: boolean, code?: string) =>
    request<AppConfig>('POST', '/auth/login', { username, password, remember, ...(code ? { code } : {}) }),
  // Mit leerem JSON-Inhalt: Die eigenständige Version verlangt ihn bei Anfragen ohne Sitzung.
  logout: () => request<{ logged_out: boolean }>('POST', '/auth/logout', {}),

  events: () => request<PublicEvent[]>('GET', '/events'),
  /** Zum Bearbeiten (manage_events): deutsch, mit den Fassungen unter translations */
  eventsSource: () => request<PublicEvent[]>('GET', '/events?source=1'),
  createEvent: (data: EventInput) => request<PublicEvent>('POST', '/events', data),
  updateEvent: (id: number, data: EventInput) => request<PublicEvent>('PATCH', `/events/${id}`, data),
  deleteEvent: (id: number) => request<{ deleted: boolean }>('DELETE', `/events/${id}`),
  // Interner Kalender in der App (Quelle „In der App“, manage_calendar): gleiche Felder wie die öffentlichen Termine
  calendarEntries: () => request<PublicEvent[]>('GET', '/calendar/entries'),
  createCalendarEntry: (data: EventInput) => request<PublicEvent>('POST', '/calendar/entries', data),
  updateCalendarEntry: (id: number, data: EventInput) => request<PublicEvent>('PATCH', `/calendar/entries/${id}`, data),
  deleteCalendarEntry: (id: number) => request<{ deleted: boolean }>('DELETE', `/calendar/entries/${id}`),

  news: async (page = 1) => {
    const { data, headers } = await requestFull<NewsItem[]>('GET', '/news', undefined, { page: String(page) });
    return { items: data, totalPages: Number(headers.get('X-Total-Pages') ?? 1) };
  },
  newsItem: (id: string) => request<NewsItem>('GET', `/news/${encodeURIComponent(id)}`),
  /** Zum Bearbeiten: deutsche Fassung und die Fassungen je weiterer Sprache */
  newsSource: (id: string) => request<NewsItem>('GET', `/news/${encodeURIComponent(id)}?source=1`),
  createNews: (data: NewsInput) => request<NewsItem>('POST', '/news', data),
  updateNews: (id: string, data: NewsInput) => request<NewsItem>('PATCH', `/news/${encodeURIComponent(id)}`, data),
  deleteNews: (id: string) => request<{ deleted: boolean }>('DELETE', `/news/${encodeURIComponent(id)}`),

  gallery: () => request<{ years: GalleryYear[] }>('GET', '/gallery'),
  galleryAlbum: (id: number) => request<GalleryAlbum>('GET', `/gallery/${id}`),

  catalog: (all = false) => request<CatalogItem[]>('GET', '/catalog', undefined, all ? { all: '1' } : undefined),
  createCatalogItem: (title: string, points: number) => request<CatalogItem>('POST', '/catalog', { title, points }),
  updateCatalogItem: (id: number, data: Partial<Pick<CatalogItem, 'title' | 'points' | 'active' | 'sort'>>) =>
    request<CatalogItem>('PATCH', `/catalog/${id}`, data),
  /** Reihenfolge des ganzen Katalogs (alle IDs, auch inaktive); Antwort: der Katalog mit inaktiven (Issue #176) */
  reorderCatalog: (ids: number[]) => request<CatalogItem[]>('PUT', '/catalog/order', { ids }),

  directory: () => request<DirectoryEntry[]>('GET', '/directory'),
  /** Anzahl je Gruppe in dieser Liste (wie in der Anwesenheit), nur die Summen; fehlt bei älteren Servern (404). */
  directoryCounts: () => request<{ group: Level; count: number }[]>('GET', '/directory/counts'),
  /** Ehemalige für den Tab neben den Ämtern (öffentlich wie die Liste) */
  directoryFormer: () => request<DirectoryFormerEntry[]>('GET', '/directory/former'),
  members: (all = false, candidates = false) =>
    request<MemberSummary[]>('GET', '/members', undefined, {
      ...(all ? { all: '1' } : {}),
      ...(candidates ? { candidates: '1' } : {}),
    }),
  /** Zum Mitglied machen (wer Mitglieder anlegen darf; nur aus Rollen, die das erlauben, z. B. Anwärter). */
  promote: (id: number) => request<{ id: number; level: Level }>('POST', `/members/${id}/promote`),
  /** Anwärter mit Stand der Voraussetzung (create_users). */
  admissions: () => request<Admission[]>('GET', '/admissions'),
  /** Eigener Stand als Anwärter (null, wenn man keiner ist) */
  myAdmission: () => request<{ admission: Admission | null }>('GET', '/me/admission'),
  /** Als Mitglied aufnehmen: Grundrolle → Mitglied bzw. Anwärter-Zusatzrolle entfernen; Eintritt = heute, wenn leer. */
  admit: (id: number) =>
    request<{ id: number; level: Level; extra_roles: Level[]; join_date: string | null }>('POST', `/members/${id}/admit`),
  /** „Anwärter seit“ ändern (TT.MM.JJJJ, leer = unbekannt). */
  setCandidateSince: (id: number, since: string) => request<Admission>('PUT', `/members/${id}/candidate-since`, { since }),
  setRole: (id: number, level: Level) =>
    request<{ id: number; level: Level; extra_roles: Level[] }>('PATCH', `/members/${id}/role`, { level }),
  setExtraRoles: (id: number, extra_roles: Level[]) =>
    request<{ id: number; level: Level; extra_roles: Level[] }>('PATCH', `/members/${id}/role`, { extra_roles }),
  member: (id: number) => request<MemberDetail>('GET', `/members/${id}`),
  /** Mehrere Personen auf einmal (höchstens 25, Vorladen beim Blättern); unbekannte fehlen in der Antwort. */
  memberDetails: (ids: number[]) => request<MemberDetail[]>('GET', '/members/details', undefined, { ids: ids.join(',') }),
  /** Rechte einer Person zusätzlich zur Rolle geben bzw. entziehen; leere Listen: wie die Rolle. */
  setRights: (id: number, grant: Capability[], revoke: Capability[]) =>
    request<MemberRights>('PUT', `/members/${id}/rights`, { grant, revoke }),
  /** Neues Startpasswort; bei einem Mitglied ohne Zugang „Zugang einrichten“ (danach hat es einen). */
  resetPassword: (id: number) => request<{ password: string; username?: string }>('POST', `/members/${id}/password`),
  /** Ändert das eigene Passwort; danach gilt eine neue Sitzung, daher Token erneuern. */
  changePassword: async (current_password: string, new_password: string) => {
    await request<{ changed: boolean }>('POST', '/me/password', { current_password, new_password });
    // fresh: keine Anfrage übernehmen, die noch mit der alten Sitzung losging (csrfToken.ts, refresh).
    await refreshCsrf(false, true);
  },
  createUsers: (level: Level, people: NewPerson[], extraRoles: Level[] = []) =>
    request<BulkResult[]>('POST', '/users/bulk', { level, people, ...(extraRoles.length > 0 ? { extra_roles: extraRoles } : {}) }),
  account: (id: number) => request<AccountProfile>('GET', `/members/${id}/account`),
  /** Eigene E-Mail-Adresse, Handynummer und Adresse; eine neue E-Mail-Adresse nur mit dem aktuellen Passwort. */
  ownAccount: () => request<OwnAccount>('GET', '/me/account'),
  /** Eigenes Konto löschen; danach ist die Sitzung beendet. */
  deleteOwnAccount: (current_password: string) => request<{ deleted: boolean }>('POST', '/me/account/delete', { current_password }),
  updateOwnAccount: (data: { email: string; phone: string; address: Address | null; current_password?: string }) =>
    request<OwnAccount>('PATCH', '/me/account', data),
  /** Persönliche Angaben einer anderen Person ändern (manage_personal); was fehlt, bleibt. */
  updatePersonal: (id: number, data: { email?: string; phone?: string; address?: Address | null; current_password?: string }) =>
    request<PersonalInfo>('PUT', `/members/${id}/personal`, data),
  updateAccount: (
    id: number,
    data: Partial<PersonName> & { email?: string; phone?: string; username?: string; current_password?: string },
  ) => request<AccountProfile>('PATCH', `/members/${id}/account`, data),
  deleteAccount: (id: number) => request<{ deleted: boolean }>('DELETE', `/members/${id}`),
  formerMembers: () => request<FormerMember[]>('GET', '/members/former'),
  passiveMembers: () => request<PassiveList>('GET', '/passive-members'),
  createPassive: (data: PassiveInput) => request<PassiveMember>('POST', '/passive-members', data),
  updatePassive: (id: number, data: PassiveInput) => request<PassiveMember>('PATCH', `/passive-members/${id}`, data),
  deletePassive: (id: number) => request<{ deleted: boolean }>('DELETE', `/passive-members/${id}`),
  myPassives: () => request<PassiveMember[]>('GET', '/me/passive-members'),
  addPassivePayment: (passiveId: number, data: { year: number; amount_cents: number; paid_on: string; method: string }) =>
    request<PassivePayment>('POST', `/passive-members/${passiveId}/payments`, data),
  updatePassivePayment: (id: number, data: { year?: number; amount_cents?: number; paid_on?: string; method?: string }) =>
    request<PassivePayment>('PATCH', `/passive-payments/${id}`, data),
  deletePassivePayment: (id: number) => request<{ deleted: boolean }>('DELETE', `/passive-payments/${id}`),
  updatePassiveSettings: (data: Partial<PassiveSettings>) => request<PassiveSettings>('PATCH', '/passive-members/settings', data),
  importPassives: (data: PassiveImportInput) => request<PassiveImportResult>('POST', '/passive-members/import', data),
  markFormer: (id: number, data: FormerInput) => request<FormerInfo & { offices_ended: number }>('PUT', `/members/${id}/former`, data),
  formerOfficesPreview: (id: number, leftOn: string) =>
    request<FormerOfficesPreview>('GET', `/members/${id}/former/offices`, undefined, { left_on: leftOn }),
  updateFormer: (id: number, data: FormerInput) => request<FormerInfo>('PATCH', `/members/${id}/former`, data),
  reactivate: (id: number) => request<{ id: number; level: Level; extra_roles: Level[] }>('DELETE', `/members/${id}/former`),
  createFormer: (data: PersonName & FormerInput & { birthday?: string; photo?: EncodedFile; guest_hidden?: boolean }) =>
    request<CreatedFormer>('POST', '/members/former', data),
  importFormer: (csv: string, apply: boolean) => request<FormerImportResult>('POST', '/members/former/import', { csv, apply }),
  importMembers: (csv: string, apply: boolean) => request<MemberImportResult>('POST', '/members/import', { csv, apply }),
  createUser: (
    data: PersonName & {
      username?: string;
      email?: string;
      phone?: string;
      address?: Address | null;
      level?: Level;
      initial_points?: number;
      initial_points_date?: string;
      rank_id?: number;
      birthday?: string;
      photo?: EncodedFile;
      /** Ohne Zugang anlegen: kein Startpasswort, später „Zugang einrichten“ oder mit einer Anfrage verbinden */
      no_access?: boolean;
      /** Für Gäste ausblenden (ohne: sichtbar) */
      guest_hidden?: boolean;
      /** Zusatzrollen (nur mit promote_users und Rollen, die man vergeben darf) */
      extra_roles?: Level[];
    },
  ) => request<CreatedUser>('POST', '/users', data),
  /** Foto eines Mitglieds hochladen bzw. ersetzen (vorher mit preparePhoto verkleinert). */
  uploadMemberPhoto: (id: number, file: EncodedFile) => request<{ photo_url: string | null }>('PUT', `/members/${id}/photo`, { file }),
  removeMemberPhoto: (id: number) => request<{ photo_url: null }>('DELETE', `/members/${id}/photo`),

  /** „Für Gäste ausblenden“: hidden true blendet die Person für Gäste aus */
  setGuestHidden: (id: number, hidden: boolean) => request<{ guest_hidden: boolean }>('PUT', `/members/${id}/guest-hidden`, { hidden }),
  setGuestHiddenMany: (ids: number[], hidden: boolean) => request<{ updated: number }>('PUT', '/members/guest-hidden', { ids, hidden }),

  // Dienstgrade (Issue #9)
  ranks: (all = false) => request<Rank[]>('GET', '/ranks', undefined, all ? { all: '1' } : undefined),
  createRank: (data: { title: string; min_points?: number | null }) => request<Rank>('POST', '/ranks', data),
  updateRank: (id: number, data: { title?: string; min_points?: number | null; active?: boolean }) =>
    request<Rank>('PATCH', `/ranks/${id}`, data),
  deleteRank: (id: number) => request<{ deleted: boolean }>('DELETE', `/ranks/${id}`),
  reorderRanks: (ids: number[]) => request<Rank[]>('PUT', '/ranks/order', { ids }),
  /** date: Tag des Wechsels (JJJJ-MM-TT); leer = heute. */
  setMemberRank: (id: number, rank_id: number | null, reason: string, date?: string) =>
    request<RankStatus>('PUT', `/members/${id}/rank`, { rank_id, reason, ...(date ? { date } : {}) }),
  /** Datum eines Eintrags im Verlauf nachträglich ändern (JJJJ-MM-TT); liefert den neuen Verlauf. */
  setRankHistoryDate: (memberId: number, entryId: number, date: string) =>
    request<RankHistoryEntry[]>('PATCH', `/members/${memberId}/rank-history/${entryId}`, { date }),
  /** Neuen Dienstgrad eines Eintrags im Verlauf ändern (null = kein); beim neuesten auch den aktuellen. */
  setRankHistoryRank: (memberId: number, entryId: number, rank_id: number | null) =>
    request<{ rank: RankStatus; history: RankHistoryEntry[] }>('PUT', `/members/${memberId}/rank-history/${entryId}/rank`, { rank_id }),
  /** Eintrag im Verlauf löschen; beim neuesten gilt wieder der Dienstgrad davor. */
  deleteRankHistoryEntry: (memberId: number, entryId: number) =>
    request<{ rank: RankStatus; history: RankHistoryEntry[] }>('DELETE', `/members/${memberId}/rank-history/${entryId}`),
  promotions: () => request<Promotion[]>('GET', '/promotions'),
  /** Abzeichen hochladen; bei SVG optional eine PNG-Fassung (Base64) für Benachrichtigungen. */
  uploadRankBadge: async (id: number, file: File, png?: string | null) =>
    request<Rank>('POST', `/ranks/${id}/badge`, { file: await encodeFile(file), ...(png ? { png } : {}) }),
  removeRankBadge: (id: number) => request<Rank>('DELETE', `/ranks/${id}/badge`),
  myRank: () => request<RankStatus & { ranks: Rank[]; history: RankHistoryEntry[] }>('GET', '/me/rank'),

  // Dokumente (Issue #2)
  documents: () => request<DocumentsResponse>('GET', '/documents'),
  /** Zum Bearbeiten (manage_documents): deutsche Namen, dazu translations */
  documentsSource: () => request<DocumentsResponse>('GET', '/documents?source=1'),
  /** text: aus der Datei gelesen (docText.ts), für die Suche */
  createDocument: async (file: File, meta: DocumentMeta, text?: string) =>
    request<DocumentInfo>('POST', '/documents', { ...meta, file: await encodeFile(file), text }),
  updateDocument: (id: number, meta: Partial<DocumentMeta>) => request<DocumentInfo>('PATCH', `/documents/${id}`, meta),
  replaceDocumentFile: async (id: number, file: File, text?: string) =>
    request<DocumentInfo>('POST', `/documents/${id}/file`, { file: await encodeFile(file), text }),
  /** Text der Dateien für die Suche (nur sichtbare Dokumente); die App lädt ihn erst beim Suchen */
  documentTexts: () => request<DocumentText[]>('GET', '/documents/texts'),
  /** Text einer älteren Datei nachtragen (nur zur genannten Fassung) */
  setDocumentText: (id: number, text: string, version: string) =>
    request<{ id: number; version: string; saved: boolean }>('PUT', `/documents/${id}/text`, { text, version }),
  deleteDocument: (id: number) => request<{ deleted: boolean }>('DELETE', `/documents/${id}`),
  createDocCategory: (title: string) => request<DocCategory>('POST', '/document-categories', { title }),
  /** title null: nur translations ändern */
  updateDocCategory: (id: number, title: string | null, translations?: TitleTranslations) =>
    request<DocCategory>('PATCH', `/document-categories/${id}`, title === null ? { translations } : { title, translations }),
  deleteDocCategory: (id: number) => request<{ deleted: boolean }>('DELETE', `/document-categories/${id}`),
  reorderDocCategories: (ids: number[]) => request<DocCategory[]>('PUT', '/document-categories/order', { ids }),

  // Schwarzes Brett (Issue #5, #172)
  board: () => request<{ items: BoardItem[] }>('GET', '/board'),
  postBoard: (input: BoardInput) => request<BoardMessage>('POST', '/board', input),
  updateBoard: (
    id: number,
    changes: Partial<
      Pick<
        BoardInput,
        'title' | 'blocks' | 'text' | 'expires_at' | 'audience' | 'audience_ids' | 'attachments' | 'translations' | 'reminder_hours'
      >
    >,
  ) => request<BoardMessage>('PATCH', `/board/${id}`, changes),
  /** mit Kompanien oder Personen: Zahl der Empfänger einer Nachricht nur für diese */
  boardMailInfo: (audience?: BoardAudience, ids: number[] = []) =>
    request<BoardMailInfo>(
      'GET',
      '/board/mail',
      undefined,
      audience === 'company' || audience === 'person' ? { audience, audience_ids: ids.join(',') } : undefined,
    ),
  boardAudiences: () => request<BoardAudiences>('GET', '/board/audiences'),
  boardHistory: (id: number) => request<BoardHistory>('GET', `/board/${id}/history`),
  /** Lesebestätigung (Issue #576): ganz gesehene Nachrichten melden; wer gelesen hat (Verfasser und post_board) */
  markBoardRead: async (ids: number[]) =>
    (await requestFull<{ marked: number }>('POST', '/board/read', { ids }, undefined, true, true, true, WRITE_TIMEOUT_MS)).data,
  boardReaders: (id: number) => request<BoardReaders>('GET', `/board/${id}/reads`),
  boardEnded: () => request<{ items: BoardEnded[]; keep_days: number }>('GET', '/board/history'),
  // E-Mails aus der Verwaltung (send_mail)
  mailOptions: () => request<MailOptions>('GET', '/mails/options'),
  mailPreview: (selection: Record<MailField, MailSelection>) => request<MailPreview>('POST', '/mails/preview', selection),
  sendMail: (input: { subject: string; text: string; attachments: string[] } & Record<MailField, MailSelection>) =>
    request<MailDetail>('POST', '/mails', input),
  // Dateianhänge (Schwarzes Brett, E-Mails)
  attachmentLimits: () => request<{ max_bytes: number }>('GET', '/attachments/limits'),
  uploadAttachment: async (file: File) => request<Attachment>('POST', '/attachments', { file: await encodeFile(file) }),
  mails: () => request<{ items: MailListItem[]; keep_days: number }>('GET', '/mails'),
  mail: (id: number) => request<MailDetail>('GET', `/mails/${id}`),
  createMailGroup: (input: MailGroupInput) => request<MailGroup[]>('POST', '/mails/groups', input),
  updateMailGroup: (key: string, input: MailGroupInput) => request<MailGroup[]>('PATCH', `/mails/groups/${encodeURIComponent(key)}`, input),
  deleteMailGroup: (key: string) => request<MailGroup[]>('DELETE', `/mails/groups/${encodeURIComponent(key)}`),
  // Formatierte Inhalte (Issue #172): Bilder, Signatur, Mails vom Brett
  richImageLimits: () => request<RichImageLimits>('GET', '/rich-images/limits'),
  uploadRichImage: async (file: File) => request<RichImage>('POST', '/rich-images', { file: await encodeFile(file) }),
  signature: () => request<{ signature: Signature | null }>('GET', '/me/signature'),
  saveSignature: (content: string) => request<{ signature: Signature | null }>('PUT', '/me/signature', { content }),
  deleteSignature: () => request<{ signature: null }>('DELETE', '/me/signature'),
  mailPreference: () => request<MailPreference>('GET', '/me/mail'),
  setMailPreference: (board: boolean) => request<MailPreference>('PUT', '/me/mail', { board }),
  setNotificationMails: (types: PushType[]) => request<MailPreference>('PUT', '/me/mail/notifications', { types }),
  polls: () => request<Poll[]>('GET', '/polls'),
  poll: (id: number) => request<Poll>('GET', `/polls/${id}`),
  createPoll: (data: PollInput) => request<Poll>('POST', '/polls', data),
  updatePoll: (id: number, data: PollInput) => request<Poll>('PATCH', `/polls/${id}`, data),
  closePoll: (id: number) => request<Poll>('POST', `/polls/${id}/close`, {}),
  deletePoll: (id: number) => request<{ deleted: boolean }>('DELETE', `/polls/${id}`),
  vote: (id: number, answer: { option_ids?: number[]; text?: string }) => request<Poll>('PUT', `/polls/${id}/vote`, answer),
  withdrawVote: (id: number) => request<Poll>('DELETE', `/polls/${id}/vote`),
  deleteBoard: (id: number) => request<{ deleted: boolean }>('DELETE', `/board/${id}`),

  // Geburtstage (Issue #1)
  birthdays: (days?: number) =>
    request<BirthdayEntry[]>('GET', '/birthdays', undefined, days === undefined ? undefined : { days: String(days) }),
  myBirthday: () => request<{ birthday: Birthday | null }>('GET', '/me/birthday'),
  saveMyBirthday: (data: BirthdayInput) => request<{ birthday: Birthday | null }>('PUT', '/me/birthday', data),
  deleteMyBirthday: () => request<{ birthday: null }>('DELETE', '/me/birthday'),
  setMemberBirthday: (id: number, data: { month: number; day: number; year: number | null }) =>
    request<{ birthday: Birthday | null }>('PUT', `/members/${id}/birthday`, data),
  deleteMemberBirthday: (id: number) => request<{ birthday: null }>('DELETE', `/members/${id}/birthday`),
  myJoinYear: () => request<{ join_year: JoinYear | null }>('GET', '/me/join-year'),
  /** Eigene Anordnung der Kacheln einer Seite für eine Spaltenzahl (tiles.tsx) */
  saveTiles: (page: string, cols: number, tiles: TilePlace[]) =>
    request<{ page: string; layouts: TileLayouts }>('PUT', '/me/tiles', { page, cols, tiles }),
  /** Sprache am Konto (Plan „Mehrsprachigkeit“); null löscht die Wahl */
  setMyLocale: (l: Locale | null) => request<{ locale: Locale | null }>('PUT', '/me/locale', { locale: l }),
  /**
   * Fassung eines Inhalts in einer Sprache über die Route des Inhalts (Einstellungen → Sprachen → Übersetzungen): fields
   * wie im Editor (title, location, description bzw. bei Umfragen options als Liste); bei Kategorien geht der deutsche
   * Name mit (title), weil die Route ihn verlangt.
   */
  saveContentTranslation: (kind: ContentKind, id: string, lang: Locale, fields: Record<string, string | string[]>, title: string) => {
    const translations = { [lang]: fields };
    const path: Record<ContentKind, string> = {
      event: `/events/${id}`,
      calendar_entry: `/calendar/entries/${id}`,
      poll: `/polls/${id}`,
      document: `/documents/${id}`,
      document_category: `/document-categories/${id}`,
      album: `/admin/gallery/albums/${id}`,
    };
    return request<unknown>('PATCH', path[kind], kind === 'document_category' ? { title, translations } : { translations });
  },
  /** Alle übersetzbaren Namen mit Text der Basissprache (Einstellungen → Sprachen → Übersetzungen) */
  translationOverview: (lang: Locale) => request<TranslationOverview>('GET', '/admin/translations', undefined, { locale: lang }),
  /** Eigene Namen in einer weiteren Sprache (Einrichten auf …); text '' löscht die Übersetzung */
  saveTranslations: (locale: Locale, items: { kind: NameKind; ref: string; field?: string; text: string }[]) =>
    request<{ translations: NameTranslations | [] }>('PUT', '/admin/translations', { locale, items }),
  resetTiles: (page: string) => request<{ page: string; layouts: TileLayouts }>('DELETE', '/me/tiles', undefined, { page }),
  /** Vorgabe für alle (manage_settings) */
  saveTileDefault: (page: string, cols: number, tiles: TilePlace[]) =>
    request<{ page: string; layouts: TileLayouts }>('PUT', '/admin/tiles', { page, cols, tiles }),
  resetTileDefault: (page: string) => request<{ page: string; layouts: TileLayouts }>('DELETE', '/admin/tiles', undefined, { page }),
  setMemberJoinYear: (id: number, date: string) => request<{ join_year: JoinYear | null }>('PUT', `/members/${id}/join-year`, { date }),
  deleteMemberJoinYear: (id: number) => request<{ join_year: null }>('DELETE', `/members/${id}/join-year`),

  // Inventar (Issue #6)
  inventory: () => request<InventoryItem[]>('GET', '/inventory'),
  inventoryLocations: () => request<string[]>('GET', '/inventory/locations'),
  inventoryMaterials: () => request<InventoryMaterial[]>('GET', '/inventory/materials'),
  updateInventoryMaterial: (id: number, data: { title?: string; unit?: string; category?: string; reason?: string }) =>
    request<InventoryMaterial>('PATCH', `/inventory/materials/${id}`, data),
  deleteInventoryMaterial: (id: number, reason: string) =>
    request<{ deleted: boolean }>('DELETE', `/inventory/materials/${id}`, { reason }),
  /** Verlauf aller Einträge bzw. eines Eintrags, neueste zuerst; before: nächste Seite (ältere als diese ID). */
  inventoryLog: (itemId?: number, before?: number) =>
    request<InventoryLogEntry[]>(
      'GET',
      itemId === undefined ? '/inventory/log' : `/inventory/${itemId}/log`,
      undefined,
      before === undefined ? undefined : { before: String(before) },
    ),
  createInventory: (data: InventoryInput) => request<InventoryItem>('POST', '/inventory', data),
  updateInventory: (id: number, data: InventoryInput & { adjust?: number }) => request<InventoryItem>('PATCH', `/inventory/${id}`, data),
  deleteInventory: (id: number, reason: string) => request<{ deleted: boolean }>('DELETE', `/inventory/${id}`, { reason }),
  moveInventory: (id: number, data: { quantity: number | string; location: string; reason?: string }) =>
    request<{ source: InventoryItem | null; target: InventoryItem }>('POST', `/inventory/${id}/move`, data),
  // Ausrüstung je Mitglied (Issue #575)
  inventoryIssues: () => request<InventoryIssue[]>('GET', '/inventory/issues'),
  inventoryRecipients: () => request<{ id: number; name: string }[]>('GET', '/inventory/recipients'),
  issueInventory: (id: number, data: { user_id: number; quantity: number | string; date?: string; note?: string; reason?: string }) =>
    request<{ item: InventoryItem; issue: InventoryIssue }>('POST', `/inventory/${id}/issue`, data),
  returnInventoryIssue: (id: number, data: { quantity?: number | string; location?: string; reason?: string }) =>
    request<{ item: InventoryItem; issue: InventoryIssue | null }>('POST', `/inventory/issues/${id}/return`, data),
  memberEquipment: (id: number) => request<InventoryIssue[]>('GET', `/members/${id}/equipment`),
  myEquipment: () => request<InventoryIssue[]>('GET', '/me/equipment'),
  inventoryReservations: () => request<InventoryReservation[]>('GET', '/inventory/reservations'),
  inventoryAvailability: (materialId: number, from: string, to: string, exclude?: number) =>
    request<{ material_id: number; title: string; unit: string | null; stock: number; free: number }>(
      'GET',
      '/inventory/availability',
      undefined,
      { material_id: String(materialId), from, to, ...(exclude === undefined ? {} : { exclude: String(exclude) }) },
    ),
  createInventoryReservation: (data: InventoryReservationInput) => request<InventoryReservation>('POST', '/inventory/reservations', data),
  updateInventoryReservation: (id: number, data: InventoryReservationInput) =>
    request<InventoryReservation>('PATCH', `/inventory/reservations/${id}`, data),
  cancelInventoryReservation: (id: number) => request<InventoryReservation>('POST', `/inventory/reservations/${id}/cancel`),
  issueInventoryReservation: (
    id: number,
    data: { parts: { item_id: number; quantity: number | string }[]; note?: string; reason?: string },
  ) => request<InventoryReservation>('POST', `/inventory/reservations/${id}/issue`, data),
  memberInventoryReservations: (id: number) => request<InventoryReservation[]>('GET', `/members/${id}/inventory-reservations`),
  myInventoryReservations: () => request<InventoryReservation[]>('GET', '/me/inventory-reservations'),

  // Anwesenheit (Issue #21)
  attendanceLists: () => request<AttendanceSummary[]>('GET', '/attendance'),
  attendanceEvents: () => request<AttendanceEvent[]>('GET', '/attendance/events'),
  attendance: (id: number) => request<AttendanceDetail>('GET', `/attendance/${id}`),
  saveAttendance: (data: AttendanceInput) => requestRepeatable<AttendanceDetail>('PUT', '/attendance', data),
  setEventKinds: (kinds: string[], hidden: string[]) =>
    request<{ kinds: string[]; hidden?: string[] }>('PUT', '/admin/event-kinds', { kinds, hidden }),
  deleteAttendance: (id: number) => request<{ deleted: boolean }>('DELETE', `/attendance/${id}`),
  myAttendance: () => request<MyAttendance>('GET', '/me/attendance'),
  attendanceGroups: () => request<AttendanceGroup[]>('GET', '/attendance/groups'),
  setAttendanceGroups: (groups: Record<string, string | null>) => request<AttendanceGroup[]>('PUT', '/attendance/groups', { groups }),

  // Titel (Issue #22)
  titles: () => request<Title[]>('GET', '/titles'),
  createTitle: (title: string) => request<Title>('POST', '/titles', { title }),
  updateTitle: (id: number, data: { title?: string; active?: boolean }) => request<Title>('PATCH', `/titles/${id}`, data),
  deleteTitle: (id: number) => request<{ deleted: boolean }>('DELETE', `/titles/${id}`),
  reorderTitles: (ids: number[]) => request<Title[]>('PUT', '/titles/order', { ids }),
  setMemberTitles: (id: number, title_ids: number[]) => request<{ titles: TitleRef[] }>('PUT', `/members/${id}/titles`, { title_ids }),

  // Ämter (Issue #112): Zeitstrahl öffentlich, Pflege mit manage_offices
  offices: () => request<OfficesOverview>('GET', '/offices'),

  // Eigene Seiten (Issue #287)
  pages: () => request<{ pages: PageSummary[] }>('GET', '/pages').then((r) => r.pages),
  page: (id: number) => request<PageDetail>('GET', `/pages/${id}`),
  /** Zum Bearbeiten: deutsche Fassung und die Fassungen je weiterer Sprache */
  pageSource: (id: number) => request<PageDetail>('GET', `/pages/${id}?source=1`),
  /** Der Entwurf, wie er veröffentlicht aussähe (manage_pages) */
  pagePreview: (id: number) => request<PageDetail>('GET', `/pages/${id}?draft=1`),
  /** Zum Bearbeiten: der Entwurf (deutsch), sonst die veröffentlichte Fassung */
  pageDraft: (id: number) => request<PageDetail>('GET', `/pages/${id}?source=1&draft=1`),
  createPage: (data: PageInput) => request<PageDetail>('POST', '/pages', data),
  updatePage: (id: number, data: PageInput) => request<PageDetail>('PATCH', `/pages/${id}`, data),
  deletePage: (id: number) => request<{ deleted: boolean }>('DELETE', `/pages/${id}`),
  reorderPages: (ids: number[]) => request<{ pages: PageSummary[] }>('PUT', '/pages/order', { ids }).then((r) => r.pages),
  // Webseite (Issue #273)
  website: () => request<WebsiteSettings>('GET', '/admin/website'),
  updateWebsite: (data: WebsiteInput) => request<WebsiteSettings>('PATCH', '/admin/website', data),
  installWebsiteEntry: () => request<WebsiteSettings>('POST', '/admin/website/entry'),
  setUpWebsiteAddresses: () => request<WebsiteSettings>('POST', '/admin/website/addresses'),
  // Sponsoren (Issue #279)
  sponsors: () => request<Sponsor[]>('GET', '/sponsors'),
  createSponsor: (data: { name: string; url: string }) => request<Sponsor>('POST', '/sponsors', data),
  updateSponsor: (id: number, data: { name?: string; url?: string }) => request<Sponsor>('PATCH', `/sponsors/${id}`, data),
  deleteSponsor: (id: number) => request<{ deleted: boolean }>('DELETE', `/sponsors/${id}`),
  reorderSponsors: (ids: number[]) => request<Sponsor[]>('PUT', '/sponsors/order', { ids }),
  uploadSponsorLogo: async (id: number, file: File) => request<Sponsor>('POST', `/sponsors/${id}/logo`, { file: await encodeFile(file) }),
  removeSponsorLogo: (id: number) => request<Sponsor>('DELETE', `/sponsors/${id}/logo`),
  // Kompanien (Issue #280)
  companies: () => request<Company[]>('GET', '/companies'),
  createCompany: (data: CompanyInput) => request<Company>('POST', '/companies', data),
  updateCompany: (id: number, data: CompanyInput) => request<Company>('PATCH', `/companies/${id}`, data),
  deleteCompany: (id: number) => request<{ deleted: boolean }>('DELETE', `/companies/${id}`),
  reorderCompanies: (ids: number[]) => request<Company[]>('PUT', '/companies/order', { ids }),
  uploadCompanyLogo: async (id: number, file: File) => request<Company>('POST', `/companies/${id}/logo`, { file: await encodeFile(file) }),
  removeCompanyLogo: (id: number) => request<Company>('DELETE', `/companies/${id}/logo`),
  setCompanyMembers: (id: number, user_ids: number[]) => request<Company>('PUT', `/companies/${id}/members`, { user_ids }),
  setMemberCompanies: (id: number, company_ids: number[]) =>
    request<{ companies: CompanyRef[] }>('PUT', `/members/${id}/companies`, { company_ids }),
  createOfficeGroup: (title: string, singular = '') => request<OfficeGroup>('POST', '/office-groups', { title, singular }),
  updateOfficeGroup: (id: number, title: string, singular: string) =>
    request<OfficeGroup>('PATCH', `/office-groups/${id}`, { title, singular }),
  setOfficeGroupJoint: (id: number, joint_terms: boolean) => request<OfficeGroup>('PATCH', `/office-groups/${id}`, { joint_terms }),
  createOfficeGroupTerm: (groupId: number, input: OfficeGroupTermInput) =>
    request<OfficeGroupTerm>('POST', `/office-groups/${groupId}/terms`, input),
  updateOfficeGroupTerm: (id: number, input: OfficeGroupTermInput) => request<OfficeGroupTerm>('PATCH', `/office-group-terms/${id}`, input),
  deleteOfficeGroupTerm: (id: number) => request<{ deleted: boolean }>('DELETE', `/office-group-terms/${id}`),
  deleteOfficeGroup: (id: number) => request<{ deleted: boolean }>('DELETE', `/office-groups/${id}`),
  reorderOfficeGroups: (ids: number[]) => request<OfficeGroup[]>('PUT', '/office-groups/order', { ids }),
  createOffice: (data: { title: string; group_id: number | null }) => request<Office>('POST', '/offices', data),
  updateOffice: (id: number, data: { title?: string; singular?: string; group_id?: number | null; title_id?: number | null }) =>
    request<Office>('PATCH', `/offices/${id}`, data),
  deleteOffice: (id: number) => request<{ deleted: boolean }>('DELETE', `/offices/${id}`),
  reorderOffices: (ids: number[]) => request<Office[]>('PUT', '/offices/order', { ids }),
  officeTitlePreview: (id: number, titleId: number | null) =>
    request<{ add: { name: string; title: string }[]; remove: { name: string; title: string }[] }>(
      'GET',
      `/offices/${id}/title-preview`,
      undefined,
      titleId === null ? {} : { title_id: String(titleId) },
    ),
  createOfficeTerm: (officeId: number, data: OfficeTermInput) => request<OfficeTerm>('POST', `/offices/${officeId}/terms`, data),
  updateOfficeTerm: (id: number, data: OfficeTermInput) => request<OfficeTerm>('PATCH', `/office-terms/${id}`, data),
  deleteOfficeTerm: (id: number) => request<{ deleted: boolean }>('DELETE', `/office-terms/${id}`),
  importOffices: (csv: string, apply: boolean, link = true) => request<OfficeImportResult>('POST', '/offices/import', { csv, apply, link }),
  /** Freie Namen in Amtszeiten, die zu Mitgliedern oder Ehemaligen passen (nur Vorschläge) */
  officeLinkSuggestions: () => request<OfficeLinkSuggestion[]>('GET', '/offices/link-suggestions'),
  /** Einen freien Namen in allen Amtszeiten mit dem Konto verknüpfen */
  linkOfficeName: (name: string, user_id: number) => request<{ linked: number }>('POST', '/offices/link', { name, user_id }),

  // Listen (Issue #121): ansehen mit view_lists, ändern mit manage_lists
  lists: () => request<PrintListSummary[]>('GET', '/lists'),
  list: (id: number) => request<PrintList>('GET', `/lists/${id}`),
  createList: (data: PrintListInput) => request<PrintList>('POST', '/lists', data),
  saveList: (id: number, data: PrintListInput) => request<PrintList>('PUT', `/lists/${id}`, data),
  copyList: (id: number) => request<PrintList>('POST', `/lists/${id}/copy`),
  deleteList: (id: number) => request<{ deleted: boolean }>('DELETE', `/lists/${id}`),
  syncListMembers: (id: number, apply: boolean) => request<ListSyncResult>('POST', `/lists/${id}/sync-members`, { apply }),
  // Listen zum Ausfüllen (Issue #572): angemeldet; was die Person sieht und ändern darf, prüft der Server
  fillLists: () => request<FillListSummary[]>('GET', '/fill-lists'),
  fillList: (id: number) => request<FillList>('GET', `/fill-lists/${id}`),
  setListCell: (id: number, row: string, column: string, value: string, claim = true) =>
    request<FillList>('PUT', `/lists/${id}/cells`, { row, column, value, claim }),

  // Arbeitsdienste: ansehen und melden (Mitglieder), pflegen (manage_work_duties)
  workDuties: () => request<WorkDuty[]>('GET', '/work-duties'),
  workDutiesManage: () => request<{ upcoming: WorkDuty[]; past: WorkDuty[] }>('GET', '/work-duties/manage'),
  workDutyEvents: () => request<WorkDutyEvent[]>('GET', '/work-duties/events'),
  workDuty: (id: number) => request<WorkDuty>('GET', `/work-duties/${id}`),
  createWorkDuty: (data: WorkDutyInput) => request<WorkDuty>('POST', '/work-duties', data),
  updateWorkDuty: (id: number, data: Partial<WorkDutyInput>) => request<WorkDuty>('PATCH', `/work-duties/${id}`, data),
  deleteWorkDuty: (id: number) => request<{ deleted: boolean }>('DELETE', `/work-duties/${id}`),
  setWorkDutyPeople: (id: number, userIds: number[]) => request<WorkDuty>('PUT', `/work-duties/${id}/people`, { user_ids: userIds }),
  setWorkDutyStatus: (id: number, userId: number, status: WorkDutyStatus | null) =>
    request<WorkDuty>('PUT', `/work-duties/${id}/status`, { user_id: userId, status }),
  signUpWorkDuty: (id: number) => request<WorkDuty>('POST', `/work-duties/${id}/signup`),
  withdrawWorkDuty: (id: number) => request<WorkDuty>('DELETE', `/work-duties/${id}/signup`),
  cancelWorkDuty: (id: number, note: string) => request<WorkDuty>('PUT', `/work-duties/${id}/cancel`, { note }),
  uncancelWorkDuty: (id: number) => request<WorkDuty>('DELETE', `/work-duties/${id}/cancel`),
  bookWorkDutyPoints: (id: number) => request<WorkDuty>('POST', `/work-duties/${id}/points`),
  bookWorkDutyPenalties: (id: number) => request<WorkDuty>('POST', `/work-duties/${id}/penalties`),

  roles: () => request<RoleAdmin[]>('GET', '/admin/roles'),
  createRole: (data: RoleInput) => request<RoleAdmin[]>('POST', '/admin/roles', data),
  /** Reihenfolge der eigenen Rollen (alle Schlüssel ohne Gast, Mitglied, Admin) */
  reorderRoles: (keys: Level[]) => request<RoleAdmin[]>('PUT', '/admin/roles/order', { keys }),
  updateRole: (key: Level, data: RoleInput) => request<RoleAdmin[]>('PATCH', `/admin/roles/${encodeURIComponent(key)}`, data),
  deleteRole: (key: Level, replacement?: Level) =>
    request<RoleAdmin[]>('DELETE', `/admin/roles/${encodeURIComponent(key)}`, undefined, replacement ? { replacement } : undefined),
  givePoints: (data: {
    user_ids: number[];
    points?: number;
    catalog_id?: number;
    reason?: string;
    date?: string;
    apply_factor?: boolean;
    /** Aus dem Vorschlag einer Anwesenheitsliste: bucht nur für, wer dafür noch keine Punkte hat. */
    attendance_id?: number;
    /** Kennung der Buchung (bookingOutbox.ts): dieselbe noch einmal bucht nicht doppelt. */
    request_id?: string;
  }) => (data.request_id ? requestRepeatable : request)<PointEntry[]>('POST', '/points', data),
  deletePoints: (id: number) => request<{ deleted: boolean }>('DELETE', `/points/${id}`),

  givePenalty: (data: { user_ids: number[]; amount_cents: number; reason: string; date?: string; request_id?: string }) =>
    (data.request_id ? requestRepeatable : request)<Penalty[]>('POST', '/penalties', data),
  openPenalties: () => request<OpenPenalty[]>('GET', '/penalties/open'),
  setPenaltyStatus: (id: number, status: 'open' | 'paid') => request<Penalty>('PATCH', `/penalties/${id}`, { status }),
  deletePenalty: (id: number) => request<{ deleted: boolean }>('DELETE', `/penalties/${id}`),

  features: () => request<FeatureInfo[]>('GET', '/admin/features'),
  setFeatures: (data: Partial<Record<Feature, boolean>>) => request<FeatureInfo[]>('PUT', '/admin/features', data),
  settings: () => request<AdminSettings>('GET', '/admin/settings'),
  activity: (from?: string, to?: string) =>
    request<ActivityOverview>('GET', '/admin/activity', undefined, { ...(from ? { from } : {}), ...(to ? { to } : {}) }),
  activityEntries: (from: string, to: string, userId?: number) =>
    request<{ from: string; to: string; entries: ActivityEntry[]; truncated: boolean }>('GET', '/admin/activity/entries', undefined, {
      from,
      to,
      ...(userId ? { user_id: String(userId) } : {}),
    }),
  setActivityPersonal: (personal: boolean) => request<{ personal: boolean }>('PUT', '/admin/activity/settings', { personal }),
  changes: (q: { from: string; to: string; userId?: number; area?: string }) =>
    request<ChangeLog>('GET', '/admin/changes', undefined, {
      from: q.from,
      to: q.to,
      ...(q.userId ? { user_id: String(q.userId) } : {}),
      ...(q.area ? { area: q.area } : {}),
    }),
  reportSections: () => request<ReportSectionChoice[]>('GET', '/admin/report/sections'),
  report: (q: { from: string; to: string; sections: string[] }) =>
    request<Report>('GET', '/admin/report', undefined, { from: q.from, to: q.to, sections: q.sections.join(',') }),
  /** Änderungsprotokoll: ein/aus und Frist (manage_settings) */
  changeLogSettings: () => request<ChangeLogSettings>('GET', '/admin/changes/settings'),
  setChangeLogSettings: (data: Partial<Pick<ChangeLogSettings, 'enabled' | 'keep_days'>>) =>
    request<ChangeLogSettings>('PUT', '/admin/changes/settings', data),
  maintenance: () => request<MaintenanceState>('GET', '/admin/maintenance'),
  navigation: () => request<NavigationAdmin>('GET', '/admin/navigation'),
  saveNavigation: (body: {
    navigation: NavigationSetting | null;
    guest_navigation?: NavigationSetting | null;
    names?: NavNames;
    start?: NavStart;
    show_labels?: boolean;
    intern_order?: string[] | null;
    admin_order?: AdminOrder | null;
  }) => request<NavigationAdmin>('PUT', '/admin/navigation', body),
  setMaintenance: (on: boolean, reason?: string) =>
    request<MaintenanceState>('POST', '/admin/maintenance', reason === undefined ? { on } : { on, reason }),
  /** Laufzeit-Konfiguration neu laden (z. B. „Erneut versuchen“ auf der Wartungsseite). */
  config: () => request<AppConfig>('GET', '/config'),
  updateSettings: (data: AdminSettingsInput) => request<AdminSettings>('PATCH', '/admin/settings', data),
  // E-Mail (Issue #172): Kompanieadresse und SMTP
  mailSettings: () => request<MailSettings>('GET', '/admin/mail'),
  updateMailSettings: (
    data: Partial<
      Omit<MailSettings, 'password_set' | 'configured' | 'unavailable' | 'server_max_size' | 'pending' | 'from_name_default'>
    > & { password?: string },
  ) => request<MailSettings>('PATCH', '/admin/mail', data),
  checkMail: () => request<{ ok: boolean; message: string; size: number | null; settings: MailSettings }>('POST', '/admin/mail/check', {}),
  testMail: (to?: string) => request<{ sent: boolean; message: string }>('POST', '/admin/mail/test', to ? { to } : {}),
  /** „Mit Google verbinden“: speichert den Client und liefert die Adresse der Anmeldung bei Google. */
  googleConnect: (clientId: string, clientSecret: string) =>
    request<{ url: string }>('POST', '/admin/google/connect', { client_id: clientId, client_secret: clientSecret }),
  googleDisconnect: () => request<AdminSettings>('POST', '/admin/google/disconnect', {}),
  testCalendar: () => request<{ count: number; sample: { start: string; title: string }[] }>('POST', '/admin/calendar/test'),
  testNews: () => request<{ count: number }>('POST', '/admin/news/test'),
  syncGallery: (onlyProcess = false) =>
    request<{ albums: number; photos: number; processed: number; pending: number; failed: number; error: string }>(
      'POST',
      '/admin/gallery/sync',
      { only_process: onlyProcess },
    ),
  galleryFailed: () => request<{ photos: FailedPhoto[]; total: number }>('GET', '/admin/gallery/failed'),
  // Alben der App und hochgeladene Bilder (Issue #285)
  galleryAlbums: () => request<{ albums: GalleryAdminAlbum[] }>('GET', '/admin/gallery/albums'),
  galleryAdminAlbum: (id: number) => request<GalleryAdminAlbumDetail>('GET', `/admin/gallery/albums/${id}`),
  createGalleryAlbum: (input: { title: string; year: number; translations?: TitleTranslations }) =>
    request<GalleryAdminAlbumDetail>('POST', '/admin/gallery/albums', input),
  updateGalleryAlbum: (id: number, input: { title?: string; year?: number; translations?: TitleTranslations }) =>
    request<GalleryAdminAlbumDetail>('PATCH', `/admin/gallery/albums/${id}`, input),
  deleteGalleryAlbum: (id: number) => request<{ deleted: boolean }>('DELETE', `/admin/gallery/albums/${id}`),
  uploadGalleryPhoto: async (albumId: number, file: File, intern: boolean) =>
    request<GalleryAdminAlbumDetail>('POST', `/admin/gallery/albums/${albumId}/photos`, { file: await encodeFile(file), intern }),
  deleteGalleryPhoto: (id: number) => request<{ deleted: boolean }>('DELETE', `/admin/gallery/photos/${id}`),
  /** Hochgeladenes Bild oder Video nachträglich intern oder öffentlich stellen (manage_gallery oder review_gallery) */
  setGalleryPhotoIntern: (id: number, intern: boolean) =>
    request<{ id: number; intern: boolean }>('PATCH', `/gallery/photos/${id}`, { intern }),
  /** Titelbild eines Albums für die Übersicht wählen; null: automatisch (manage_gallery) */
  setGalleryAlbumCover: (albumId: number, photoId: number | null) =>
    request<{ id: number; cover_id: number | null }>('PUT', `/gallery/albums/${albumId}/cover`, { photo_id: photoId }),
  /** Alben als Ziel zum Verschieben (manage_gallery) */
  galleryMoveTargets: () =>
    request<{ albums: { id: number; title: string; year: string; source: 'app' | 'drive' }[] }>('GET', '/gallery/albums'),
  /** Hochgeladene Bilder und Videos in ein anderes Album verschieben (manage_gallery) */
  moveGalleryPhotos: (ids: number[], albumId: number) =>
    request<{ moved: number; album_id: number }>('POST', '/gallery/photos/move', { ids, album_id: albumId }),
  /** Hochgeladene Bilder und Videos löschen, mehrere auf einmal (manage_gallery) */
  deleteGalleryPhotos: (ids: number[]) => request<{ deleted: number }>('POST', '/gallery/photos/delete', { ids }),
  // Einreichungen (Issue #286)
  // Videos in Stücken hochladen (Issue #350), siehe videoUpload.ts
  startVideoUpload: (input: { album_id: number; name: string; size: number; purpose: 'album' | 'submission' }) =>
    request<{ id: string; chunk_size: number; max_bytes: number; parallel?: number }>('POST', '/gallery/video-uploads', input),
  videoUploadChunk: (upload: string, offset: number, data: string) =>
    request<{ received: number }>('POST', '/gallery/video-uploads/chunk', { upload, offset, data }),
  finishVideoUpload: <T extends GalleryAdminAlbumDetail | GallerySubmission>(input: {
    upload: string;
    poster: string | null;
    width: number;
    height: number;
    duration: number;
    intern?: boolean;
    consent?: boolean;
  }) => request<T>('POST', '/gallery/video-uploads/finish', input),
  cancelVideoUpload: (upload: string) => request<{ cancelled: boolean }>('POST', '/gallery/video-uploads/cancel', { upload }),
  gallerySubmissions: () => request<GallerySubmissionsOwn>('GET', '/gallery/submissions'),
  submitGalleryPhoto: async (albumId: number, file: File) =>
    request<GallerySubmission>('POST', '/gallery/submissions', { album_id: albumId, file: await encodeFile(file), consent: true }),
  withdrawGallerySubmission: (id: number) => request<{ deleted: boolean }>('DELETE', `/gallery/submissions/${id}`),
  galleryReview: () => request<GalleryReview>('GET', '/gallery/review'),
  approveGallerySubmission: (id: number, intern: boolean) =>
    request<GallerySubmission>('POST', `/gallery/review/${id}/approve`, { intern }),
  rejectGallerySubmission: (id: number, reason: string) => request<GallerySubmission>('POST', `/gallery/review/${id}/reject`, { reason }),
  removeGallerySubmission: (id: number, reason = '') => request<{ removed: boolean }>('POST', `/gallery/review/${id}/remove`, { reason }),
  retryGallery: () => request<{ retried: number; pending: number }>('POST', '/admin/gallery/retry', {}),

  status: () => request<AdminStatus>('GET', '/admin/status'),
  updateStatus: () => request<UpdateStatus>('GET', '/admin/update'),
  newerChanges: () => request<NewerChanges>('GET', '/admin/update/changelog'),
  setUpdateKey: (key: string) => request<UpdateStatus>('PUT', '/admin/update/key', { key }),
  checkUpdates: () => request<UpdateStatus>('POST', '/admin/update/check'),
  installUpdate: (version: string, major = false, withoutDrive = false) =>
    request<{ installed: string }>('POST', '/admin/update/install', { version, major, without_drive: withoutDrive }),
  // Update-Paket hochladen statt herunterladen, siehe updateUpload.ts
  startUpdateUpload: (size: number) =>
    request<{ id: string; chunk_size: number; max_bytes: number }>('POST', '/admin/update/upload', { size }),
  updateUploadChunk: (upload: string, offset: number, data: string) =>
    request<{ received: number }>('POST', '/admin/update/upload/chunk', { upload, offset, data }),
  checkUpdateUpload: (upload: string) => request<UpdateUploadInfo>('POST', '/admin/update/upload/check', { upload }),
  installUpdateUpload: (upload: string, major = false, withoutDrive = false) =>
    request<{ installed: string }>('POST', '/admin/update/upload/install', { upload, major, without_drive: withoutDrive }),
  cancelUpdateUpload: (upload: string) => request<{ cancelled: boolean }>('POST', '/admin/update/upload/cancel', { upload }),
  installHeldUpdate: () => request<{ installed: string }>('POST', '/admin/update/held', {}),
  dismissHeldUpdate: () => request<UpdateStatus>('DELETE', '/admin/update/held'),
  rollback: (version: string, withoutDrive = false) =>
    request<{ installed: string }>('POST', '/admin/update/rollback', { version, without_drive: withoutDrive }),
  updateOptions: (data: { auto?: boolean; channel?: 'stable' | 'early'; status_reports?: boolean }) =>
    request<UpdateStatus>('PATCH', '/admin/update', data),
  backup: (changeLog = false) => request<Record<string, unknown>>('GET', `/admin/backup${changeLog ? '?change_log=1' : ''}`),
  /** Auskunft nach Art. 15 DSGVO: alle eigenen Daten bzw. die einer Person (create_users), als JSON */
  myData: () => request<unknown>('GET', '/me/data'),
  memberData: (id: number) => request<unknown>('GET', `/members/${id}/data`),
  /** Aufbewahrungsfrist für Ehemalige (nur Admins) */
  formerRetention: () => request<FormerRetention>('GET', '/admin/former/retention'),
  /** preview: nur zeigen, wen die Frist beim nächsten Lauf löscht, ohne zu speichern */
  setFormerRetention: (data: { years: number; preview?: boolean }) => request<FormerRetention>('PUT', '/admin/former/retention', data),
  // Sicherung zum Wiederherstellen in Stücken hochladen (chunkUpload.ts), dann mit restoreBackup einspielen
  startBackupUpload: (size: number) =>
    request<{ id: string; chunk_size: number; max_bytes: number }>('POST', '/admin/backup/upload', { size }),
  backupUploadChunk: (upload: string, offset: number, data: string) =>
    request<{ received: number }>('POST', '/admin/backup/upload/chunk', { upload, offset, data }),
  cancelBackupUpload: (upload: string) => request<{ cancelled: boolean }>('POST', '/admin/backup/upload/cancel', { upload }),
  /** upload: Kennung der hochgeladenen Datei; verschlüsselte Sicherungen mit dem Passwort für Sicherungen */
  restoreBackup: (upload: string, passphrase?: string) =>
    request<{ restored: boolean }>('POST', '/admin/backup', { upload, ...(passphrase ? { passphrase } : {}), confirm: true }),
  backupEncryption: () => request<BackupEncryptionStatus>('GET', '/admin/backup/encryption'),
  setBackupEncryption: (passphrase: string, passphrase_confirm: string) =>
    request<BackupEncryptionStatus>('PUT', '/admin/backup/encryption', { passphrase, passphrase_confirm }),
  removeBackupEncryption: () => request<BackupEncryptionStatus>('DELETE', '/admin/backup/encryption'),
  verifyBackupEncryption: (passphrase: string) => request<{ ok: boolean }>('POST', '/admin/backup/encryption/verify', { passphrase }),
  backupDrive: () => request<BackupDriveStatus>('GET', '/admin/backup/drive'),
  setBackupDrive: (enabled: boolean) => request<BackupDriveStatus>('PUT', '/admin/backup/drive', { enabled }),
  uploadBackupDrive: () => request<BackupDriveStatus>('POST', '/admin/backup/drive/upload', {}),
  backupServer: () => request<BackupServerStatus>('GET', '/admin/backup/server'),
  setBackupServer: (enabled: boolean) => request<BackupServerStatus>('PUT', '/admin/backup/server', { enabled }),
  createBackupServer: () => request<BackupServerStatus>('POST', '/admin/backup/server/create', {}),
  restoreBackupServer: (id: string) => request<{ restored: boolean }>('POST', '/admin/backup/server/restore', { id, confirm: true }),
  deleteBackupServer: (id: string) => request<BackupServerStatus>('POST', '/admin/backup/server/delete', { id }),
  clearErrorLog: () => request<{ errorLog: ErrorLogEntry[] }>('DELETE', '/admin/error-log'),
  requestLog: () => request<RequestLogSummary>('GET', '/admin/request-log'),
  setRequestLog: (on: boolean) => request<RequestLogState>('PUT', '/admin/request-log', { on }),
  clearRequestLog: () => request<RequestLogSummary>('DELETE', '/admin/request-log'),
  setSetupLanguage: (language: string) => request<{ language: string }>('PUT', '/admin/setup/language', { language }),
  setupDone: () => request<{ done: boolean }>('POST', '/admin/setup/done', {}),

  // Benachrichtigungen (Web Push): Konten über /me/push, Gäste über /push mit dem auth-Geheimnis des Geräts.
  // Mit dem Geheimnis auch für Konten: Ein Abo eines hier nicht mehr angemeldeten Kontos gibt der Server dann frei.
  pushStatus: (device: PushDevice | null) =>
    request<PushStatus>('POST', pushPath('/status'), device ? { endpoint: device.endpoint, auth: device.keys.auth } : {}),
  pushSubscribe: (device: PushDevice, types: PushType[], details?: boolean) =>
    request<PushSubscriptionInfo>('POST', pushPath(''), { endpoint: device.endpoint, keys: device.keys, types, details }),
  pushUpdate: (device: PushDevice, data: { types?: PushType[]; details?: boolean }) =>
    request<PushSubscriptionInfo>('PUT', pushPath(''), { endpoint: device.endpoint, auth: guestAuth(device), ...data }),
  pushUnsubscribe: (device: PushDevice) =>
    request<{ deleted: boolean }>('DELETE', pushPath(''), { endpoint: device.endpoint, auth: guestAuth(device) }),
  // Beim Abmelden: ohne Weiterleitung, wenn die Sitzung schon beendet ist.
  pushStatusQuiet: async (device: PushDevice) =>
    (
      await requestFull<PushStatus>(
        'POST',
        pushPath('/status'),
        { endpoint: device.endpoint, auth: device.keys.auth },
        undefined,
        true,
        true,
      )
    ).data,
  pushForget: async (device: PushDevice) =>
    // logout: nur für den Grund im Änderungsprotokoll („Vom Konto abgemeldet“)
    (await requestFull<{ deleted: boolean }>('DELETE', pushPath(''), { endpoint: device.endpoint, logout: true }, undefined, true, true))
      .data,
  pushTest: (device: PushDevice) =>
    request<{ sent: boolean }>('POST', pushPath('/test'), { endpoint: device.endpoint, auth: guestAuth(device) }),
  pushAdmin: () => request<PushAdmin>('GET', '/admin/push'),
  setPushReminderHour: (reminder_hour: number) => request<PushAdmin>('PATCH', '/admin/push', { reminder_hour }),
  birthdaySettings: () => request<BirthdaySettings>('GET', '/admin/birthdays'),
  setBirthdayUpcomingDays: (upcoming_days: number) => request<BirthdaySettings>('PATCH', '/admin/birthdays', { upcoming_days }),
  setBirthdayNotify: (change: { birthday_notify?: boolean; birthday_hour?: number }) => request<PushAdmin>('PATCH', '/admin/push', change),

  // Fehlermeldungen an die Betreuer der App (Issue #64), auch ohne Anmeldung
  reportForm: () => request<ReportForm>('GET', '/reports/form'),
  // Zugang beantragen (Issue #314)
  /** Eigene Zugänge für KI-Assistenten */
  jubilees: (year?: number) => request<JubileeList>('GET', '/jubilees', undefined, year === undefined ? undefined : { year: String(year) }),
  jubileeSettings: () => request<{ levels: number[] }>('GET', '/jubilees/settings'),
  saveJubileeSettings: (levels: number[]) => request<{ levels: number[] }>('PATCH', '/jubilees/settings', { levels }),
  honorJubilee: (userId: number, years: number, date: string) =>
    request<{ id: number; user_id: number; years: number; honored_on: string }>('PUT', '/jubilees/honors', {
      user_id: userId,
      years,
      date,
    }),
  unhonorJubilee: (id: number) => request<{ deleted: boolean }>('DELETE', `/jubilees/honors/${id}`),
  myCalendarFeed: () => request<CalendarFeed>('GET', '/me/calendar-feed'),
  renewCalendarFeed: () => request<CalendarFeed>('POST', '/me/calendar-feed'),
  /** Angemeldete Geräte (eigenständige Version, config.auth.devices) */
  myDevices: () => request<{ devices: Device[] }>('GET', '/me/devices'),
  endDevice: (id: number) => request<{ deleted: boolean }>('DELETE', `/me/devices/${id}`),
  endOtherDevices: () => request<{ ended: number }>('DELETE', '/me/devices'),
  /** Zweiter Faktor (config.auth.secondFactor) */
  secondFactor: () => request<{ enabled: boolean; recovery_left: number }>('GET', '/me/second-factor'),
  beginSecondFactor: (current_password: string) => request<SecondFactorSetup>('POST', '/me/second-factor', { current_password }),
  confirmSecondFactor: (code: string) => request<{ recovery_codes: string[] }>('POST', '/me/second-factor/confirm', { code }),
  disableSecondFactor: (current_password: string, code: string) =>
    request<{ enabled: false }>('POST', '/me/second-factor/disable', { current_password, code }),
  resetSecondFactor: (id: number) => request<{ deleted: boolean }>('DELETE', `/members/${id}/second-factor`),
  myAiAccess: () => request<AiAccess>('GET', '/me/ai-access'),
  revokeMyAiAccess: (id: number) => request<{ deleted: boolean }>('DELETE', `/me/ai-access/${id}`),
  /** Alle Zugänge und der Schalter (manage_settings) */
  adminAiAccess: () => request<AiAccess>('GET', '/admin/ai-access'),
  setAiAccess: (enabled: boolean) => request<{ enabled: boolean }>('PUT', '/admin/ai-access', { enabled }),
  revokeAiAccess: (id: number) => request<{ deleted: boolean }>('DELETE', `/admin/ai-access/${id}`),
  /** Verbindung mit einer WordPress-Webseite (nur eigenständige Version, manage_settings) */
  siteLink: () => request<SiteLink>('GET', '/admin/wordpress'),
  createSiteLinkCode: () => request<{ code: string; expires: number }>('POST', '/admin/wordpress/code'),
  disconnectSite: () => request<SiteLink>('DELETE', '/admin/wordpress'),
  /** Schalter „Testsystem“ (nur eigenständige Version, manage_settings) */
  testSystem: () => request<{ enabled: boolean }>('GET', '/admin/test-system'),
  setTestSystem: (enabled: boolean) => request<{ enabled: boolean }>('PUT', '/admin/test-system', { enabled }),
  /** Name, Texte, Farben, Schrift und Logo (Einstellungen → Aussehen, nur eigenständige Version, manage_settings) */
  branding: () => request<Branding>('GET', '/admin/branding'),
  saveBranding: (input: BrandingInput) => request<Branding>('PUT', '/admin/branding', input),
  setBrandLogo: (images: Record<string, string>) => request<Branding>('PUT', '/admin/branding/logo', { images }),
  removeBrandLogo: () => request<Branding>('DELETE', '/admin/branding/logo'),
  brandingPresets: () => request<BrandingPresets>('GET', '/admin/branding/presets'),
  createBrandingPreset: (name: string) => request<BrandingPresets>('POST', '/admin/branding/presets', { name }),
  renameBrandingPreset: (id: number, name: string) => request<BrandingPresets>('PATCH', `/admin/branding/presets/${id}`, { name }),
  overwriteBrandingPreset: (id: number) => request<BrandingPresets>('PUT', `/admin/branding/presets/${id}`),
  deleteBrandingPreset: (id: number) => request<BrandingPresets>('DELETE', `/admin/branding/presets/${id}`),
  applyBrandingPreset: (id: number) => request<Branding>('POST', `/admin/branding/presets/${id}/apply`),
  /** Anmeldung eines KI-Assistenten: Anfrage zeigen und zustimmen bzw. ablehnen; Antwort ist die Rücksprung-Adresse. */
  oauthRequest: (key: string) => request<OAuthRequest>('GET', `/oauth/requests/${encodeURIComponent(key)}`),
  decideOAuthRequest: (key: string, approve: boolean, scope?: 'read' | 'write', areas?: string[]) =>
    request<{ redirect: string }>('POST', `/oauth/requests/${encodeURIComponent(key)}`, approve ? { approve, scope, areas } : { approve }),
  /** „Passwort vergessen“: Link per Mail anfordern (Antwort immer gleich) und damit ein neues Passwort festlegen */
  requestPasswordReset: (username: string) => request<{ requested: true }>('POST', '/auth/password-reset', { username }),
  confirmPasswordReset: (token: string, password: string) =>
    request<{ changed: true }>('POST', '/auth/password-reset/confirm', { token, password }),
  registrationForm: () => request<RegistrationForm>('GET', '/registration/form'),
  register: (data: RegistrationInput) => request<{ status: 'confirm_email' | 'pending' }>('POST', '/registration', data),
  confirmRegistration: (token: string) => request<{ status: 'pending' }>('POST', '/registration/confirm', { token }),
  registrationStatus: (username: string, password: string) =>
    request<RegistrationStatus>('POST', '/registration/status', { username, password }),
  registrations: () => request<RegistrationList>('GET', '/registrations'),
  /** Freigeben: neues Konto, oder mit user_id das Mitglied ohne Zugang mit der Anfrage verbinden */
  approveRegistration: (
    id: number,
    data: { level?: Level; username?: string; user_id?: number; company_ids?: number[]; guest_hidden?: boolean },
  ) =>
    request<{
      member: { id: number; name: string; username: string; level: Level; warning?: string };
      mailed: boolean;
      linked?: boolean;
      /** Kompanien der Person nach der Freigabe; nur mit dem Bereich Kompanien */
      companies?: { id: number; name: string }[];
    }>('POST', `/registrations/${id}/approve`, data),
  rejectRegistration: (id: number, reason: string) =>
    request<{ rejected: boolean; mailed: boolean }>('POST', `/registrations/${id}/reject`, { reason }),
  registrationSettings: () => request<RegistrationSettings>('GET', '/admin/registration'),
  setRegistrationSettings: (data: { enabled?: boolean; default_role?: Level }) =>
    request<RegistrationSettings>('PUT', '/admin/registration', data),
  sendReport: (data: ReportInput) => request<{ queued: boolean }>('POST', '/reports', data),
  myReports: () => request<MyReport[]>('GET', '/reports/mine'),
  reviewReports: () => request<{ forward: boolean; reports: ReviewReport[] }>('GET', '/reports/review'),
  reportScreenshot: (id: number) => request<{ type: string; data: string }>('GET', `/reports/review/${id}/screenshot`),
  closeReport: (id: number, reason: string) => request<ReviewReport>('POST', `/reports/review/${id}/close`, { reason }),
  forwardReport: (id: number) => request<ReviewReport>('POST', `/reports/review/${id}/forward`),
};

const pushPath = (suffix: string): string => (config?.user ? '/me/push' : '/push') + suffix;
// Nur Gäste weisen sich mit dem Geheimnis aus; Konten über die Anmeldung.
const guestAuth = (device: PushDevice): string | undefined => (config?.user ? undefined : device.keys.auth);
