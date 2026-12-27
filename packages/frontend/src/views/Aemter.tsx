import { Fragment, useLayoutEffect, useRef, useState, type CSSProperties, type ReactElement } from 'react';
import { type Office, type OfficeGroup, type OfficeGroupTerm, type OfficeHolder, type OfficesOverview, type OfficeTerm } from '../api';
import brand from '../generated/brand';
import { t, tn } from '../i18n';
import { MemberAvatar } from '../memberPhoto';
import { navigate, useEntryState } from '../router';
import { Empty, ErrorBox, Loading, useAsync } from '../ui';
import { sources } from '../viewData';
import { titleBreaks, columnChars, lanes, yearRange } from '../yearGrid';
import { officeGroupSingular, officeGroupTitle, officeSingular, officeTitle } from '../officeName';
import { defaultOpenJoint } from '../jointTerms';
import { formatYearOrDate } from '../format';
import { insertJoin, joinYearOf } from '../joinEntry';

const sec = brand.labels.sections;

/**
 * Bezeichnung mit den Umbruchstellen aus titleBreaks. Die Stellen ohne Strich werden zu <wbr>: Das Zeichen U+200B
 * zeigen manche Handy-Schriften als Leerzeichen an („Prinz/ Prinzessin“).
 */
function Title({ text }: { text: string }) {
  const pieces = titleBreaks(text).split('\u200B');
  return (
    <>
      {pieces.map((piece, i) => (
        <Fragment key={i}>
          {i > 0 && <wbr />}
          {piece}
        </Fragment>
      ))}
    </>
  );
}

/** „2007–2020“, „seit 2020“ (läuft), „2025“ (einzelnes Jahr oder Anfang und Ende im selben Jahr). */
export function termYears(term: Pick<OfficeTerm, 'kind' | 'start_year' | 'end_year'>): string {
  if (term.kind === 'point' || term.end_year === term.start_year) return String(term.start_year);
  return term.end_year === null ? t('seit {year}', { year: term.start_year }) : `${term.start_year}–${term.end_year}`;
}

/**
 * Ämter laden; derselbe Speicher für Zeitstrahl, Mitgliederliste, „Meins“ und Mitgliedsdetails. Ohne den Bereich
 * (enabled = false) keine Anfrage: Sie endete mit 403 und stünde dann unter „Fehler melden“.
 */
export function useOffices(enabled = true) {
  return useAsync<OfficesOverview | null>(
    () => (enabled ? sources.offices.load() : Promise.resolve(null)),
    [],
    enabled ? sources.offices.key : undefined,
  );
}

/** Dauer in Jahren: „18 Jahre“, laufende bis heute; leer bei einzelnen Jahren. */
export function termDuration(term: Pick<OfficeTerm, 'kind' | 'start_year' | 'end_year'>, thisYear = new Date().getFullYear()): string {
  if (term.kind === 'point') return '';
  const years = (term.end_year ?? thisYear) - term.start_year;
  if (years <= 0) return term.end_year === null ? t('seit diesem Jahr') : '';
  return tn('{count} Jahr', '{count} Jahre', years);
}

/** Seite einer Person, zu der ein Name im Zeitstrahl führt: die öffentliche, in der Verwaltung die dortige. */
export type PersonPath = (userId: number) => string;
const memberPath: PersonPath = (userId) => `mitglieder/${userId}`;

/** Name für das Bild: ohne den Platzhalter „Nicht öffentlich“, sonst stünden dessen Anfangsbuchstaben im Kreis. */
const avatarName = (h: OfficeHolder): string => (h.hidden ? '' : h.name);

/** Eine Person als Chip mit Foto bzw. Anfangsbuchstaben; Personen mit Konto führen zu ihrer Seite (to). */
function HolderChip({ h, to }: { h: OfficeHolder; to: PersonPath }) {
  return h.user_id ? (
    <button type="button" className="holder-chip holder-chip-link" onClick={() => navigate(to(h.user_id!))}>
      <MemberAvatar url={h.photo_url} name={avatarName(h)} />
      <span>{h.name}</span>
    </button>
  ) : (
    <span className="holder-chip">
      <MemberAvatar url={h.photo_url} name={avatarName(h)} />
      <span>{h.name}</span>
    </span>
  );
}

