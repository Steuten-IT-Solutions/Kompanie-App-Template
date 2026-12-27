import { useState } from 'react';
import { api } from './api';
import { t, tn } from './i18n';
import { MemberPicker, Sheet } from './ui';

// „Für Gäste ausblenden“ je Person: Haken im Formular, beim Mitglied und für mehrere auf einmal. Wer es darf und wo die
// Person dann fehlt, entscheidet der Server (Domain\GuestHiddenService).

export const guestHiddenLabel = () => t('Für Gäste ausblenden');

/** Haken in einem Formular (Anlegen, Freigeben); anfangs nicht gesetzt. */
export function GuestHiddenField({ checked, onChange }: { checked: boolean; onChange: (hidden: boolean) => void }) {
  return (
    <label className="toggle guest-hidden-toggle">
      <input type="checkbox" checked={checked} onChange={(e) => onChange(e.target.checked)} />
      {guestHiddenLabel()}
    </label>
  );
}

/** Erklärung zum Haken, eine Fassung für alle Stellen */
export function GuestHiddenHint() {
  return (
    <p className="muted small">
      {t(
        'Wer nicht zur Kompanie gehört, sieht die Person dann nicht: weder in Listen noch mit Foto, auch nicht auf der Webseite. Bei Ämtern steht „Nicht öffentlich“ statt des Namens.',
      )}
    </p>
  );
}

/** Beim Mitglied: speichert sofort. */
export function GuestHiddenPanel({
  id,
  name,
  hidden,
  editable,
  onChanged,
  onToast,
}: {
  id: number;
  name: string;
  hidden: boolean;
  editable: boolean;
  onChanged: () => void;
  onToast: (msg: string) => void;
}) {
  const [busy, setBusy] = useState(false);
  async function change(next: boolean) {
    setBusy(true);
    try {
      await api.setGuestHidden(id, next);
      onToast(next ? t('{name} ist für Gäste ausgeblendet', { name }) : t('{name} ist für Gäste sichtbar', { name }));
      onChanged();
    } catch (e) {
      onToast((e as Error).message);
    } finally {
      setBusy(false);
    }
  }
  return (
    <div className="guest-hidden-panel">
      <label className="toggle guest-hidden-toggle">
        <input type="checkbox" checked={hidden} disabled={busy || !editable} onChange={(e) => void change(e.target.checked)} />
        {guestHiddenLabel()}
      </label>
      <GuestHiddenHint />
    </div>
  );
}

export function GuestHiddenBadge() {
  return <span className="badge badge-no-access badge-guest-hidden">{t('für Gäste ausgeblendet')}</span>;
}

type Person = { id: number; name: string; guest_hidden?: boolean };

/** Mehrere auf einmal: Angehakt sind die ausgeblendeten Personen; gespeichert wird nur, was sich ändert. */
export function GuestHiddenSheet({
  people,
  onClose,
  onChanged,
  onToast,
}: {
  people: Person[];
  onClose: () => void;
  onChanged: () => void;
  onToast: (msg: string) => void;
}) {
  const [start] = useState(() => people.filter((p) => p.guest_hidden).map((p) => p.id));
  const [selected, setSelected] = useState(start);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const hide = selected.filter((id) => !start.includes(id));
  const show = start.filter((id) => !selected.includes(id));
  const changed = hide.length + show.length;

  async function save() {
    setBusy(true);
    setError(null);
    try {
      if (hide.length > 0) await api.setGuestHiddenMany(hide, true);
      if (show.length > 0) await api.setGuestHiddenMany(show, false);
      onToast(tn('Bei {count} Person geändert', 'Bei {count} Personen geändert', changed));
      onClose();
    } catch (e) {
      setError((e as Error).message);
      setBusy(false);
    }
    onChanged();
  }

  return (
    <Sheet title={guestHiddenLabel()} onClose={onClose}>
      <div className="stack">
        <p className="small">{t('Angehakte Personen sind für Gäste ausgeblendet.')}</p>
        <GuestHiddenHint />
        <MemberPicker members={people} selected={selected} onChange={setSelected} />
        {error && (
          <p className="form-error" role="alert">
            {error}
          </p>
        )}
        <button type="button" className="btn btn-block" disabled={busy || changed === 0} onClick={() => void save()}>
          {busy ? t('Speichert …') : t('Speichern')}
        </button>
      </div>
    </Sheet>
  );
}
