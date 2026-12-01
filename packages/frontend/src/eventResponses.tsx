// Zu- und Absagen bei Terminen des internen Kalenders: Knöpfe unter dem Termin, Hinweis und (für alle, die Termine
// pflegen) die Namen im aufgeklappten Termin. Der Server prüft Recht und Frist (EventResponseService).
import { useState } from 'react';
import {
  api,
  ApiError,
  eventResponsesOn,
  type CalendarEvent,
  type EventResponseOverview,
  type EventResponses,
  type ResponseStatus,
} from './api';
import { applyPendingResponse, pendingFor, responseKey } from './responseOutbox';
import { shouldQueue } from './offlineQueue';
import { askPersistentStorage } from './offlineRejectedStore';
import { responseOutbox, usePendingResponse } from './responseSync';
import { formatDate } from './format';
import { ErrorBox, Loading } from './ui';
import { t, tn } from './i18n';

/**
 * „3 Zusagen (+2 Begleitung) · 1 Absage · 5 von 80 Plätzen belegt · 2 auf der Warteliste“; leer, wenn noch niemand
 * geantwortet hat und die Plätze nicht begrenzt sind.
 */
export function responseCounts(r: EventResponses): string {
  const parts = [];
  if (r.yes > 0) {
    const yes = tn('{count} Zusage', '{count} Zusagen', r.yes);
    parts.push(r.yes_guests ? tn('{yes} (+{count} Begleitung)', '{yes} (+{count} Begleitung)', r.yes_guests, { yes }) : yes);
  }
  if (r.no > 0) parts.push(tn('{count} Absage', '{count} Absagen', r.no));
  if (r.capacity) parts.push(t('{taken} von {capacity} Plätzen belegt', { taken: r.taken ?? 0, capacity: r.capacity }));
  if (r.waiting) parts.push(tn('{count} auf der Warteliste', '{count} auf der Warteliste', r.waiting));
  return parts.join(' · ');
}

/** Für den Server: Auf der Warteliste ist man zugesagt. */
const asStatus = (mine: EventResponses['mine']): ResponseStatus | null => (mine === 'wait' ? 'yes' : mine);

/**
 * Zusagen und Absagen direkt unter dem Termin. Ein Tipp auf die gewählte Antwort nimmt sie zurück. Nach Ablauf der Frist
 * nur noch die eigene Antwort und die Zähler.
 */
/**
 * Antwort senden; scheitert das aus einem Grund, den ein späterer Versuch behebt (keine Verbindung, keine Antwort in
 * der Zeit, Server gestört, Sitzung abgelaufen), vormerken (responseOutbox.ts) und später übertragen. Gesendet und
 * vorgemerkt wird unter der stabilen Kennung des Termins (responseKey), die auch nach dem Verschieben eines Termins
 * aus iCal gilt. true: gesendet oder vorgemerkt.
 */
async function send(
  ev: CalendarEvent,
  status: ResponseStatus | null,
  note: string,
  onChange: (ev: CalendarEvent) => void,
  setError: (msg: string | null) => void,
): Promise<boolean> {
  const server = ev.responses!;
  const key = responseKey(ev);
  const before = responseOutbox.get(key);
  try {
    const next = status === null ? await api.withdrawResponse(key) : await api.respondEvent(key, status, note);
    // Gesendet: Eine ältere Vormerkung ist damit überholt.
    if (before) responseOutbox.remove(key, before);
    onChange(next);
    return true;
  } catch (e) {
    if (e instanceof ApiError && shouldQueue(e) && responseOutbox.set(key, pendingFor(server, status, note, ev.title, Date.now()))) {
      askPersistentStorage();
      return true;
    }
    setError((e as Error).message);
    return false;
  }
}

/** Hinweis, solange eine offline vorgemerkte Antwort noch nicht übertragen ist. */
function PendingHint() {
  return (
    <p className="event-response-pending small">{t('Noch nicht übertragen – die App sendet es, sobald die Verbindung wieder klappt.')}</p>
  );
}