/** „mit …“: Begleitpersonen eines Inhabers, abgesetzt unter seinem Chip. */
function Companions({ people, to }: { people: OfficeHolder[]; to: PersonPath }) {
  return (
    <div className="holder-companions">
      <span className="holder-companions-label">{t('mit')}</span>
      <ul className="timeline-holders">
        {people.map((c, i) => (
          <li key={i}>
            <HolderChip h={c} to={to} />
          </li>
        ))}
      </ul>
    </div>
  );
}

/** Personen als Chips, je Inhaber darunter seine Begleitpersonen. */
function Holders({ holders, to }: { holders: OfficeHolder[]; to: PersonPath }) {
  return (
    <ul className="timeline-holders">
      {holders.map((h, i) => (
        <li key={i} className={h.companions?.length ? 'with-companions' : undefined}>
          <HolderChip h={h} to={to} />
          {!!h.companions?.length && <Companions people={h.companions} to={to} />}
        </li>
      ))}
    </ul>
  );
}

/** Begleitpersonen als Text: „Erika Muster“ bzw. „A und B“. */
export function companionNames(h: OfficeHolder): string {
  const names = (h.companions ?? []).map((c) => c.name);
  return names.length <= 1
    ? (names[0] ?? '')
    : t('{list} und {last}', { list: names.slice(0, -1).join(', '), last: names[names.length - 1] });
}

/** Name mit Begleitung für Textzeilen: „Max Muster mit Erika Muster“. */
export function nameWithCompanions(h: OfficeHolder): string {
  const others = companionNames(h);
  return others ? t('{name} mit {others}', { name: h.name, others }) : h.name;
}

export type TimelineEntry = {
  key: string | number;
  term: OfficeTerm;
  office?: string;
  /** Kein Amt, sondern der Eintritt der Person: eigener Punkt, keine Inhaber */
  join?: boolean;
};

/** Jahreszahl groß, Zusatz klein: „seit / 2020“, „2007 / bis 2020“, „2025“. */
function When({ term }: { term: OfficeTerm }) {
  const single = term.kind === 'point' || term.end_year === term.start_year;
  return (
    <div className="tl-when" aria-hidden="true">
      {term.current && <span className="tl-when-small">{t('seit')}</span>}
      <span className="tl-when-year">{term.start_year}</span>
      {!single && !term.current && <span className="tl-when-small">{t('bis {year}', { year: term.end_year ?? '' })}</span>}
    </div>
  );
}

/**
 * Chronik als Zeitleiste: links (auf breiten Bildschirmen abwechselnd gegenüber) die Jahre, in der Mitte die Linie, daneben
 * je Amtszeit eine Karte. Jahrzehnt-Marken gliedern lange Listen; laufende Amtszeiten leuchten, Ehrungen tragen einen Stern.
 */
