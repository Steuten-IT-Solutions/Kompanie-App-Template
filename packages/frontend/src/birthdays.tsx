// Geburtstage (Issue #1): der eigene unter „Mein Konto“, die Pflege in den Mitgliedsdetails (wer Mitglieder anlegen
// darf). Erst bei Bedarf geladen; die anstehenden bei den Terminen stehen in upcomingBirthdays.tsx.

import { useState, type FormEvent } from 'react';
import { api, can, config, type Birthday, type ProfileVisibility } from './api';
import { PROFILE_OPTIONS, profileChoice, profileHint, ProfileSelect } from './joinYear';
import brand from './generated/brand';
import { ErrorBox, useAsync } from './ui';
import { confirmAsk } from './ask';
import { AccountCard } from './accountCard';
import { t } from './i18n';

export { birthdaysVisible } from './upcomingBirthdays';
export { ownBirthday } from './viewData';

const sec = brand.labels.sections;

/** Das Datum anderer ändern: wer persönliche Angaben pflegt (manage_personal). */
export function canSetBirthdays(): boolean {
  return !!config?.features.birthdays && can('manage_personal');
}

/** Das Datum beim Anlegen eintragen: wer Mitglieder anlegen darf (danach sieht es nur view_personal). */
export function canEnterBirthdays(): boolean {
  return !!config?.features.birthdays && can('create_users');
}

/** Das Datum beim Anlegen einer ehemaligen Person: wer Mitglieder anlegt oder persönliche Angaben pflegt (wie der Server). */
export function canEnterFormerBirthdays(): boolean {
  return canEnterBirthdays() || canSetBirthdays();
}

const MONTHS = [
  t('Januar'),
  t('Februar'),
  t('März'),
  t('April'),
  t('Mai'),
  t('Juni'),
  t('Juli'),
  t('August'),
  t('September'),
  t('Oktober'),
  t('November'),
  t('Dezember'),
];

const pad2 = (n: number) => String(n).padStart(2, '0');

/** „14.03.1990“ bzw. ohne Jahr „14.03.“ – wie Eintritt und Austritt (TT.MM.JJJJ) */
export function formatBirthday(b: { day: number; month: number; year?: number | null }): string {
  return `${pad2(b.day)}.${pad2(b.month)}.${b.year ?? ''}`;
}

/** Eingabe als Text, wie sie in den Feldern steht. */
export interface BirthdayValue {
  day: string;
  month: string;
  year: string;
}

export const emptyBirthday = (): BirthdayValue => ({ day: '', month: '', year: '' });

export const toBirthdayValue = (b: Birthday | null | undefined): BirthdayValue =>
  b ? { day: String(b.day), month: String(b.month), year: b.year ? String(b.year) : '' } : emptyBirthday();

/**
 * Prüft die Eingabe grob (der Server prüft genau): null = nichts eingetragen, Text = Fehlermeldung, sonst das Datum.
 */
export function readBirthday(v: BirthdayValue): { month: number; day: number; year: number | null } | null | string {
  if (!v.day && !v.month && !v.year.trim()) return null;
  if (!v.day || !v.month) return t('Bitte Tag und Monat des Geburtstags wählen.');
  const year = v.year.trim();
  if (year && !/^\d{4}$/.test(year)) return t('Das Geburtsjahr bitte vierstellig angeben (oder leer lassen).');
  const day = Number(v.day);
  const month = Number(v.month);
  // Ohne Jahr gilt der 29.02. (Maßstab: ein Schaltjahr).
  const check = new Date(year ? Number(year) : 2000, month - 1, day);
  if (check.getMonth() !== month - 1) return t('Dieses Datum gibt es nicht.');
  return { month, day, year: year ? Number(year) : null };
}

