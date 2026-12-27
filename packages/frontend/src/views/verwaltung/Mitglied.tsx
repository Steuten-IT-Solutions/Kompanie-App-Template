import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import {
  api,
  can,
  config,
  inBackground,
  levelLabel,
  roleInfo,
  roleLabels,
  type FormerMember,
  type MemberDetail,
  type MemberSummary,
} from '../../api';
import brand from '../../generated/brand';
import { formatEuro, formatYearOrDate } from '../../format';
import { goBack, navigate, redirect as redirectTo } from '../../router';
import { batchFrom, neighbors, prefetchOrder, usePrefetchChain, useSwipeDrag } from '../../swipe';
import { DateRow, ErrorBox, FoldSection, Sheet, StatCard, useAsync } from '../../ui';
import { PersonalPanel } from '../../personal';
import { cacheKey, dataCache, prefetch } from '../../dataCache';
import { sources } from '../../viewData';
import { PersonName, PersonSkeleton } from '../../skeleton';
import { createImageQueue } from '../../imageQueue';
import { preloadBadge, RankBadge, rankName } from '../../RankBadge';
import { MemberRank } from '../DienstgradeVerwalten';
import { AccountPanel } from '../Konten';
import { TitleBadges } from '../../TitleBadges';
import { MemberTitles } from '../TitelVerwalten';
import { MemberCompanies } from '../KompanienVerwalten';
import { PersonOffices } from '../Aemter';
import { MemberEquipment } from '../Ausruestung';
import { browseOrder, loadMemberOrder, orderFor, type BrowseEntry, sortMembers } from '../../memberSort';
import { canSetBirthdays, formatBirthday, MemberBirthday } from '../../birthdays';
import { joinText, MemberJoinYear } from '../../joinYear';
import { MemberRightsPanel } from '../Rechte';
import { preloadAvatar, ZoomableAvatar } from '../../memberPhoto';
import { FORMER_SORTS, FormerPanel, REASON_OPTIONS } from '../Ehemalige';
import { startPersonPreview } from '../../preview';
import { MemberAttendance } from '../../memberAttendance';
import { confirmAsk } from '../../ask';
import { MemberAdmission } from '../Aufnahmen';
import { localeTag, t } from '../../i18n';
import { PenaltyEntries, PointEntries } from './Eintraege';
import { ResetPassword, ResetSecondFactor, RoleControl } from './Konto';
import { memberSorts } from './Mitgliederliste';
import { GivePenalty, GivePoints } from './Vergeben';
import { GuestHiddenBadge, GuestHiddenPanel } from '../../guestHidden';
import { MemberPeek, MemberPreviewHead, previewFromLists, rankEditable, roleLine } from './Vorschau';
import { canPenalties, canPoints, canRanks, sec, seePenalties, seePoints } from './gemeinsam';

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
export function MemberDetailView({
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
  // Eintritt aktiver Mitglieder (ändern mit create_users); Ehemalige haben ihren Eintritt bei den Angaben zum Ausscheiden, Gäste keinen.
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
      {(roleLine(m) || m.guest_hidden) && (
        <p className="muted small member-level">
          {roleLine(m)}
          {m.guest_hidden && <GuestHiddenBadge />}
        </p>
      )}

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
                // Eintritt wie in den Angaben oben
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
              emailEditable={m.email_editable !== false}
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
            {/* Gäste stehen in keiner Liste, die andere Gäste sehen */}
            {m.guest_hidden !== undefined && (!!m.former || m.level !== 'guest') && (
              <GuestHiddenPanel
                id={m.id}
                name={m.name}
                hidden={m.guest_hidden}
                editable={!!m.photo_editable}
                onChanged={reload}
                onToast={onToast}
              />
            )}
            {/* Ehemalige: Rolle und Rechte erst nach „Wieder aufnehmen“ */}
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
            {/* Ehemalige melden sich weiter an (als Gast); ihre Rolle von vorher unterscheidet sie von fremden Gästen */}
            <ResetPassword id={m.id} name={m.name} level={m.former?.previous_level ?? m.level} noAccess={!!m.no_access} onToast={onToast} />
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