export function Timeline({
  entries,
  to = memberPath,
  label,
  self,
}: {
  entries: TimelineEntry[];
  to?: PersonPath;
  label: string;
  /** Seite einer Person: sie selbst nicht auf jeder Karte, nur wer das Amt mit ihr teilte */
  self?: number;
}) {
  let decade: number | null = null;
  const rows: ReactElement[] = [];
  entries.forEach(({ key, term, office, join }, i) => {
    const d = Math.floor(term.start_year / 10) * 10;
    if (entries.length > 4 && d !== decade && !term.current) {
      rows.push(
        <li key={`d${d}-${i}`} className="tl-decade" aria-hidden="true">
          <span className="tl-decade-label">{t('{decade}er', { decade: d })}</span>
        </li>,
      );
    }
    if (!term.current) decade = d;
    const duration = termDuration(term);
    rows.push(
      <li
        key={key}
        className={`tl-item ${i % 2 === 0 ? 'tl-left' : 'tl-right'}${term.current ? ' current' : ''}${term.honor ? ' honor' : ''}${join ? ' join' : ''}`}
      >
        <When term={term} />
        <span className="tl-dot" aria-hidden="true">
          {term.honor ? '★' : ''}
        </span>
        <div className="tl-card">
          <span className="visually-hidden">{termYears(term)}: </span>
          {(office || term.current || term.honor || duration) && (
            <div className="tl-meta">
              {office && <span className="tl-office">{office}</span>}
              {term.current && <span className="badge timeline-now">{t('im Amt')}</span>}
              {term.honor && <span className="badge timeline-honor">{t('Ehrung')}</span>}
              {duration && <span className="tl-duration">{duration}</span>}
            </div>
          )}
          {(() => {
            // Seite einer Person: alle anderen der Amtszeit, Inhaber und Begleitpersonen, als „mit …“
            const shown =
              self === undefined
                ? term.holders
                : term.holders
                    .flatMap((h) => [h, ...(h.companions ?? [])])
                    .filter((h) => h.user_id !== self)
                    .map((h) => ({ ...h, companions: undefined }));
            return (
              shown.length > 0 &&
              (self === undefined ? (
                <Holders holders={shown} to={to} />
              ) : (
                <div className="tl-with">
                  <span className="tl-with-label">{t('mit')}</span>
                  <Holders holders={shown} to={to} />
                </div>
              ))
            );
          })()}
          {term.note && <div className="timeline-note">{term.note}</div>}
        </div>
      </li>,
    );
  });
  return (
    <ol className="tl" aria-label={label}>
      {rows}
    </ol>
  );
}

/** Siegel aus der Bezeichnung: „1. Vorsitzende“ → „1V“, „Beauftragte für Öffentlichkeitsarbeit“ → „BÖ“. */
export function monogram(title: string): string {
  const words = title.split(/\s+/).filter((w) => w !== '' && !/^[a-zäöüß]/.test(w));
  const out = words.map((w) => (/^\d/.test(w) ? w.replace(/\D/g, '') : w[0])).join('');
  return (out || title[0] || '?').slice(0, 2).toUpperCase();
}

/** „Im Amt“: die aktuellen Inhaber groß, mit Foto und wie lange schon. */
function Spotlight({ terms, link }: { terms: OfficeTerm[]; link: boolean }) {
  const people = terms.flatMap((term) => term.holders.map((h) => ({ h, term })));
  return (
    <section className="spotlight" aria-label={t('Im Amt')}>
      <div className="spotlight-label">{t('Im Amt')}</div>
      <ul className="spotlight-list">
        {people.map(({ h, term }, i) => {
          const body = (
            <>
              <span className="spotlight-avatar" aria-hidden="true">
                <MemberAvatar url={h.photo_url} name={avatarName(h)} size="medium" />
              </span>
              <span className="spotlight-text">
                <span className="spotlight-name">{h.name}</span>
                {!!h.companions?.length && <span className="spotlight-with">{t('mit {names}', { names: companionNames(h) })}</span>}
                <span className="spotlight-since">
                  {t('seit {year}', { year: term.start_year })}
                  {termDuration(term) ? ` · ${termDuration(term)}` : ''}
                </span>
                {term.note && <span className="spotlight-note">{term.note}</span>}
              </span>
            </>
          );
          return (
            <li key={i}>
              {link && h.user_id ? (
                <button type="button" className="spotlight-person" onClick={() => navigate(`mitglieder/${h.user_id}`)}>
                  {body}
                </button>
              ) : (
                <span className="spotlight-person">{body}</span>
              )}
            </li>
          );
        })}
      </ul>
    </section>
  );
}

/** Zugeklappt: wer das Amt gerade hat (mit Fotos), sonst die letzte Amtszeit. */
function Summary({ office }: { office: Office }) {
  const current = office.terms.filter((t) => t.current);
  const shown = current.length > 0 ? current : office.terms.slice(0, 1);
  if (shown.length === 0) return <span className="office-summary muted small">{t('Noch keine Einträge')}</span>;
  const people = shown.flatMap((t) => t.holders);
  // Jahre nur, wenn sie für alle gezeigten Personen gelten
  const years = new Set(shown.map((t) => termYears(t)));
  const extra = people.length - 3;
  return (
    <span className="office-summary">
      <span className="office-faces" aria-hidden="true">
        {people.slice(0, 3).map((h, i) => (
          <MemberAvatar key={i} url={h.photo_url} name={avatarName(h)} />
        ))}
        {extra > 0 && <span className="office-faces-more">+{extra}</span>}
      </span>
      <span className="office-summary-text small">
        {current.length === 0 && <span className="muted">{t('zuletzt')} </span>}
        {people.map((h) => h.name).join(', ')}
        {years.size === 1 && <span className="muted"> · {termYears(shown[0])}</span>}
      </span>
    </span>
  );
}