/** Für POST /users: „JJJJ-MM-TT“ oder ohne Jahr „MM-TT“; '' ohne Eintrag. */
export function birthdayString(b: { month: number; day: number; year: number | null }): string {
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${b.year ? `${b.year}-` : ''}${pad(b.month)}-${pad(b.day)}`;
}

/** Tag, Monat und (freiwillig) Jahr: Auswahllisten statt Datumsfeld, damit das Jahr weggelassen werden kann. */
export function BirthdayFields({
  value,
  onChange,
  disabled = false,
}: {
  value: BirthdayValue;
  onChange: (v: BirthdayValue) => void;
  disabled?: boolean;
}) {
  return (
    <div className="field-row birthday-fields">
      <label className="field birthday-day">
        <span>{t('Tag')}</span>
        <select value={value.day} disabled={disabled} onChange={(e) => onChange({ ...value, day: e.target.value })}>
          <option value="">–</option>
          {Array.from({ length: 31 }, (_, i) => (
            <option key={i + 1} value={i + 1}>
              {i + 1}.
            </option>
          ))}
        </select>
      </label>
      <label className="field birthday-month">
        <span>{t('Monat')}</span>
        <select value={value.month} disabled={disabled} onChange={(e) => onChange({ ...value, month: e.target.value })}>
          <option value="">–</option>
          {MONTHS.map((m, i) => (
            <option key={m} value={i + 1}>
              {m}
            </option>
          ))}
        </select>
      </label>
      <label className="field birthday-year">
        <span>{t('Jahr')}</span>
        <input
          type="text"
          inputMode="numeric"
          autoComplete="off"
          maxLength={4}
          placeholder={t('freiwillig')}
          value={value.year}
          disabled={disabled}
          onChange={(e) => onChange({ ...value, year: e.target.value.replace(/\D/g, '') })}
        />
      </label>
    </div>
  );
}

/** „Mein Konto“: eigener Geburtstag mit Jahr und den beiden Schaltern. */
export function OwnBirthdayCard({ onToast }: { onToast: (msg: string) => void }) {
  const { data, error, loading, reload, setData } = useAsync(() => api.myBirthday(), [], 'me/birthday');
  const [value, setValue] = useState<BirthdayValue | null>(null);
  const [visible, setVisible] = useState<boolean | null>(null);
  const [showAge, setShowAge] = useState<boolean | null>(null);
  const [profile, setProfile] = useState<ProfileVisibility | null>(null);
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  // Während des Ladens die Karte schon zeigen (gesperrt), damit sich die Seite danach nicht verschiebt.
  const pending = loading && !data;
  if (error) return <ErrorBox message={error} onRetry={reload} />;
  const current = data?.birthday ?? null;
  const v = value ?? toBirthdayValue(current);
  const vis = visible ?? current?.visible ?? true;
  const age = showAge ?? current?.show_age ?? false;
  const prof = profile ?? current?.profile ?? 'members';
  const withProfile = profileChoice();

  const done = (birthday: Birthday | null, msg: string) => {
    setData({ birthday });
    setValue(null);
    setVisible(null);
    setShowAge(null);
    setProfile(null);
    onToast(msg);
  };

  async function save(e: FormEvent) {
    e.preventDefault();
    setFormError(null);
    const parsed = readBirthday(v);
    if (parsed === null) return setFormError(t('Bitte Tag und Monat des Geburtstags wählen.'));
    if (typeof parsed === 'string') return setFormError(parsed);
    setBusy(true);
    try {
      const res = await api.saveMyBirthday({ ...parsed, visible: vis, show_age: age, ...(withProfile ? { profile: prof } : {}) });
      done(res.birthday, t('Geburtstag gespeichert'));
    } catch (err) {
      setFormError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  async function remove() {
    if (!(await confirmAsk(t('Deinen Geburtstag entfernen?')))) return;
    setBusy(true);
    try {
      await api.deleteMyBirthday();
      done(null, t('Geburtstag entfernt'));
    } catch (err) {
      setFormError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <AccountCard title={t('Geburtstag')} className="birthday-card">
      <form className="form" onSubmit={save}>
        <p className="muted small">
          {t('Für die {birthdays} bei den {events} und eine Benachrichtigung der anderen am Tag selbst. Das Jahr ist freiwillig.', {
            birthdays: sec.birthdays,
            events: sec.events,
          })}
        </p>
        <BirthdayFields value={v} onChange={setValue} disabled={busy || pending} />
        <label className="toggle">
          <input type="checkbox" checked={vis} disabled={pending} onChange={(e) => setVisible(e.target.checked)} />
          {t('Anderen Mitgliedern zeigen')}
        </label>
        <label className="toggle">
          <input type="checkbox" checked={age} disabled={pending} onChange={(e) => setShowAge(e.target.checked)} />
          {v.year.trim() ? t('Alter anzeigen') : t('Alter anzeigen (nur mit Jahr)')}
        </label>
        {withProfile && (
          <>
            <ProfileSelect value={prof} onChange={setProfile} disabled={pending} />
            {prof !== 'none' && (
              <p className="muted small">
                {profileHint(prof)}{' '}
                {age && v.year.trim() ? t('Dort steht das ganze Datum mit deinem Alter.') : t('Dort stehen nur Tag und Monat.')}
              </p>
            )}
          </>
        )}
        {formError && (
          <p className="form-error" role="alert">
            {formError}
          </p>
        )}
        <button className="btn btn-block" type="submit" disabled={busy || pending}>
          {busy ? t('Speichert …') : t('Geburtstag speichern')}
        </button>
        {current && (
          <button type="button" className="btn btn-secondary btn-block birthday-remove" disabled={busy} onClick={remove}>
            {t('Entfernen')}
          </button>
        )}
        {!vis && current && <p className="muted small">{t('Andere sehen deinen Geburtstag nicht und werden nicht benachrichtigt.')}</p>}
      </form>
    </AccountCard>
  );
}

/**
 * Mitgliedsdetails: Geburtstag ansehen; wer Mitglieder anlegen darf, setzt oder entfernt das Datum. Die Schalter stellt
 * nur die Person selbst ein, hier stehen sie nur zur Info.
 */
export function MemberBirthday({
  id,
  birthday,
  onChanged,
  onToast,
}: {
  id: number;
  birthday: Birthday | null;
  onChanged: () => void;
  onToast: (msg: string) => void;
}) {
  const [value, setValue] = useState<BirthdayValue>(() => toBirthdayValue(birthday));
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const editable = canSetBirthdays();

  async function run(action: () => Promise<unknown>, msg: string) {
    setBusy(true);
    setFormError(null);
    try {
      await action();
      onToast(msg);
      onChanged();
    } catch (err) {
      setFormError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  function save(e: FormEvent) {
    e.preventDefault();
    const parsed = readBirthday(value);
    if (parsed === null) return setFormError(t('Bitte Tag und Monat des Geburtstags wählen.'));
    if (typeof parsed === 'string') return setFormError(parsed);
    void run(() => api.setMemberBirthday(id, parsed), t('Geburtstag gespeichert'));
  }

  return (
    <form className="member-birthday" onSubmit={save}>
      <h3 className="section-title">{t('Geburtstag')}</h3>
      <div className="card member-birthday-card">
        <p className="member-birthday-current">{birthday ? formatBirthday(birthday) : t('Nicht eingetragen.')}</p>
        {birthday && (
          <p className="muted small member-birthday-switches">
            {t('Anderen Mitgliedern zeigen: {visible} · Alter anzeigen: {age}', {
              visible: birthday.visible ? t('an') : t('aus'),
              age: birthday.show_age ? t('an') : t('aus'),
            })}
            {config?.features.directory &&
              birthday.profile &&
              ' · ' +
                t('Auf der Seite unter „{directory}“: {choice}', {
                  directory: sec.directory,
                  choice: PROFILE_OPTIONS[birthday.profile],
                })}{' '}
            {t('(stellt nur die Person selbst ein)')}
          </p>
        )}
        {editable && (
          <>
            <BirthdayFields value={value} onChange={setValue} disabled={busy} />
            {formError && (
              <p className="form-error" role="alert">
                {formError}
              </p>
            )}
            <div className="button-row">
              <button className="btn" type="submit" disabled={busy}>
                {t('Geburtstag speichern')}
              </button>
              {birthday && (
                <button
                  type="button"
                  className="btn btn-secondary"
                  disabled={busy}
                  onClick={async () =>
                    (await confirmAsk(t('Geburtstag entfernen?'))) &&
                    run(async () => {
                      await api.deleteMemberBirthday(id);
                      setValue(toBirthdayValue(null));
                    }, t('Geburtstag entfernt'))
                  }
                >
                  {t('Entfernen')}
                </button>
              )}
            </div>
          </>
        )}
      </div>
    </form>
  );
}