export function ResponseBar({ ev, onChange }: { ev: CalendarEvent; onChange: (ev: CalendarEvent) => void }) {
  const pending = usePendingResponse(responseKey(ev));
  // Ausgeschaltet (Einstellungen → Kalender) keine Knöpfe, auch nicht aus offline gespeicherten Terminen
  const r = ev.responses && eventResponsesOn() ? applyPendingResponse(ev.responses, pending) : undefined;
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  if (!r) return null;
  const counts = responseCounts(r);

  const current = asStatus(r.mine);

  async function choose(status: ResponseStatus) {
    if (!r) return;
    setBusy(true);
    setError(null);
    await send(ev, current === status ? null : status, r.note, onChange, setError);
    setBusy(false);
  }

  const choice = (status: ResponseStatus, label: string, chosen: string) => (
    <button
      type="button"
      className={`btn event-response event-response-${status}${current === status ? ' chosen' : ''}`}
      aria-pressed={current === status}
      disabled={busy}
      onClick={() => void choose(status)}
    >
      {current === status ? chosen : label}
    </button>
  );

  const until = ev.respond_until ? t('Zu- und absagen bis {date}', { date: formatDate(ev.respond_until) }) : '';
  return (
    <div className="event-responses">
      {r.can_respond && r.open && (
        <div className="event-response-row" role="group" aria-label={t('Rückmeldung zu {title}', { title: ev.title })}>
          {choice('yes', t('Zusagen'), r.mine === 'wait' ? t('Warteliste') : t('Zugesagt'))}
          {choice('no', t('Absagen'), t('Abgesagt'))}
        </div>
      )}
      {r.can_respond && !r.open && (
        <p className="event-response-closed small">
          {r.mine === 'yes'
            ? t('Du hast zugesagt.')
            : r.mine === 'wait'
              ? t('Du stehst auf der Warteliste.')
              : r.mine === 'no'
                ? t('Du hast abgesagt.')
                : t('Zu- und absagen ist nicht mehr möglich.')}
        </p>
      )}
      {r.mine === 'wait' && r.open && r.position && (
        <p className="event-response-waiting small">
          {t(
            'Alle Plätze sind belegt. Du stehst auf Platz {position} der Warteliste und rückst automatisch nach, sobald ein Platz frei wird.',
            {
              position: r.position,
            },
          )}
        </p>
      )}
      {(counts || (until && r.open)) && (
        <p className="event-response-counts small muted">{[counts, r.open ? until : ''].filter(Boolean).join(' · ')}</p>
      )}
      {pending && <PendingHint />}
      {error && (
        <p className="form-error small" role="alert">
          {error}
        </p>
      )}
    </div>
  );
}