function OfficeCard({ office, open, onToggle }: { office: Office; open: boolean; onToggle: () => void }) {
  const id = `office-${office.id}`;
  const n = office.terms.length;
  const since = n > 0 ? Math.min(...office.terms.map((t) => t.start_year)) : null;
  const current = office.terms.filter((t) => t.current);
  const history = office.terms.filter((t) => !t.current);
  const title = officeTitle(office);
  return (
    <section className={`card office-card${open ? ' open' : ''}`}>
      <button type="button" className="office-head" aria-expanded={open} aria-controls={id} onClick={onToggle}>
        <span className="office-mono" aria-hidden="true">
          {monogram(title)}
        </span>
        <span className="office-head-main">
          <span className="office-title">{title}</span>
          <Summary office={office} />
          {since !== null && (
            <span className="office-meta">
              {t('Chronik seit {year}', { year: since })} · {tn('{count} Eintrag', '{count} Einträge', n)}
            </span>
          )}
        </span>
        <span className="office-arrow" aria-hidden="true">
          ›
        </span>
      </button>
      {open && (
        <div id={id} className="office-body">
          {n === 0 && <p className="muted small">{t('Noch keine Einträge.')}</p>}
          {current.length > 0 && <Spotlight terms={current} link />}
          {history.length > 0 && (
            <>
              {current.length > 0 && <h3 className="tl-heading">{t('Frühere')}</h3>}
              <Timeline label={title} entries={history.map((t) => ({ key: t.id, term: t }))} />
            </>
          )}
        </div>
      )}
    </section>
  );
}

/**
 * Gruppe mit gemeinsamen Amtszeiten (Issue #282): je Amtszeit eine Karte mit Gruppenbild und allen Personen mit ihren
 * Ämtern (in der Einzahl, „Prinz“ statt „Prinzen“), die laufende oben als „aktuell“. Jede Karte klappt über ihren Kopf
 * auf und zu; zugeklappt stehen nur Jahre und Namen da (welche offen sind, hält OfficesView).
 */
export function JointTerms({
  terms,
  offices,
  group,
  isOpen,
  onToggle,
}: {
  terms: OfficeGroupTerm[];
  offices: Office[];
  /** Einzahl der Gruppe („Königshaus“), sonst ihre Bezeichnung */
  group: string;
  isOpen: (term: OfficeGroupTerm) => boolean;
  onToggle: (term: OfficeGroupTerm) => void;
}) {
  if (terms.length === 0) return null;
  return (
    <ul className="joint-terms">
      {terms.map((gt) => {
        const rows = offices.flatMap((o) => {
          const t = o.terms.find((x) => x.group_term_id === gt.id);
          return t && t.holders.length > 0 ? [{ office: o, holders: t.holders }] : [];
        });
        const open = isOpen(gt);
        const id = `joint-term-${gt.id}`;
        const names = rows.flatMap((r) => r.holders.map((h) => h.name));
        return (
          <li key={gt.id} className={`card joint-term${gt.current ? ' current' : ''}${open ? ' open' : ''}`}>
            <button type="button" className="joint-term-head" aria-expanded={open} aria-controls={id} onClick={() => onToggle(gt)}>
              <span className="joint-term-head-main">
                <span className="joint-term-title">
                  {group} {termYears(gt)}
                  {gt.current && <span className="badge">{t('aktuell')}</span>}
                </span>
                {!open && names.length > 0 && <span className="joint-term-names small muted">{names.join(', ')}</span>}
              </span>
              <span className="office-arrow" aria-hidden="true">
                ›
              </span>
            </button>
            {open && (
              <div id={id} className="joint-term-content">
                {gt.image_url && (
                  <img className="joint-term-image" src={gt.image_url} alt={`${group} ${termYears(gt)}`} loading="lazy" decoding="async" />
                )}
                <div className="joint-term-body">
                  {gt.note && <p className="muted small">{gt.note}</p>}
                  <dl className="joint-term-offices">
                    {rows.map((r) => (
                      <div key={r.office.id}>
                        <dt>
                          <Title text={officeSingular(r.office)} />
                        </dt>
                        <dd>
                          <Holders holders={r.holders} to={memberPath} />
                        </dd>
                      </div>
                    ))}
                  </dl>
                </div>
              </div>
            )}
          </li>
        );
      })}
    </ul>
  );
}

