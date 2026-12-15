import { useEffect, useMemo, useState } from 'react';
import { api, can, config, eventKindTag, eventKinds, eventResponsesOn } from '../api';
import { CollapsibleKindChecks, kindsOf } from '../eventKindChecks';
import { kindName } from '../names';
import GuestPushButton from '../GuestPushButton';
import { birthdaysVisible, UpcomingBirthdays, UpcomingBirthdaysCard, useUpcomingBirthdays } from '../upcomingBirthdays';
import { navigate, useEntryState } from '../router';
import { eventEnd, eventStart, formatEventWhen, formatMonth, shortMonth } from '../format';
import { downloadIcs } from '../ics';
import { t, tn } from '../i18n';
import { UntranslatedNote } from '../language';
import { mapLinkTarget, mapPlatform, mapSearchUrl } from '../address';
import { useFocusEntry } from '../focus';
import { Empty, ErrorBox, Loading, useAsync } from '../ui';
import { hasEvents, prefetcher, prefetchOnTap, sources, type EventLike } from '../viewData';
import { ResponseBar, ResponseDetails } from '../eventResponses';
import { EventAttachments } from '../eventAttachments';
import { pruneEventFileCache } from '../offline';
import { previewRole } from '../preview';
import { CalendarFeedButton } from '../calendarFeed';
import type { CalendarEvent } from '../api';

/** Interne Termine in der App pflegen: Quelle „In der App“ und das Recht dazu. */
export const canManageCalendar = (): boolean => !!config?.calendarInApp && !!config.features.calendar && can('manage_calendar');

/** Terminart am Termin wählen: wer Termine pflegt (manage_calendar), bei jeder Quelle des Kalenders. */
const canSetKind = (): boolean => !!config?.features.calendar && can('manage_calendar') && eventKinds().length > 0;

/** Begleitung und Plätze am Termin einstellen (Issue #573): wer Termine pflegt, bei jeder Quelle, mit Zu- und Absagen. */
const canSetPlaces = (ev: CalendarEvent): boolean =>
  !!config?.features.calendar && can('manage_calendar') && eventResponsesOn() && !!ev.responses && 'guests_allowed' in ev.responses;

/** `focus`: Kennung eines Termins aus der Adresse termine/termin/<id> (Ziel einer Benachrichtigung, Issue #190). */
export default function Termine({ focus, onToast }: { focus?: string; onToast: (msg: string) => void }) {
  // Geburtstage (Issue #1): „Anstehende Geburtstage“ oben; ohne Termine die einzige Karte.
  if (!hasEvents()) return <UpcomingBirthdays always />;
  return <EventList focus={focus} onToast={onToast} />;
}