/** Im aufgeklappten Termin: eigener Hinweis (nach der Antwort) und für alle, die Termine pflegen, wer wie geantwortet hat. */
export function ResponseDetails({ ev, onChange }: { ev: CalendarEvent; onChange: (ev: CalendarEvent) => void }) {
  const pending = usePendingResponse(responseKey(ev));
  // Ausgeschaltet (Einstellungen → Kalender) keine Knöpfe, auch nicht aus offline gespeicherten Terminen
  const r = ev.responses && eventResponsesOn() ? applyPendingResponse(ev.responses, pending) : undefined;
  const [note, setNote] = useState(r?.note ?? '');
  const [guests, setGuests] = useState(String(r?.guests ?? 0));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [list, setList] = useState<EventResponseOverview | null>(null);
  const [listError, setListError] = useState<string | null>(null);
  const [listOpen, setListOpen] = useState(false);
  if (!r) return null;
  const canNote = r.can_respond && r.open && r.mine !== null;
  // Begleitung (Issue #573): nach der Zusage im aufgeklappten Termin, nur als Zahl
  const canGuests = canNote && r.mine !== 'no' && (!!r.guests_allowed || (r.guests ?? 0) > 0);
  const guestCount = /^\d+$/.test(guests.trim()) ? Number(guests.trim()) : null;

  async function saveNote() {
    const status = asStatus(r?.mine ?? null);
    if (!status) return;
    setBusy(true);
    setError(null);
    await send(ev, status, note, onChange, setError);
    setBusy(false);
  }

  // Nicht offline vorgemerkt: Ob die Plätze reichen, kann nur der Server sagen.
  async function saveGuests() {
    if (guestCount === null) return;
    setBusy(true);
    setError(null);
    try {
      onChange(await api.respondEvent(responseKey(ev), 'yes', r?.note ?? '', undefined, guestCount));
    } catch (e) {
      setError((e as Error).message);
    }
    setBusy(false);
  }

  async function toggleList() {
    if (listOpen) return setListOpen(false);
    setListOpen(true);
    setListError(null);
    try {
      setList(await api.eventResponses(ev.id));
    } catch (e) {
      setListError((e as Error).message);
    }
  }

  return (
    <>
      {canNote && (
        <div className="event-response-note stack">
          <label className="field">
            <span>{r.mine === 'yes' ? t('Hinweis zu deiner Zusage (optional)') : t('Hinweis zu deiner Absage (optional)')}</span>
            <input
              type="text"
              maxLength={191}
              value={note}
              placeholder={t('z. B. komme später')}
              onChange={(e) => setNote(e.target.value)}
            />
          </label>
          {note.trim() !== r.note && (
            <button type="button" className="btn btn-secondary btn-block" disabled={busy} onClick={() => void saveNote()}>
              {busy ? t('Speichert …') : t('Hinweis speichern')}
            </button>
          )}
          {canGuests && (
            <label className="field event-response-guests">
              <span>{t('Begleitpersonen (Anzahl)')}</span>
              <input type="number" inputMode="numeric" min={0} step={1} value={guests} onChange={(e) => setGuests(e.target.value)} />
            </label>
          )}
          {canGuests && guestCount !== null && guestCount !== (r.guests ?? 0) && (
            <button type="button" className="btn btn-secondary btn-block" disabled={busy} onClick={() => void saveGuests()}>
              {busy ? t('Speichert …') : t('Begleitung speichern')}
            </button>
          )}
          {error && (
            <p className="form-error small" role="alert">
              {error}
            </p>
          )}
        </div>
      )}
      {r.can_list && (
        <div className="event-response-list stack">
          <button type="button" className="btn btn-secondary btn-block" aria-expanded={listOpen} onClick={() => void toggleList()}>
            {listOpen ? t('Rückmeldungen ausblenden') : t('Rückmeldungen ansehen')}
          </button>
          {listOpen && (listError ? <ErrorBox message={listError} /> : !list ? <Loading shape="text" /> : <ResponseNames list={list} />)}
        </div>
      )}
    </>
  );
}

function ResponseNames({ list }: { list: EventResponseOverview }) {
  const group = (title: string, people: { id: number; name: string; note?: string; late?: boolean; guests?: number }[]) => (
    <section className="event-response-group">
      <h4>
        {title} ({people.length})
      </h4>
      {people.length === 0 ? (
        <p className="small muted">{t('Niemand')}</p>
      ) : (
        <ul>
          {people.map((p) => (
            <li key={p.id}>
              {p.name}
              {!!p.guests && <span> {tn('(+{count} Begleitung)', '(+{count} Begleitung)', p.guests)}</span>}
              {p.note && <span className="muted"> – {p.note}</span>}
              {p.late && <span className="muted"> ({t('nachträglich übertragen')})</span>}
            </li>
          ))}
        </ul>
      )}
    </section>
  );
  return (
    <div className="event-response-groups">
      {group(t('Zugesagt'), list.yes)}
      {list.waiting && list.waiting.length > 0 && group(t('Warteliste'), list.waiting)}
      {group(t('Abgesagt'), list.no)}
      {group(t('Noch keine Rückmeldung'), list.none)}
    </div>
  );
}