const VIEW_KEY = 'kompanie.offices.view';

function loadView(): 'chronik' | 'jahre' {
  try {
    return localStorage.getItem(VIEW_KEY) === 'jahre' ? 'jahre' : 'chronik';
  } catch {
    return 'chronik';
  }
}

/**
 * Kopf der Jahresübersicht (Gruppen, Ämter): ein eigener Streifen, der unter der festen Kopfleiste stehen bleibt
 * (sticky, --yg-head-top) und seitlich mit dem Raster mitläuft. Senkrecht scrollt so nur die Seite, nie das Raster;
 * wer auf dem Kopf oder im Raster nach oben oder unten wischt, bewegt die Seite. Seitlich lassen sich Kopf und Raster
 * beide schieben, der andere folgt.
 */
function useStickyHead(shown: boolean) {
  const wrap = useRef<HTMLDivElement>(null);
  const head = useRef<HTMLDivElement>(null);
  const body = useRef<HTMLDivElement>(null);
  useLayoutEffect(() => {
    const el = wrap.current;
    const h = head.current;
    const b = body.current;
    if (!el || !h || !b) return;
    const follow = (from: HTMLElement, to: HTMLElement) => () => {
      if (to.scrollLeft !== from.scrollLeft) to.scrollLeft = from.scrollLeft;
    };
    const fromBody = follow(b, h);
    const fromHead = follow(h, b);
    b.addEventListener('scroll', fromBody, { passive: true });
    h.addEventListener('scroll', fromHead, { passive: true });
    // Unter der Kopfleiste stehen bleiben, solange sie fest ist (quer scrollt sie mit weg, styles.css)
    const bar = document.querySelector('.topbar');
    const fixed = bar?.closest('.preview-sticky') ?? bar;
    const measure = () => {
      const top = fixed && getComputedStyle(fixed).position === 'sticky' ? fixed.getBoundingClientRect().height : 0;
      el.style.setProperty('--yg-head-top', `${Math.round(top)}px`);
    };
    measure();
    window.addEventListener('resize', measure);
    const observer = typeof ResizeObserver === 'undefined' || !fixed ? null : new ResizeObserver(measure);
    if (observer && fixed) observer.observe(fixed);
    return () => {
      b.removeEventListener('scroll', fromBody);
      h.removeEventListener('scroll', fromHead);
      window.removeEventListener('resize', measure);
      observer?.disconnect();
    };
  }, [shown]);
  return { wrap, head, body };
}

/**
 * Jahresübersicht (Issue #112, R14): eine Spalte je Amt, nach Gruppen, eine Zeile je Jahr (neueste oben). Jede Amtszeit
 * ist ein Balken über ihre Jahre; gleichzeitige Amtszeiten eines Amts stehen nebeneinander. Laufende sind hervorgehoben,
 * Ehrungen tragen einen Stern. Seitlich scrollt nur das Raster, senkrecht die Seite; Kopf (Gruppen, Ämter) und Jahre
 * bleiben dabei stehen. Auf dem Handy schmaler (styles.css), quer über die ganze Breite; ein Tipp auf einen Balken zeigt
 * Jahre, Personen und Zusatz unten im Bild.
 */
