// Zu- und Absagen bei Terminen des internen Kalenders: Knöpfe unter dem Termin, im aufgeklappten Termin der Kasten
// „Deine Zusage“ (Hinweis, Begleitung) und für alle mit view_responses die Namen in einem Fenster. Der Server prüft Recht
// und Frist (EventResponseService).
import { useEffect, useRef, useState } from 'react';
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
import { ErrorBox, Loading, Sheet } from './ui';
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

/** `onShowList`: Die Zahlen („10 Zusagen“) öffnen für alle mit view_responses die Namen (ResponseListSheet). */
export function ResponseBar({
  ev,
  onChange,
  onShowList,
}: {
  ev: CalendarEvent;
  onChange: (ev: CalendarEvent) => void;
  onShowList?: () => void;
}) {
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
      {counts && r.can_list && onShowList ? (
        <p className="event-response-counts small">
          <button type="button" className="btn btn-link inline-link event-counts-link" onClick={onShowList}>
            {counts}
          </button>
          {r.open && until && <span className="muted"> · {until}</span>}
        </p>
      ) : (
        (counts || (until && r.open)) && (
          <p className="event-response-counts small muted">{[counts, r.open ? until : ''].filter(Boolean).join(' · ')}</p>
        )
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

/** Wie lange nach dem letzten Tipp auf − oder + die Zahl der Begleitpersonen gespeichert wird (ms). */
const GUESTS_SAVE_DELAY = 800;

/**
 * Im aufgeklappten Termin, nach der eigenen Antwort: Kasten „Deine Zusage“ bzw. „Deine Absage“. Der Hinweis steht erst
 * hinter „+ Hinweis hinzufügen“ (die meisten geben keinen), ein gespeicherter Hinweis als Text mit „Ändern“. Die
 * Begleitung stellt man mit − und + ein; gespeichert wird kurz nach dem letzten Tipp, damit mehrere Tipps eine Anfrage
 * ergeben.
 */
export function ResponseDetails({ ev, onChange }: { ev: CalendarEvent; onChange: (ev: CalendarEvent) => void }) {
  const pending = usePendingResponse(responseKey(ev));
  // Ausgeschaltet (Einstellungen → Kalender) keine Knöpfe, auch nicht aus offline gespeicherten Terminen
  const r = ev.responses && eventResponsesOn() ? applyPendingResponse(ev.responses, pending) : undefined;
  const [note, setNote] = useState(r?.note ?? '');
  const [editing, setEditing] = useState(false);
  const [guests, setGuests] = useState(r?.guests ?? 0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const saved = r?.guests ?? 0;
  // Neuester Stand für den verzögerten Speicherauftrag, ohne ihn bei jedem Neuzeichnen neu zu starten
  const latest = useRef({ ev, note: r?.note ?? '', onChange });
  latest.current = { ev, note: r?.note ?? '', onChange };

  // Begleitung nicht offline vormerken: Ob die Plätze reichen, kann nur der Server sagen.
  useEffect(() => {
    if (guests === saved) return;
    const timer = window.setTimeout(() => {
      const { ev: current, note: currentNote, onChange: done } = latest.current;
      setBusy(true);
      setError(null);
      api
        .respondEvent(responseKey(current), 'yes', currentNote, undefined, guests)
        .then(done, (e: Error) => {
          setError(e.message);
          setGuests(saved);
        })
        .finally(() => setBusy(false));
    }, GUESTS_SAVE_DELAY);
    return () => window.clearTimeout(timer);
  }, [guests, saved]);

  if (!r || !(r.can_respond && r.open && r.mine !== null)) return null;
  // Begleitung (Issue #573): nach der Zusage, nur als Zahl
  const canGuests = r.mine !== 'no' && (!!r.guests_allowed || saved > 0);

  async function saveNote() {
    const status = asStatus(r?.mine ?? null);
    if (!status) return;
    setBusy(true);
    setError(null);
    if (await send(ev, status, note.trim(), onChange, setError)) setEditing(false);
    setBusy(false);
  }

  return (
    <div className="event-mine">
      <p className="event-mine-title">{r.mine === 'no' ? t('Deine Absage') : t('Deine Zusage')}</p>
      {!editing &&
        (r.note ? (
          <p className="event-mine-note">
            <span>{r.note}</span>{' '}
            <button
              type="button"
              className="btn btn-link inline-link"
              onClick={() => {
                setNote(r.note);
                setEditing(true);
              }}
            >
              {t('Ändern')}
            </button>
          </p>
        ) : (
          <button
            type="button"
            className="btn btn-link inline-link"
            onClick={() => {
              setNote('');
              setEditing(true);
            }}
          >
            {t('+ Hinweis hinzufügen')}
          </button>
        ))}
      {editing && (
        <div className="stack">
          <label className="field">
            <span>{r.mine === 'no' ? t('Hinweis zu deiner Absage') : t('Hinweis zu deiner Zusage')}</span>
            <input
              type="text"
              maxLength={191}
              value={note}
              placeholder={t('z. B. komme später')}
              autoFocus
              onChange={(e) => setNote(e.target.value)}
            />
          </label>
          <div className="button-row">
            <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => setEditing(false)}>
              {t('Abbrechen')}
            </button>
            <button type="button" className="btn btn-primary" disabled={busy || note.trim() === r.note} onClick={() => void saveNote()}>
              {busy ? t('Speichert …') : t('Speichern')}
            </button>
          </div>
        </div>
      )}
      {canGuests && (
        <div className="event-guests-row">
          <span id={`event-guests-${ev.id}`}>{t('Begleitpersonen')}</span>
          <span className="stepper" role="group" aria-labelledby={`event-guests-${ev.id}`}>
            <button
              type="button"
              className="icon-btn"
              aria-label={t('Eine Begleitperson weniger')}
              disabled={guests <= 0}
              onClick={() => setGuests(Math.max(0, guests - 1))}
            >
              −
            </button>
            <output className="stepper-value" aria-live="polite">
              {guests}
            </output>
            <button type="button" className="icon-btn" aria-label={t('Eine Begleitperson mehr')} onClick={() => setGuests(guests + 1)}>
              +
            </button>
          </span>
        </div>
      )}
      {error && (
        <p className="form-error small" role="alert">
          {error}
        </p>
      )}
    </div>
  );
}

/** Wer wie geantwortet hat (view_responses), in einem Fenster: Die Liste kann lang sein und soll die Karte nicht strecken. */
export function ResponseListSheet({ ev, onClose }: { ev: CalendarEvent; onClose: () => void }) {
  const [list, setList] = useState<EventResponseOverview | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    let alive = true;
    api.eventResponses(ev.id).then(
      (l) => alive && setList(l),
      (e: Error) => alive && setError(e.message),
    );
    return () => {
      alive = false;
    };
  }, [ev.id]);
  return (
    <Sheet title={t('Rückmeldungen')} onClose={onClose}>
      <p className="muted event-response-sheet-title">{ev.title}</p>
      {error ? <ErrorBox message={error} /> : !list ? <Loading shape="text" /> : <ResponseNames list={list} />}
    </Sheet>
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
