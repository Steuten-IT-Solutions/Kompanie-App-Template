import { useState, type FormEvent } from 'react';
import { api, ApiError, personFactor, type CatalogItem, type MemberSummary, type OpenPenalty } from '../../api';
import { formatEuro, formatPoints, parseEuroToCents, todayYmd } from '../../format';
import { goBack, navigate } from '../../router';
import { Caps, Empty, ErrorBox, Loading, MemberPicker, StatCard, useAsync } from '../../ui';
import { sources } from '../../viewData';
import { newRequestId, type BookingKind, type PendingBooking } from '../../bookingOutbox';
import { bookingOutbox, usePendingBookings } from '../../bookingSync';
import { queuedMessage, shouldQueue } from '../../offlineQueue';
import { askPersistentStorage } from '../../offlineRejectedStore';
import { markSaved } from '../../unsaved';
import { PenaltyRow } from '../Strafen';
import { newlyDue } from '../../promotionCheck';
import { promotionsAllowed, refreshPromotions, setReached } from '../../promotionsDue';
import { localeTag, t, tn } from '../../i18n';
import { sec } from './gemeinsam';

/* ------------------------------------------------------------------ */

function useMembersAndCatalog() {
  return useAsync(sources.membersAndCatalog.load, sources.membersAndCatalog.deps, sources.membersAndCatalog.key);
}

/** Aus einer Anwesenheitsliste: Liste laden, dann das Formular mit den Anwesenden bzw. Fehlenden. */
export function FromAttendance({ listId, kind, onToast }: { listId: number; kind: 'punkte' | 'strafe'; onToast: (msg: string) => void }) {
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

export function GivePoints({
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

export function GivePenalty({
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
export function OpenPenalties({ onToast }: { onToast: (msg: string) => void }) {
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