export function YearGrid({
  groups,
  offices,
  thisYear = new Date().getFullYear(),
}: {
  groups: OfficeGroup[];
  offices: Office[];
  thisYear?: number;
}) {
  const [picked, setPicked] = useState<{ id: number; label: string } | null>(null);
  const years = yearRange(
    offices.flatMap((o) => o.terms),
    thisYear,
  );
  const { wrap, head, body } = useStickyHead(years.length > 0);
  if (years.length === 0) return <Empty>{t('Noch keine Einträge.')}</Empty>;
  const top = years[0];
  const row = (year: number) => 1 + (top - year);
  const ordered = [
    ...groups.map((g) => ({ key: `g${g.id}`, title: officeGroupTitle(g), offices: offices.filter((o) => o.group_id === g.id) })),
    { key: 'none', title: '', offices: offices.filter((o) => o.group_id === null) },
  ].filter((s) => s.offices.length > 0);
  const grouped = ordered.some((s) => s.title);
  const heads: ReactElement[] = []; // Kopf: Zeile 1 Gruppen, Zeile 2 Ämter
  const cells: ReactElement[] = [];
  const tracks: string[] = []; // Spalten der Ämter, Spalte 1 sind die Jahre
  let column = 2;
  for (const section of ordered) {
    const sectionStart = column;
    for (const o of section.offices) {
      const { bars, count } = lanes(o.terms, thisYear);
      // Breit genug, dass Bezeichnung und Namen nicht abgeschnitten werden (verteilt auf die Spuren des Amts)
      const title = officeTitle(o);
      const chars = columnChars(
        title,
        o.terms.flatMap((t) => t.holders.map((h) => h.name)),
      );
      const min = `max(var(--yg-col), calc(${(chars * 1.1) / count}ch + ${Math.ceil(16 / count)}px))`;
      for (let i = 0; i < count; i++) tracks.push(`minmax(${min}, 1fr)`);
      heads.push(
        <div key={`o${o.id}`} className="yg-office" style={{ gridColumn: `${column} / span ${count}`, gridRow: 2 }}>
          <span>
            <Title text={title} />
          </span>
        </div>,
      );
      for (const { term, lane, first, last } of bars) {
        const names = term.holders.map((h) => h.name).join(', ');
        const label = `${officeSingular(o)}: ${termYears(term)} · ${term.holders.map(nameWithCompanions).join(', ')}${term.note ? ` · ${term.note}` : ''}${term.honor ? ` · ${t('Ehrung')}` : ''}`;
        const style: CSSProperties = { gridColumn: column + lane, gridRow: `${row(last)} / ${row(first) + 1}` };
        cells.push(
          <div
            key={`t${term.id}`}
            className={`yg-bar${term.current ? ' current' : ''}${term.honor ? ' honor' : ''}`}
            style={style}
            title={label}
            role="listitem"
            aria-label={label}
            onClick={() => setPicked((p) => (p?.id === term.id ? null : { id: term.id, label }))}
          >
            <span className="yg-name">
              {term.honor ? '★ ' : ''}
              {names}
            </span>
          </div>,
        );
      }
      column += count;
    }
    // Ämter ohne Gruppe bekommen eine leere Zelle, damit beim Scrollen nichts durch die Kopfzeile scheint
    if (grouped) {
      heads.push(
        <div
          key={`h${section.key}`}
          className={`yg-group${section.title ? '' : ' empty'}`}
          style={{ gridColumn: `${sectionStart} / ${column}`, gridRow: 1 }}
        >
          <span>{section.title}</span>
        </div>,
      );
    }
  }
  // Kopf und Raster mit denselben Spalten, damit sie genau übereinanderstehen; Grundbreiten aus styles.css (Handy schmaler)
  const columns = `var(--yg-years) ${tracks.join(' ')}`;
  return (
    <>
      <p className="yg-rotate-hint muted small">
        {t('Tipp: Dreh das Handy quer, dann passen mehr {section} nebeneinander.', { section: sec.offices })}
      </p>
      <div className="year-grid-wrap" ref={wrap}>
        <div className="year-grid-head" ref={head} aria-hidden="true">
          <div
            className={`year-grid-header${grouped ? ' grouped' : ''}`}
            style={{ gridTemplateColumns: columns, gridTemplateRows: `${grouped ? 'auto' : '0'} auto` }}
          >
            {/* Ecke über den Jahren: deckt beim seitlichen Scrollen die Kopfzeilen ab */}
            <div className="yg-corner" style={{ gridRow: '1 / 3', gridColumn: 1 }} />
            {heads}
          </div>
        </div>
        <div className="year-grid-scroll" ref={body}>
          <div
            className="year-grid"
            role="list"
            aria-label={t('{section} nach Jahren', { section: sec.offices })}
            style={{ gridTemplateColumns: columns, gridTemplateRows: `repeat(${years.length}, minmax(var(--yg-row), auto))` }}
          >
            {years.map((y) => (
              <div
                key={y}
                className={`yg-year${y % 10 === 0 ? ' decade' : ''}`}
                style={{ gridRow: row(y), gridColumn: `1 / ${column}` }}
                aria-hidden="true"
              />
            ))}
            {years.map((y) => (
              <div
                key={`l${y}`}
                className={`yg-year-label${y % 10 === 0 ? ' decade' : ''}`}
                style={{ gridRow: row(y), gridColumn: 1 }}
                aria-hidden="true"
              >
                {y}
              </div>
            ))}
            {cells}
          </div>
        </div>
      </div>
      {picked && (
        <div className="yg-detail" role="status">
          <span>{picked.label}</span>
          <button type="button" className="yg-detail-close" aria-label={t('Schließen')} onClick={() => setPicked(null)}>
            ×
          </button>
        </div>
      )}
    </>
  );
}