function EventList({ focus, onToast }: { focus?: string; onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(sources.termine.load, sources.termine.deps, sources.termine.key);
  // Nach einer Zu- oder Absage: den Termin in der Liste (und im Zwischenspeicher) ersetzen.
  const replace = (ev: CalendarEvent) => setData((data ?? []).map((e) => (e.id === ev.id ? { ...e, responses: ev.responses } : e)));
  // Nach dem Setzen der Terminart: nur die Art übernehmen (der Vorschlag entfällt mit einer gesetzten Art).
  const replaceKinds = (id: string, kinds: string[]) =>
    setData(
      (data ?? []).map((e) =>
        e.id === id
          ? { ...e, kind: kinds[0] ?? null, kinds, ...(kinds.length > 0 ? { kind_suggestion: null, kind_suggestions: [] } : {}) }
          : e,
      ),
    );
  // Geburtstage gleichzeitig laden und erst mit den Terminen zeigen: Sonst taucht die Karte oben nachträglich auf und
  // schiebt die Liste nach unten.
  const showBirthdays = birthdaysVisible();
  const upcoming = useUpcomingBirthdays(showBirthdays);
  const birthdays = showBirthdays ? <UpcomingBirthdaysCard state={upcoming} /> : null;
  const [open, setOpen] = useEntryState<string | null>('events-open', null);
  // Offline gespeicherte Anhänge nur behalten, solange sie an einem kommenden Termin hängen. Nicht in der Vorschau:
  // Dort sähe die Liste vielleicht weniger, die gespeicherten Anhänge des Admins blieben aber.
  useEffect(() => {
    if (data && !previewRole())
      void pruneEventFileCache(data.flatMap((ev) => (ev.attachments ?? []).flatMap((a) => (a.url ? [a.url] : []))));
  }, [data]);

  const groups = useMemo(() => {
    const now = new Date();
    now.setHours(0, 0, 0, 0);
    const upcoming = (data ?? []).filter((ev) => eventEnd(ev) >= now);
    const map = new Map<string, EventLike[]>();
    for (const ev of upcoming) {
      const s = eventStart(ev);
      const key = `${s.getFullYear()}-${String(s.getMonth()).padStart(2, '0')}`;
      if (!map.has(key)) map.set(key, []);
      map.get(key)!.push(ev);
    }
    return Array.from(map.values());
  }, [data]);

  // Der Termin aus der Benachrichtigung: hinscrollen, aufklappen und kurz hervorheben, sobald die Liste steht.
  const ready = !!data && !error && !(showBirthdays && upcoming.loading && !upcoming.data);
  const flash = useFocusEntry(focus, ready && groups.some((evs) => evs.some((ev) => ev.id === focus)));
  useEffect(() => {
    if (flash) setOpen(flash);
  }, [flash]);

  const canManage = can('manage_events') && !!config?.features.events;
  const canCalendar = canManageCalendar();
  // Wer Termine pflegt, öffnet die Seite dahinter oft: im Leerlauf vorab laden, beim Antippen sofort.
  useEffect(() => {
    if (canManage) void prefetcher.idle([sources.eventsSource]);
    if (canCalendar) void prefetcher.idle([sources.calendarEntries]);
  }, [canManage, canCalendar]);
  // Kalender-Abo (Issue #571): für alle mit Abo, über den Knöpfen zum Pflegen
  const manage = (
    <>
      <CalendarFeedButton onToast={onToast} />
      {canManage || canCalendar ? (
        <>
          {canCalendar && (
            <button
              className="btn btn-secondary btn-block manage-events"
              onClick={() => navigate('termine/kalender')}
              {...prefetchOnTap(sources.calendarEntries)}
            >
              {t('Internen Kalender verwalten')}
            </button>
          )}
          {canManage && (
            <button
              className="btn btn-secondary btn-block manage-events"
              onClick={() => navigate('termine/verwalten')}
              {...prefetchOnTap(sources.eventsSource)}
            >
              {t('Öffentliche Termine verwalten')}
            </button>
          )}
        </>
      ) : null}
    </>
  );

  const notify = <GuestPushButton label={t('Bei neuen Terminen benachrichtigen')} />;

  if ((loading && !data) || (showBirthdays && upcoming.loading && !upcoming.data)) return <Loading shape="events" />;
  if (error)
    return (
      <>
        {birthdays}
        <ErrorBox message={error} onRetry={reload} />
      </>
    );
  if (groups.length === 0)
    return (
      <>
        {birthdays}
        {manage}
        <Empty>{t('Zurzeit steht nichts an.')}</Empty>
        {notify}
      </>
    );

  const platform = mapPlatform();
  return (
    <div className="events">
      {birthdays}
      {manage}
      {groups.map((evs) => (
        <section key={evs[0].id} className="month">
          <h2 className="month-title">{formatMonth(eventStart(evs[0]))}</h2>
          <ul className="card-list">
            {evs.map((ev) => {
              const s = eventStart(ev);
              const isOpen = open === ev.id;
              const map = isOpen ? mapSearchUrl(ev.location, platform) : null;
              return (
                <li key={ev.id} className={`card event ${isOpen ? 'open' : ''} ${flash === ev.id ? 'focused' : ''}`} data-focus-id={ev.id}>
                  <button className="event-head" onClick={() => setOpen(isOpen ? null : ev.id)} aria-expanded={isOpen}>
                    <div className="date-badge" aria-hidden="true">
                      <span className="day">{s.getDate()}</span>
                      <span className="mon">{shortMonth(s)}</span>
                    </div>
                    <div className="event-main">
                      <div className="event-title">
                        {ev.title}{' '}
                        {kindsOf(ev)
                          .filter(eventKindTag)
                          .map((k) => (
                            <span key={k} className="badge event-kind">
                              {kindName(k)}
                            </span>
                          ))}
                      </div>
                      <div className="event-when">{formatEventWhen(ev)}</div>
                      {ev.location && <div className="event-where">{ev.location}</div>}
                    </div>
                  </button>
                  <ResponseBar ev={ev} onChange={replace} />
                  {isOpen && (
                    <div className="event-body">
                      <UntranslatedNote untranslated={ev.untranslated} />
                      {ev.description && <p className="event-desc">{ev.description}</p>}
                      <EventAttachments ev={ev} />
                      {canSetKind() && <KindPicker ev={ev} onChange={replaceKinds} />}
                      {canSetPlaces(ev) && <PlacesPicker ev={ev} onChange={replace} />}
                      <ResponseDetails ev={ev} onChange={replace} />
                      <div className="event-actions">
                        <button className="btn btn-secondary" onClick={() => downloadIcs(ev)}>
                          {t('In meinen Kalender')}
                        </button>
                        {ev.url && (
                          <a className="btn btn-secondary" href={ev.url} target="_blank" rel="noreferrer">
                            {t('Mehr Infos')}
                          </a>
                        )}
                        {map && (
                          <a className="btn btn-secondary" href={map} {...mapLinkTarget(map)}>
                            {t('Karte')}
                          </a>
                        )}
                      </div>
                    </div>
                  )}
                </li>
              );
            })}
          </ul>
        </section>
      ))}
      {notify}
    </div>
  );
}

/**
 * Terminarten eines Termins ankreuzen (mehrere möglich); speichert sofort. Eingeklappt, bis man auf „Terminarten“ tippt;
 * dann stehen nur die gewählten Arten da. Ohne Art mit Vorschlag aus dem Titel (zählt erst übernommen).
 */
function KindPicker({ ev, onChange }: { ev: CalendarEvent; onChange: (id: string, kinds: string[]) => void }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // Während des Speicherns schon die neue Auswahl zeigen
  const [draft, setDraft] = useState<string[] | null>(null);
  const current = kindsOf(ev);
  const shown = draft ?? current;
  const listId = `event-kinds-${ev.id}`;
  const suggestions = ev.kind_suggestions ?? (ev.kind_suggestion ? [ev.kind_suggestion] : []);

  async function choose(kinds: string[]) {
    setBusy(true);
    setDraft(kinds);
    setError(null);
    try {
      const r = await api.setKindsOfEvent(ev.id, kinds);
      onChange(ev.id, kindsOf(r));
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setDraft(null);
      setBusy(false);
    }
  }

  return (
    <div className="event-kind-picker">
      <CollapsibleKindChecks id={listId} value={shown} disabled={busy} onChange={(kinds) => void choose(kinds)} />
      {current.length === 0 && suggestions.length > 0 && (
        <p className="small muted">
          {t('Vorschlag aus dem Titel: {kinds}.', { kinds: suggestions.map((k) => kindName(k)).join(', ') })}{' '}
          <button type="button" className="btn btn-link inline-link" disabled={busy} onClick={() => void choose(suggestions)}>
            {t('Übernehmen')}
          </button>
        </p>
      )}
      {error && (
        <p className="form-error" role="alert">
          {error}
        </p>
      )}
    </div>
  );
}

/**
 * Begleitung und Plätze eines Termins (Issue #573): eingeklappt, bis man auf „Begleitung und Plätze“ tippt. Plätze
 * begrenzen zählt jede Zusage und jede Begleitperson; wer nicht mehr passt, kommt auf die Warteliste.
 */
function PlacesPicker({ ev, onChange }: { ev: CalendarEvent; onChange: (ev: CalendarEvent) => void }) {
  const r = ev.responses!;
  const [open, setOpen] = useState(false);
  const [guests, setGuests] = useState(!!r.guests_allowed);
  const [limit, setLimit] = useState(r.capacity != null);
  const [capacity, setCapacity] = useState(r.capacity != null ? String(r.capacity) : '');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const summary = [r.guests_allowed ? t('Begleitung erlaubt') : '', r.capacity ? tn('{count} Platz', '{count} Plätze', r.capacity) : '']
    .filter(Boolean)
    .join(' · ');

  async function save() {
    const n = limit ? Number(capacity) : null;
    if (limit && (!Number.isInteger(n) || (n ?? 0) < 1)) {
      setError(t('Bitte die Zahl der Plätze angeben.'));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      onChange(await api.setEventPlaces(ev.id, guests, n));
      setOpen(false);
    } catch (e) {
      setError((e as Error).message);
    }
    setBusy(false);
  }

  return (
    <div className="event-places stack">
      <button type="button" className="btn btn-secondary btn-block" aria-expanded={open} onClick={() => setOpen(!open)}>
        {summary ? t('Begleitung und Plätze: {summary}', { summary }) : t('Begleitung und Plätze')}
      </button>
      {open && (
        <div className="event-places-form stack">
          <label className="toggle">
            <input type="checkbox" checked={guests} onChange={(e) => setGuests(e.target.checked)} />
            <span>{t('Begleitpersonen erlauben')}</span>
          </label>
          <label className="toggle">
            <input type="checkbox" checked={limit} onChange={(e) => setLimit(e.target.checked)} />
            <span>{t('Plätze begrenzen')}</span>
          </label>
          {limit && (
            <label className="field">
              <span>{t('Anzahl der Plätze (Zusagen und Begleitung)')}</span>
              <input type="number" inputMode="numeric" min={1} step={1} value={capacity} onChange={(e) => setCapacity(e.target.value)} />
            </label>
          )}
          <button type="button" className="btn btn-primary btn-block" disabled={busy} onClick={() => void save()}>
            {busy ? t('Speichert …') : t('Speichern')}
          </button>
          {error && (
            <p className="form-error" role="alert">
              {error}
            </p>
          )}
        </div>
      )}
    </div>
  );
}