/** Alle Ämter nach Gruppen; je Amt eine aufklappbare Karte mit dem Zeitstrahl, umschaltbar auf die Übersicht nach Jahren. */
export function OfficesView() {
  const { data, error, loading, reload } = useOffices();
  const [open, setOpen] = useEntryState<Set<number>>('offices-open', () => new Set());
  // Offene gemeinsame Amtszeiten; null = Vorgabe (defaultOpenJoint)
  const [jointOpen, setJointOpen] = useState<Set<number> | null>(null);
  const [view, setView] = useState(loadView);

  if (loading && !data) return <Loading />;
  if (error && !data) return <ErrorBox message={error} onRetry={reload} />;
  const offices = data?.offices ?? [];
  if (offices.length === 0) return <Empty>{t('Noch keine {section} eingetragen.', { section: sec.offices })}</Empty>;

  const toggle = (id: number) =>
    setOpen((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  const sections = [
    ...(data?.groups ?? []).map((g) => ({
      key: `g${g.id}`,
      title: officeGroupTitle(g),
      singular: officeGroupSingular(g),
      offices: offices.filter((o) => o.group_id === g.id),
      joint: g.joint_terms ? (data?.group_terms ?? []).filter((t) => t.group_id === g.id) : null,
    })),
    { key: 'none', title: '', singular: '', offices: offices.filter((o) => o.group_id === null), joint: null },
  ].filter((s) => s.offices.length > 0);
  const jointTerms = sections.flatMap((s) => s.joint ?? []);
  const jointIds = jointOpen ?? new Set(sections.flatMap((s) => (s.joint ? defaultOpenJoint(s.joint) : [])));
  const toggleJoint = (t: OfficeGroupTerm) => {
    const next = new Set(jointIds);
    if (next.has(t.id)) next.delete(t.id);
    else next.add(t.id);
    setJointOpen(next);
  };
  const all = offices.every((o) => open.has(o.id)) && jointTerms.every((t) => jointIds.has(t.id));

  const years = view === 'jahre';
  const choose = (next: 'chronik' | 'jahre') => {
    setView(next);
    try {
      localStorage.setItem(VIEW_KEY, next);
    } catch {
      // ohne Speicher (z. B. privates Fenster) gilt die Wahl nur bis zum Neuladen
    }
  };

  return (
    <div className="offices">
      <div className="button-row offices-tools">
        <div className="segmented" role="group" aria-label={t('Ansicht')}>
          <button type="button" className={!years ? 'active' : ''} aria-pressed={!years} onClick={() => choose('chronik')}>
            {t('Chronik')}
          </button>
          <button type="button" className={years ? 'active' : ''} aria-pressed={years} onClick={() => choose('jahre')}>
            {t('Jahre')}
          </button>
        </div>
        {!years && (
          <button
            type="button"
            className="btn btn-small btn-secondary"
            onClick={() => {
              setOpen(all ? new Set() : new Set(offices.map((o) => o.id)));
              setJointOpen(all ? new Set() : new Set(jointTerms.map((t) => t.id)));
            }}
          >
            {all ? t('Alle zuklappen') : t('Alle aufklappen')}
          </button>
        )}
      </div>
      {years && <YearGrid groups={data?.groups ?? []} offices={offices} />}
      {!years &&
        sections.map((s) => (
          <section key={s.key} className="office-group">
            {s.title && <h2 className="section-title">{s.title}</h2>}
            {s.joint && (
              <JointTerms
                terms={s.joint}
                offices={s.offices}
                group={s.singular}
                isOpen={(t) => jointIds.has(t.id)}
                onToggle={toggleJoint}
              />
            )}
            {/* Mit gemeinsamen Amtszeiten nur noch, was nicht dazugehört (z. B. Ehrungen) je Amt */}
            {(s.joint
              ? s.offices.map((o) => ({ ...o, terms: o.terms.filter((t) => !t.group_term_id) })).filter((o) => o.terms.length > 0)
              : s.offices
            ).map((o) => (
              <OfficeCard key={o.id} office={o} open={open.has(o.id)} onToggle={() => toggle(o.id)} />
            ))}
          </section>
        ))}
    </div>
  );
}

/**
 * Alle Amtszeiten einer Person über alle Ämter, als ein Zeitstrahl (laufende zuerst, dann nach Beginn). Je Karte die
 * Einzahl des Amts („Kompaniekönig“: eigene Einzahl oder verknüpfter Titel), sonst seine Bezeichnung; ohne Gruppe.
 * Als Begleitperson steht die Amtszeit auch dabei, mit „(Begleitung)“.
 */
export function personEntries(data: OfficesOverview | null | undefined, userId: number): TimelineEntry[] {
  const out: TimelineEntry[] = [];
  for (const o of data?.offices ?? []) {
    for (const term of o.terms) {
      const office = officeSingular(o);
      if (term.holders.some((h) => h.user_id === userId)) {
        out.push({ key: term.id, term, office });
      } else if (term.holders.some((h) => h.companions?.some((c) => c.user_id === userId))) {
        out.push({ key: term.id, term, office: t('{office} (Begleitung)', { office }) });
      }
    }
  }
  return out.sort(
    (a, b) =>
      Number(b.term.current) - Number(a.term.current) ||
      b.term.start_year - a.term.start_year ||
      (b.term.end_year ?? Infinity) - (a.term.end_year ?? Infinity),
  );
}

/**
 * Kleiner Zeitstrahl „Ämter von …“ (Mitgliederliste, Meins, Mitgliedsdetails); wer das Amt mit der Person teilte, führt
 * zu seiner Seite (to, ohne Angabe die öffentliche).
 */
export function PersonOffices({
  userId,
  empty,
  to,
  joined,
}: {
  userId: number;
  empty: string;
  to?: PersonPath;
  /**
   * Eintritt, wie ihn der Betrachter sehen darf („2005“ oder „2005-04-01“): als eigener Punkt im Zeitstrahl. Die Aufrufer
   * reichen nur weiter, was der Server ihnen schon gibt; was die Person nicht zeigt, kommt gar nicht erst an.
   */
  joined?: string | null;
}) {
  const { data, error, loading, reload } = useOffices();
  if (loading && !data) return <Loading shape="text" />;
  if (error && !data) return <ErrorBox message={error} onRetry={reload} />;
  let entries = personEntries(data, userId);
  const joinYear = joinYearOf(joined);
  if (joined && joinYear !== null) {
    // Ein Punkt (ein Jahr) ohne Inhaber; das ganze Datum steht als Zusatz darunter, wenn es eingetragen ist.
    const term: OfficeTerm = {
      id: 0,
      kind: 'point',
      start_year: joinYear,
      end_year: joinYear,
      note: joined.length > 4 ? formatYearOrDate(joined) : '',
      honor: false,
      current: false,
      holders: [],
    };
    entries = insertJoin(entries, joinYear, { key: 'join', term, office: t('Eintritt'), join: true });
  }
  if (entries.length === 0) return <Empty>{empty}</Empty>;
  return <Timeline label={sec.offices} entries={entries} self={userId} to={to} />;
}
